<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Support\Database;

use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Query\Expression;

/**
 * Pure helper for the recurring `MIN(prefix.alias.col) AS out` and
 * `MAX(prefix.alias.col) AS out` aggregate column shorthand that the BET..AND /
 * FROM..TO row-dedup queries need across the cohort repositories. Six
 * repository methods previously hand-built the
 * `DB::connection()->getTablePrefix()` lookup plus `new Expression` literal
 * alongside identical "ranged date row" rationale comments — the helper
 * consolidates the boilerplate into one place so a future change to the
 * prefix-quoting strategy or the aggregate choice only has to land in one file.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class DateAggregate
{
    /**
     * Prevent instantiation — static-only utility.
     */
    private function __construct()
    {
    }

    /**
     * Build a `MIN(prefix.alias.column) AS as` Expression. Used by every cohort
     * query that collapses BET..AND / FROM..TO double rows onto the lower-bound
     * julian day. The year, month and day of that day come from
     * {@see preferGregorian()}.
     *
     * @return Expression<non-falsy-string>
     */
    public static function min(string $alias, string $column, string $as): Expression
    {
        return self::build('MIN', $alias, $column, $as);
    }

    /**
     * The year, month or day of the date rows that a query collapses to one day.
     * The Gregorian rows count when there is one, otherwise all rows. Of the rows
     * that count, one that states the field gives the value, so a year alone does
     * not hide the month of an exact date. The caller restricts the rows to one
     * julian day.
     *
     * Without a Gregorian row the value can belong to another calendar than
     * {@see preferGregorianCalendar()} names. `GregorianDate` ignores the value in
     * that case and converts the julian day. A range whose bounds are one day in
     * two calendars can still give a mixed date, because the import stores both
     * rows with the calendar of the first bound.
     *
     * @param string $alias  The table alias of the `dates` rows
     * @param string $column The column to collapse, `d_year`, `d_mon` or `d_day`
     * @param string $as     The name of the result column
     *
     * @return Expression<non-falsy-string>
     */
    public static function preferGregorian(string $alias, string $column, string $as): Expression
    {
        $qualified = DB::connection()->getTablePrefix() . $alias . '.';
        $value     = $qualified . $column;

        // One aggregate over a sort key. The key ranks a Gregorian row before
        // another calendar and a stated field before a zero, and carries the value
        // in its low digits. The offset keeps a year before the common era positive.
        $key = 'CASE WHEN ' . $qualified . "d_type = '@#DGREGORIAN@' THEN 0 ELSE 200000 END"
            . ' + CASE WHEN ' . $value . ' = 0 THEN 100000 ELSE 0 END'
            . ' + ' . $value . ' + 40000';

        return new Expression('(MIN(' . $key . ') % 100000) - 40000 AS ' . $as);
    }

    /**
     * The calendar of the date rows that a query collapses to one day. It is
     * Gregorian when one of them is, so it matches the fields of
     * {@see preferGregorian()}, and the first name in text order otherwise. That
     * order puts the Julian calendar, whose fields are read as they are stored,
     * behind the French, Hebrew, Hijri and Jalali ones, which are converted from
     * the julian day.
     *
     * @param string $alias The table alias of the `dates` rows
     * @param string $as    The name of the result column
     *
     * @return Expression<non-falsy-string>
     */
    public static function preferGregorianCalendar(string $alias, string $as): Expression
    {
        $calendar = DB::connection()->getTablePrefix() . $alias . '.d_type';

        return new Expression(
            'CASE WHEN MIN(CASE WHEN ' . $calendar . " = '@#DGREGORIAN@' THEN 0 ELSE 1 END) = 0"
            . " THEN '@#DGREGORIAN@' ELSE MIN(" . $calendar . ') END AS ' . $as,
        );
    }

    /**
     * Build a `MAX(prefix.alias.column) AS as` Expression. Used by the
     * widowhood histogram which picks the upper-bound DEAT julian day to align
     * with webtrees core's `StatisticsData::averageLifespan*`
     * maximum-possible-lifespan idiom (`death.d_julianday2 -
     * birth.d_julianday1`).
     *
     * @return Expression<non-falsy-string>
     */
    public static function max(string $alias, string $column, string $as): Expression
    {
        return self::build('MAX', $alias, $column, $as);
    }

    /**
     * @return Expression<non-falsy-string>
     */
    private static function build(string $aggregate, string $alias, string $column, string $as): Expression
    {
        $prefix = DB::connection()->getTablePrefix();

        return new Expression($aggregate . '(' . $prefix . $alias . '.' . $column . ') AS ' . $as);
    }
}
