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
 * A row is a deceased individual with both dates. A consumer that also counts
 * people without a dated death passes `$requireDeath = false`.
 * Centralising the join here keeps jscpd quiet AND means a future date-type
 * widening only has to land in one place.
 *
 * The factory only sets up the table, the joins and the tree filter. Callers add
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
     * Pass `$requireFullBirthDate = true` when the consumer counts days from the
     * birth (e.g. to the fifth birthday). The flag drops the birth rows without a
     * day, because webtrees stores the first and the last day of the year or the
     * month for them. A qualified birth that names a day (`AFT 5 MAY 1901`) is
     * stored like an exact date and passes. The death keeps every resolvable
     * date. `d_julianday1` and `d_julianday2` of its rows name the first and the
     * last day of the date as written, because a qualifier such as before, after
     * or about is not stored.
     *
     * A range is stored as two rows, so a consumer collapses the rows per
     * individual (e.g. with `GROUP BY i_id`).
     *
     * @param Tree $tree                 The tree whose individuals are read
     * @param bool $requireFullBirthDate Whether the birth needs a day and a month
     * @param bool $requireDeath         Whether to leave out individuals without a dated death, whose `death` columns are null otherwise
     */
    public static function for(
        Tree $tree,
        bool $requireFullBirthDate = false,
        bool $requireDeath = true,
    ): Builder {
        $birthRepresentative = self::lowerBoundBirth($tree, $requireFullBirthDate);

        return TreeScope::table($tree, 'individuals')
            ->joinSub($birthRepresentative, 'birth_rep', static function (JoinClause $join): void {
                $join
                    ->on('birth_rep.d_file', '=', 'i_file')
                    ->on('birth_rep.d_gid', '=', 'i_id');
            })
            ->join('dates AS birth', static function (JoinClause $join) use ($requireFullBirthDate): void {
                DateJoin::on(
                    $join,
                    'birth',
                    'i_file',
                    'i_id',
                    'BIRT',
                    DateJoin::JD_GREATER_THAN_ZERO,
                    $requireFullBirthDate,
                );

                // Pin the birth to the lowest julian day of the individual, so a
                // consumer collapses only dates of that one day, through the
                // Gregorian preference of {@see DateAggregate}.
                $join->on('birth.d_julianday1', '=', 'birth_rep.min_jd');
            })
            ->join(
                'dates AS death',
                static function (JoinClause $join): void {
                    DateJoin::on(
                        $join,
                        'death',
                        'i_file',
                        'i_id',
                        'DEAT',
                        DateJoin::JD_GREATER_THAN_ZERO,
                    );
                },
                type: $requireDeath ? 'inner' : 'left',
            );
    }

    /**
     * Per-individual lower-bound BIRT row key: `d_file`, `d_gid` and the minimum
     * resolvable `d_julianday1`. Mirrors the birth alias's own filters (a
     * resolvable julian day, plus the full-date gate when the caller demands
     * day-precision) so the representative is drawn from exactly the rows the
     * birth join keeps.
     *
     * @param Tree $tree                 The tree to scope the birth rows to
     * @param bool $requireFullBirthDate Whether to restrict to day-precise rows (`d_day`/`d_mon` > 0)
     */
    private static function lowerBoundBirth(Tree $tree, bool $requireFullBirthDate): Builder
    {
        $query = TreeScope::table($tree, 'dates')
            ->where('d_fact', '=', 'BIRT')
            ->where('d_julianday1', '>', 0);

        if ($requireFullBirthDate) {
            $query
                ->where('d_day', '>', 0)
                ->where('d_mon', '>', 0);
        }

        return $query
            ->select(['d_file', 'd_gid', new Expression('MIN(d_julianday1) AS min_jd')])
            ->groupBy('d_file', 'd_gid');
    }
}
