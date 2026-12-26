<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Repository;

use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Tree;
use MagicSunday\Webtrees\Statistic\Aggregator\TopNAggregator;
use MagicSunday\Webtrees\Statistic\Payload\ChordMatrixPayload;
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\SurnameSpellings;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\VisibleFamily;

use function array_flip;
use function array_values;
use function count;
use function in_array;
use function sort;
use function trim;

/**
 * Surname × surname marriage matrix for the chord-diagram widget on the Names
 * tab. Each arc is one of the top-N surnames in the tree; the ribbon between
 * two arcs encodes the number of marriages between those surnames that the
 * viewer may see.
 *
 * The matrix is symmetric — a marriage with husband-surname A and wife-surname
 * B contributes one unit to both `matrix[A][B]` and `matrix[B][A]`. Endogamous
 * marriages (same surname on both sides) land on the diagonal once. That
 * mirrors what the chord-diagram widget expects and keeps the visual
 * ribbon-thickness honest.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class MarriageMatrixRepository
{
    /**
     * @param Tree $tree The tree the statistics are computed for
     */
    public function __construct(
        private Tree $tree,
    ) {
    }

    /**
     * Surname × surname marriage matrix, restricted to the top-N surnames by
     * marriage count (each marriage contributes to two surname totals —
     * husband-side and wife-side). Labels are alphabetically sorted so the
     * chord layout stays stable across renders.
     *
     * @param int $topN Cap on the number of arcs in the chord diagram. 8 is a comfortable upper bound for most trees; the widget gets unreadable beyond ~12 arcs.
     */
    public function surnameMarriageMatrix(int $topN): ChordMatrixPayload
    {
        if ($topN <= 0) {
            return new ChordMatrixPayload(labels: [], matrix: []);
        }

        $pairs = $this->collectMarriagePairs();

        if ($pairs === []) {
            return new ChordMatrixPayload(labels: [], matrix: []);
        }

        $labels = $this->selectTopSurnames($pairs, $topN);

        if ($labels === []) {
            return new ChordMatrixPayload(labels: [], matrix: []);
        }

        return new ChordMatrixPayload(
            labels: $labels,
            matrix: $this->buildMatrix($pairs, $labels),
        );
    }

    /**
     * The surnames of both partners of the families that the viewer may see with
     * both of them. The accepted records name the families, so a family or a
     * partner that only a change awaiting approval adds brings none in. The first
     * name of a person counts, so a married name or another name form brings no
     * second surname. A partner without a known surname cannot be paired, so the
     * family is left out.
     *
     * @return list<array{h: string, w: string}>
     */
    private function collectMarriagePairs(): array
    {
        $xrefs = [];

        $families = TreeScope::table($this->tree, 'families')
            ->where('f_husb', '<>', '')
            ->where('f_wife', '<>', '')
            ->select(['f_id AS xref'])
            ->get();

        foreach ($families as $row) {
            $xrefs[] = RowCast::string($row, 'xref');
        }

        $pairs  = VisibleFamily::collect($this->tree, $xrefs, $this->surnamePair(...));
        $counts = [];

        foreach ($pairs as $pair) {
            $counts[$pair['h']] = ($counts[$pair['h']] ?? 0) + 1;
            $counts[$pair['w']] = ($counts[$pair['w']] ?? 0) + 1;
        }

        $spellings = SurnameSpellings::fromCounts($counts);
        $merged    = [];

        foreach ($pairs as $pair) {
            $merged[] = [
                'h' => $spellings->representative($pair['h']),
                'w' => $spellings->representative($pair['w']),
            ];
        }

        return $merged;
    }

    /**
     * The surnames of the partners of one visible family.
     *
     * @param Family $family The family
     *
     * @return array{h: string, w: string}|null The surnames, or null when one is hidden or unknown
     */
    private function surnamePair(Family $family): ?array
    {
        $husband = $this->surname(VisibleFamily::spouse($family, 'HUSB'));
        $wife    = $this->surname(VisibleFamily::spouse($family, 'WIFE'));

        return ($husband !== null) && ($wife !== null)
            ? ['h' => $husband, 'w' => $wife]
            : null;
    }

    /**
     * The surname of the first name of a person, as webtrees files it.
     *
     * @param Individual|null $spouse The visible person
     *
     * @return string|null The surname, or null when there is none
     */
    private function surname(?Individual $spouse): ?string
    {
        $surname = $spouse?->getAllNames()[0]['surn'] ?? '';

        // The host keeps the space of a name such as "Hans / /".
        return in_array(trim($surname), ['', Individual::NOMEN_NESCIO], true) ? null : $surname;
    }

    /**
     * Rank every surname by the count of marriages it appears in (husband-side
     * OR wife-side), then keep the top N. Returned labels are alphabetically
     * sorted so the chord layout stays stable across renders.
     *
     * @param list<array{h: string, w: string}> $pairs
     * @param int                               $topN
     *
     * @return list<string>
     */
    private function selectTopSurnames(array $pairs, int $topN): array
    {
        $totals = [];

        foreach ($pairs as $pair) {
            $totals[$pair['h']] = ($totals[$pair['h']] ?? 0) + 1;

            if ($pair['w'] !== $pair['h']) {
                $totals[$pair['w']] = ($totals[$pair['w']] ?? 0) + 1;
            }
        }

        // Rank by descending count, breaking equal-count ties on the surname in
        // PHP byte order via the shared {@see TopNAggregator::rankKeys()}, so the
        // surviving Top-N is identical across SQLite and MySQL rather than
        // leaning on the database row order. The spellings are merged already, so
        // the surname is its own grouping key here.
        $top = TopNAggregator::rankKeys($totals, $topN);
        sort($top);

        return $top;
    }

    /**
     * Build the symmetric N×N matrix. Counting rule: one marriage with
     * husband-surname A and wife-surname B contributes 1 to `matrix[A][B]` AND
     * 1 to `matrix[B][A]` (the symmetric mirror), unless A == B (endogamous),
     * in which case it contributes 1 to `matrix[A][A]` once.
     *
     * @param list<array{h: string, w: string}> $pairs
     * @param list<string>                      $labels Alphabetically sorted top-N surnames
     *
     * @return list<list<int>>
     */
    private function buildMatrix(array $pairs, array $labels): array
    {
        $index  = array_flip($labels);
        $n      = count($labels);
        $matrix = [];

        for ($i = 0; $i < $n; ++$i) {
            $row = [];

            for ($j = 0; $j < $n; ++$j) {
                $row[] = 0;
            }

            $matrix[] = $row;
        }

        foreach ($pairs as $pair) {
            $hi = $index[$pair['h']] ?? null;
            $wi = $index[$pair['w']] ?? null;

            if ($hi === null) {
                continue;
            }

            if ($wi === null) {
                continue;
            }

            $matrix[$hi][$wi] = ($matrix[$hi][$wi] ?? 0) + 1;

            if ($hi !== $wi) {
                $matrix[$wi][$hi] = ($matrix[$wi][$hi] ?? 0) + 1;
            }
        }

        // Re-pack each row through array_values so PHPStan sees the
        // increment-only updates as list<int>, not array<int, int>.
        $out = [];

        foreach ($matrix as $row) {
            $out[] = array_values($row);
        }

        return $out;
    }
}
