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

use function array_sum;
use function array_unique;
use function count;
use function intdiv;
use function round;

/**
 * Aggregate kinship-statistics for the Family tab.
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
 *     across every individual, of `known_at_gen / 2^gen` summed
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
     * The sums that the two cards read, or null before the first call. Only the
     * sums stay in memory, because the counts of each individual would add up to
     * a large share of the memory limit on a large tree.
     *
     * @var array{known: array<int, int>, completeness: float, individuals: int}|null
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
     * (Lacy 1989: sum over generations of `known_at_gen / 2^gen`, averaged
     * across the population). Returns a fraction 0.0–1.0; 1.0 means every
     * individual has a fully-populated pedigree up to {@see ANCESTOR_DEPTH}
     * generations.
     */
    public function averagePedigreeCompleteness(): float
    {
        $tally = $this->tally();

        if ($tally['individuals'] === 0) {
            return 0.0;
        }

        return round($tally['completeness'] / $tally['individuals'], 4);
    }

    /**
     * Walks the ancestors of every individual once and adds up what the two cards
     * show.
     *
     * @return array{known: array<int, int>, completeness: float, individuals: int} Individuals per number of known
     *                                                                              ancestors, the sum of the completeness
     *                                                                              of all individuals and their number
     */
    private function tally(): array
    {
        if ($this->tally !== null) {
            return $this->tally;
        }

        $parentOf     = $this->parentMapRepository->build();
        $known        = [];
        $completeness = 0.0;
        $count        = 0;

        $individuals = TreeScope::table($this->tree, 'individuals')
            ->select(['i_id'])
            ->cursor();

        foreach ($individuals as $row) {
            $id = RowCast::string($row, 'i_id');

            if ($id === '') {
                continue;
            }

            $perGeneration = $this->countKnownPerGeneration($parentOf, $id);
            $ancestors     = array_sum($perGeneration);
            $share         = 0.0;

            foreach ($perGeneration as $generation => $knownInGeneration) {
                $share += $knownInGeneration / ((2 ** $generation) * self::ANCESTOR_DEPTH);
            }

            $known[$ancestors] = ($known[$ancestors] ?? 0) + 1;
            $completeness += $share;
            ++$count;
        }

        $this->tally = [
            'known'        => $known,
            'completeness' => $completeness,
            'individuals'  => $count,
        ];

        return $this->tally;
    }

    /**
     * Walk the ancestor tree breadth-first and count the distinct known
     * ancestors of each generation up to {@see ANCESTOR_DEPTH}. An individual who
     * takes several places of one generation counts once there.
     *
     * @param array<array-key, array{0: string|null, 1: string|null}> $parentOf
     *
     * @return array<int, int>
     */
    private function countKnownPerGeneration(array $parentOf, string $id): array
    {
        $perGen  = [];
        $current = [$id];

        for ($gen = 1; $gen <= self::ANCESTOR_DEPTH; ++$gen) {
            $next = [];

            foreach ($current as $personId) {
                if (!isset($parentOf[$personId])) {
                    continue;
                }

                [$father, $mother] = $parentOf[$personId];

                if ($father !== null) {
                    $next[] = $father;
                }

                if ($mother !== null) {
                    $next[] = $mother;
                }
            }

            $unique       = array_unique($next);
            $perGen[$gen] = count($unique);
            $current      = $unique;
        }

        return $perGen;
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
