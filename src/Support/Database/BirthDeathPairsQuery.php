<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Support\Database;

use Fisharebest\Webtrees\Tree;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;

/**
 * Builder factory for individuals joined to their dated BIRT and DEAT events.
 * Used by every repository that needs a "deceased individual with both anchors"
 * row — child-mortality cohort survival, lifespan by sex × century, etc. A
 * consumer that needs the birth alone takes the same join from {@see births()}.
 * Centralising the join here keeps jscpd quiet AND means a future date-type
 * widening only has to land in one place.
 *
 * The factory only sets up the table, the joins and the tree filter; callers add
 * their own `select()` / `where()` / `groupBy()` on top.
 *
 * Lives in the Support layer because the helper is consumed by multiple
 * repositories and carries no repository-specific state (it's a query template,
 * not a domain-aware query).
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class BirthDeathPairsQuery
{
    /**
     * Prevent instantiation — static-only utility.
     */
    private function __construct()
    {
    }

    /**
     * Build an `individuals` query joined to dated BIRT (`birth` alias) and
     * DEAT (`death` alias) rows, restricted to the given tree.
     *
     * Pass `$requireFullDate = true` when the consumer evaluates the
     * BIRT-to-DEAT diff day-precisely (e.g. the child-mortality under-5
     * threshold). The flag drops year-only / month-only records and the BEF /
     * AFT / ABT / BET..AND / FROM..TO modifier rows that have no day, which
     * webtrees writes with `d_day = 0` plus a synthesised default julian-day.
     * Those rows would otherwise produce phantom under-5 entries from the
     * 01.01.YYYY anchor, and BET..AND / FROM..TO would additionally double-count
     * the same individual via their two-row encoding. The flag only catches the
     * `d_day = 0` rows, though. A qualified date that names a day (`AFT 5 MAY
     * 1901`) is stored like an exact date and passes, and a DAY-precise range
     * (`BET 5 JAN AND 20 JAN`) writes two rows that both carry a non-zero day
     * and survive it, so a consumer that joins this template still has to
     * collapse per individual (e.g. `GROUP BY i_id` with `MIN(d_julianday1)`)
     * to avoid the double-count. Year-granularity consumers (mean lifespan, age
     * distribution) leave the flag at its `false` default so their cohorts keep
     * the historical-era modifier rows.
     */
    public static function for(Tree $tree, bool $requireFullDate = false): Builder
    {
        return self::births($tree, $requireFullDate)
            ->join('dates AS death', static function (JoinClause $join) use ($requireFullDate): void {
                DateJoin::on(
                    $join,
                    'death',
                    'i_file',
                    'i_id',
                    'DEAT',
                    DateJoin::JD_GREATER_THAN_ZERO,
                    $requireFullDate,
                );
            });
    }

    /**
     * Build an `individuals` query joined to the dated BIRT rows (`birth`
     * alias) alone, for a consumer that also counts people without a recorded
     * death. The rules for the birth are the ones of {@see for()}.
     *
     * @param Tree $tree            The tree whose individuals are read
     * @param bool $requireFullDate Whether the birth needs a day and a month
     */
    public static function births(Tree $tree, bool $requireFullDate = false): Builder
    {
        $birthRepresentative = self::lowerBoundBirth($tree, $requireFullDate);

        return TreeScope::table($tree, 'individuals')
            ->joinSub($birthRepresentative, 'birth_rep', static function (JoinClause $join): void {
                $join
                    ->on('birth_rep.d_file', '=', 'i_file')
                    ->on('birth_rep.d_gid', '=', 'i_id');
            })
            ->join('dates AS birth', static function (JoinClause $join) use ($requireFullDate): void {
                DateJoin::on(
                    $join,
                    'birth',
                    'i_file',
                    'i_id',
                    'BIRT',
                    DateJoin::JD_GREATER_THAN_ZERO,
                    $requireFullDate,
                );

                // Pin the birth to the lowest julian day of the individual, so a
                // consumer collapses only dates of that one day, through the
                // Gregorian preference of {@see DateAggregate}.
                $join->on('birth.d_julianday1', '=', 'birth_rep.min_jd');
            });
    }

    /**
     * Per-individual lower-bound BIRT row key: `d_file`, `d_gid` and the minimum
     * resolvable `d_julianday1`. Mirrors the birth alias's own filters (a
     * resolvable julian day, plus the full-date gate when the caller demands
     * day-precision) so the representative is drawn from exactly the rows the
     * birth join keeps.
     *
     * @param Tree $tree            The tree to scope the birth rows to
     * @param bool $requireFullDate Whether to restrict to day-precise rows (`d_day`/`d_mon` > 0)
     */
    private static function lowerBoundBirth(Tree $tree, bool $requireFullDate): Builder
    {
        $query = TreeScope::table($tree, 'dates')
            ->where('d_fact', '=', 'BIRT')
            ->where('d_julianday1', '>', 0);

        if ($requireFullDate) {
            $query
                ->where('d_day', '>', 0)
                ->where('d_mon', '>', 0);
        }

        return $query
            ->select(['d_file', 'd_gid', new Expression('MIN(d_julianday1) AS min_jd')])
            ->groupBy('d_file', 'd_gid');
    }
}
