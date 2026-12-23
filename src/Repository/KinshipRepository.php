<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Repository;

use Fisharebest\Webtrees\Tree;
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;

use function array_keys;
use function array_sum;
use function count;
use function intdiv;
use function round;

/**
 * Aggregate kinship statistics, how many ancestors of each individual are recorded.
 *
 * The two metrics this repository surfaces both lean on the same in-memory
 * parent-of map (built once per request by {@see ParentMapRepository}) so the
 * per-individual ancestor walk runs in linear time even on trees with thousands
 * of individuals:
 *
 *   * Ancestor-count distribution — histogram of "how many of an
 *     individual's direct ancestors (up to {@see ANCESTOR_DEPTH}
 *     generations) are recorded in the tree".
 *
 *   * Average pedigree-completeness index — Lacy 1989: the mean,
 *     across every individual, of `known_at_gen / 2^gen` averaged
 *     over the {@see ANCESTOR_DEPTH} generations.
 *
 * The depth cap keeps the walk O(N · 2^DEPTH) and the histogram bucket count
 * bounded; deeper analyses belong in a chart module, not an aggregate widget.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class KinshipRepository
{
    /**
     * How many generations of direct ancestors to walk. At depth=4 the maximum
     * theoretical ancestor count is 2+4+8+16 = 30 (parents through
     * great-great-grandparents), which is the widget's histogram domain.
     */
    private const int ANCESTOR_DEPTH = 4;

    /**
     * Histogram-bucket width for the known-ancestor count. Buckets are 3-5,
     * 6-8 … so the rendering stays legible.
     */
    private const int ANCESTOR_BUCKET = 3;

    /**
     * Counts below this value each get a bar of their own. The many
     * individuals without a recorded parent would otherwise fill one wide
     * first bar and flatten the scale for everyone else.
     */
    private const int ANCESTOR_SINGLE_BELOW = 3;

    /**
     * The sums behind the public methods, or null before the first call. Only the
     * sums stay in memory, because the counts of each individual would grow with the
     * tree.
     *
     * @var array{known: array<int, int>, completeness: float}|null
     */
    private ?array $tally = null;

    /**
     * @param Tree                $tree                The tree the statistics are computed for
     * @param ParentMapRepository $parentMapRepository Shared parent-of map provider (FAMC + FAM scan)
     */
    public function __construct(
        private readonly Tree $tree,
        private readonly ParentMapRepository $parentMapRepository,
    ) {
    }

    /**
     * Histogram of known-ancestor counts per individual, walked up to {@see
     * ANCESTOR_DEPTH} generations. The counts 0, 1 and 2 each have a bar, the
     * higher counts are grouped in 3-wide buckets so a population of 1000
     * individuals doesn't stretch into 30 single-width bars.
     *
     * @return array<array-key, int>
     */
    public function ancestorCountDistribution(): array
    {
        $maxCount  = (2 ** (self::ANCESTOR_DEPTH + 1)) - 2;
        $bucketMin = self::ANCESTOR_SINGLE_BELOW;

        $buckets = [];

        for ($single = 0; $single < self::ANCESTOR_SINGLE_BELOW; ++$single) {
            $buckets[$single] = 0;
        }

        while ($bucketMin <= $maxCount) {
            $buckets[$bucketMin . '–' . ($bucketMin + self::ANCESTOR_BUCKET - 1)] = 0;
            $bucketMin += self::ANCESTOR_BUCKET;
        }

        foreach ($this->tally()['known'] as $known => $individuals) {
            $label = $this->bucketLabel($known, $maxCount);

            $buckets[$label] = ($buckets[$label] ?? 0) + $individuals;
        }

        return $buckets;
    }

    /**
     * Mean pedigree-completeness index across every individual in the tree
     * (Lacy 1989: `known_at_gen / 2^gen`, averaged over the generations and then
     * across the population). Returns a fraction 0.0–1.0; 1.0 means every
     * individual has a fully-populated pedigree up to {@see ANCESTOR_DEPTH}
     * generations.
     */
    public function averagePedigreeCompleteness(): float
    {
        $tally       = $this->tally();
        $individuals = array_sum($tally['known']);

        if ($individuals === 0) {
            return 0.0;
        }

        return round($tally['completeness'] / $individuals, 4);
    }

    /**
     * Walks the ancestors of every individual once and adds up the sums that the
     * public methods read. An ancestor who appears in several generations is one
     * known ancestor, and takes a place in each of these generations for the
     * completeness.
     *
     * @return array{known: array<int, int>, completeness: float} Individuals per number of known ancestors and the
     *                                                            sum of the completeness of all individuals
     */
    private function tally(): array
    {
        if ($this->tally !== null) {
            return $this->tally;
        }

        $parentOf     = $this->parentMapRepository->build();
        $known        = [];
        $completeness = 0.0;

        $individuals = TreeScope::table($this->tree, 'individuals')
            ->select(['i_id'])
            ->cursor();

        foreach ($individuals as $row) {
            $id = RowCast::string($row, 'i_id');

            if ($id === '') {
                continue;
            }

            $ancestors = [];

            foreach ($this->ancestorsPerGeneration($parentOf, $id) as $generation => $members) {
                $ancestors    += $members;
                $completeness += count($members) / ((2 ** $generation) * self::ANCESTOR_DEPTH);
            }

            $number         = count($ancestors);
            $known[$number] = ($known[$number] ?? 0) + 1;
        }

        $this->tally = [
            'known'        => $known,
            'completeness' => $completeness,
        ];

        return $this->tally;
    }

    /**
     * The distinct known ancestors of an individual in each generation up to
     * {@see ANCESTOR_DEPTH}.
     *
     * @param array<array-key, array{0: string|null, 1: string|null}> $parentOf The parents of each child, keyed by its XREF
     * @param string                                                  $id       The XREF of the individual to start from
     *
     * @return array<int, array<array-key, true>> The XREFs of the ancestors as keys, by generation
     */
    private function ancestorsPerGeneration(array $parentOf, string $id): array
    {
        $generations = [];
        $current     = [$id => true];

        for ($generation = 1; $generation <= self::ANCESTOR_DEPTH; ++$generation) {
            $parents = [];

            foreach (array_keys($current) as $person) {
                foreach ($parentOf[$person] ?? [] as $parent) {
                    if ($parent !== null) {
                        $parents[$parent] = true;
                    }
                }
            }

            $generations[$generation] = $parents;
            $current                  = $parents;
        }

        return $generations;
    }

    private function bucketLabel(int $value, int $maxCount): string
    {
        if ($value < self::ANCESTOR_SINGLE_BELOW) {
            return (string) $value;
        }

        if ($value > $maxCount) {
            $value = $maxCount;
        }

        $lower = intdiv($value, self::ANCESTOR_BUCKET) * self::ANCESTOR_BUCKET;

        return $lower . '–' . ($lower + self::ANCESTOR_BUCKET - 1);
    }
}
