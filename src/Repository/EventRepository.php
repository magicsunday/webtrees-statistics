<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Repository;

use MagicSunday\Webtrees\Statistic\Aggregator\EventCenturyTally;
use MagicSunday\Webtrees\Statistic\Aggregator\EventMonthTally;
use MagicSunday\Webtrees\Statistic\Support\Calc\GregorianDate;
use MagicSunday\Webtrees\Statistic\Support\Calc\ZodiacSigns;
use MagicSunday\Webtrees\Statistic\Support\Database\DatedEvents;

use function array_fill_keys;

/**
 * Event groupings the module renders as charts. Zodiac-sign grouping is the one
 * stat webtrees core's StatisticsData does not expose; the per-century births /
 * deaths histograms run a deduplicated count so a range date counts once,
 * rather than core's raw `dates` row count. Month / country groupings delegate
 * to StatisticsData via the Statistic aggregator.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class EventRepository
{
    /**
     * @param DatedEvents $datedEvents The dated events of the tree, read once per request
     */
    public function __construct(
        private DatedEvents $datedEvents,
    ) {
    }

    /**
     * Distinct-individual count of the given event per century, keyed by the
     * signed 1-based century number (negative for BCE). Used for the births- and
     * deaths-by-century histograms; deduplicates the two-row range-date
     * encoding so each individual counts once.
     *
     * @param string $fact The GEDCOM fact tag (`BIRT` or `DEAT`)
     *
     * @return array<int, int>
     */
    public function eventsByCentury(string $fact): array
    {
        return EventCenturyTally::countByCentury($this->datedEvents->forFact($fact));
    }

    /**
     * Distinct-record count of the given event per calendar month, keyed by the
     * GEDCOM three-letter month code. Used for the births- and deaths-by-month
     * cards; deduplicates the two-row range-date encoding so a month-spanning
     * range counts once in its lower-bound month.
     *
     * @param string $fact The GEDCOM fact tag (`BIRT` or `DEAT`)
     *
     * @return array<string, int>
     */
    public function eventsByMonth(string $fact): array
    {
        return EventMonthTally::countByMonth($this->datedEvents->forFact($fact));
    }

    /**
     * Group birth events by zodiac sign. Returns all 12 keys even when the
     * dataset has none of a given sign so the chart layout stays stable.
     *
     * Counts run over the deduplicated lower-bound representative row per
     * individual, so a day-precise range birth (`BET 10 JAN AND 25 JAN`) — two
     * stored rows that can fall in different signs — is tallied once in its
     * lower-bound sign rather than in both. The sign needs the month and day of
     * the same row; the lower-bound row supplies both coherently for the common
     * range case, where the two bounds carry distinct julian days.
     *
     * Only births that carry a real day AND month qualify (`d_day`/`d_mon` are
     * filtered on the NATIVE columns, so a year- or month-only date — including a
     * non-Gregorian one — is excluded before conversion rather than picking up a
     * spurious sign from the import's synthesised first-of-month julian day). A
     * non-Gregorian/Julian birth is then converted to its Gregorian month/day via
     * {@see GregorianDate} so it is classified by {@see ZodiacSigns::signFor()}
     * on the same scale as a Gregorian birth.
     *
     * @return array<string, int>
     */
    public function getBirthsByZodiacSign(): array
    {
        $counts = array_fill_keys(ZodiacSigns::keys(), 0);

        foreach ($this->datedEvents->forFact('BIRT')->dates() as $birth) {
            if (
                ($birth->month === 0)
                || ($birth->day === 0)
            ) {
                continue;
            }

            [, $month, $day] = GregorianDate::fromEventRow(
                $birth->type,
                $birth->year,
                $birth->month,
                $birth->day,
                $birth->julianDay,
            );

            $sign          = ZodiacSigns::signFor($month, $day);
            $counts[$sign] = ($counts[$sign] ?? 0) + 1;
        }

        return $counts;
    }
}
