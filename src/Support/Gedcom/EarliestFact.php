<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Support\Gedcom;

use Fisharebest\Webtrees\Date\AbstractCalendarDate;
use Fisharebest\Webtrees\Fact;
use MagicSunday\Webtrees\Statistic\Support\Calc\GregorianDate;

use const PHP_INT_MIN;

/**
 * The date of the earliest fact among facts that the viewer may see.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class EarliestFact
{
    /**
     * Prevent instantiation, this is a static-only utility.
     */
    private function __construct()
    {
    }

    /**
     * The lower bound of the fact with the smallest minimum Julian day after
     * `$floor`, or null when no fact has a usable date after it. The date rules are
     * those of the host, so a range with an unparsable bound is undated and the lower
     * bound of a range written in reverse order is the date written first. Of several
     * dates on that day {@see GregorianDate::replaces()} picks one, and in one
     * calendar the date that states the month.
     *
     * @param iterable<Fact> $facts The facts the viewer may see
     * @param int            $floor The Julian day the result must lie after
     *
     * @return AbstractCalendarDate|null The date in the calendar it was recorded in
     */
    public static function date(iterable $facts, int $floor = PHP_INT_MIN): ?AbstractCalendarDate
    {
        $earliest = null;

        foreach ($facts as $fact) {
            $date = $fact->date();

            if (!$date->isOK()) {
                continue;
            }

            $candidate = $date->minimumDate();
            $day       = $candidate->minimumJulianDay();

            if ($day <= $floor) {
                continue;
            }

            if (
                ($earliest === null)
                || GregorianDate::replaces(
                    $day,
                    $candidate->format('%@'),
                    $earliest->minimumJulianDay(),
                    $earliest->format('%@'),
                )
                || self::addsTheMonth($candidate, $earliest)
            ) {
                $earliest = $candidate;
            }
        }

        return $earliest;
    }

    /**
     * Whether a date starts on the same day of the same calendar as the kept one and
     * states the month that the kept one leaves open.
     *
     * @param AbstractCalendarDate $candidate The date to compare
     * @param AbstractCalendarDate $kept      The date kept so far
     *
     * @return bool True when only the date names a month
     */
    private static function addsTheMonth(
        AbstractCalendarDate $candidate,
        AbstractCalendarDate $kept,
    ): bool {
        return ($candidate->minimumJulianDay() === $kept->minimumJulianDay())
            && ($candidate->format('%@') === $kept->format('%@'))
            && ($candidate->month > $kept->month);
    }

    /**
     * The year of the earliest fact, a Julian one as written, or null when no fact
     * has a usable date.
     *
     * @param iterable<Fact> $facts The facts the viewer may see
     *
     * @return int|null The year
     */
    public static function year(iterable $facts): ?int
    {
        $date = self::date($facts);

        return $date instanceof AbstractCalendarDate
            ? GregorianDate::year($date->format('%@'), $date->year, $date->minimumJulianDay())
            : null;
    }
}
