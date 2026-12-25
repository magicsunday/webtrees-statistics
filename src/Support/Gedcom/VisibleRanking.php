<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Support\Gedcom;

use Fisharebest\Webtrees\Tree;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use stdClass;

use function array_slice;
use function strcmp;
use function usort;

/**
 * The search for the records with the highest numbers that the viewer may see. The
 * database gives every candidate the number expected from the accepted records. It
 * decides the order in which the candidates are resolved and where the search ends,
 * so a candidate whose visible number is higher than the expected one can be missed.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class VisibleRanking
{
    /**
     * Prevent instantiation, this is a static-only utility.
     */
    private function __construct()
    {
    }

    /**
     * The records with the highest visible numbers, on a tie the one with the
     * smaller XREF first. The search ends when the expected number of the next
     * candidate is below the last place. A candidate is left out when a record that is
     * read for its visibility or its number is malformed.
     *
     * @param Tree                         $tree  The tree the records belong to
     * @param Collection<int, stdClass>    $rows  The candidates as rows with `xref` and `most`, the expected number, highest first
     * @param int                          $limit The number of places
     * @param callable(string): (int|null) $count The number of a record as far as the viewer may see it, null to leave the record out
     *
     * @return list<array{xref: string, count: int}> The records in the order of the ranking
     */
    public static function top(Tree $tree, Collection $rows, int $limit, callable $count): array
    {
        $best = [];

        foreach ($rows->chunk(VisibleFamily::CHUNK_SIZE) as $chunk) {
            $first = $chunk->first();
            $last  = $best[$limit - 1] ?? null;

            if (
                ($first !== null)
                && ($last !== null)
                && (RowCast::int($first, 'most') < $last['count'])
            ) {
                break;
            }

            $best = VisibleFamily::withinScope(
                $tree,
                static fn (): array => self::merge($best, $chunk, $limit, $count),
            );
        }

        return $best;
    }

    /**
     * Put the candidates of one block into the ranking.
     *
     * @param list<array{xref: string, count: int}> $best  The ranking so far
     * @param Collection<int, stdClass>             $chunk The candidates of the block, highest expected number first
     * @param int                                   $limit The number of places
     * @param callable(string): (int|null)          $count The number of a record, null to leave the record out
     *
     * @return list<array{xref: string, count: int}> The ranking with the candidates of the block
     */
    private static function merge(array $best, Collection $chunk, int $limit, callable $count): array
    {
        foreach ($chunk as $row) {
            $xref = RowCast::string($row, 'xref');
            $most = RowCast::int($row, 'most');
            $last = $best[$limit - 1] ?? null;

            if ($last !== null) {
                if ($most < $last['count']) {
                    break;
                }

                if (
                    ($most === $last['count'])
                    && (strcmp($xref, $last['xref']) > 0)
                ) {
                    continue;
                }
            }

            try {
                $number = $count($xref);
            } catch (InvalidArgumentException) {
                // The host rejects a malformed record, the one of the candidate or
                // one that is read for its visibility or its number.
                continue;
            }

            if ($number === null) {
                continue;
            }

            $best[] = ['xref' => $xref, 'count' => $number];

            usort(
                $best,
                static fn (array $a, array $b): int => ($a['count'] === $b['count'])
                    ? strcmp($a['xref'], $b['xref'])
                    : ($b['count'] <=> $a['count']),
            );

            $best = array_slice($best, 0, $limit);
        }

        return $best;
    }
}
