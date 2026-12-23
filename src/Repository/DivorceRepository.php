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
use MagicSunday\Webtrees\Statistic\Enum\Sex;
use MagicSunday\Webtrees\Statistic\Support\Calc\AgeBuckets;
use MagicSunday\Webtrees\Statistic\Support\Calc\CalendarSpan;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\EarliestFact;

use function array_filter;
use function array_keys;
use function count;
use function intdiv;
use function max;
use function min;
use function range;
use function round;

/**
 * Divorce-related aggregations for the Family tab. They read the `1 DIV` facts that the
 * viewer may see through {@see VisibleMarriageRepository}. `1 DIVF`
 * (Divorce Filed) is intentionally excluded — same anchoring rule the marital
 * classifier uses.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class DivorceRepository
{
    private const int AGE_AT_DIVORCE_BUCKET = 10;

    private const int AGE_AT_DIVORCE_MAX = 80;

    /**
     * @param VisibleMarriageRepository $visibleMarriages The marriages the viewer may see, read once per request
     */
    public function __construct(
        private VisibleMarriageRepository $visibleMarriages,
    ) {
    }

    /**
     * Divorces grouped by century, keyed by the signed 1-based century number
     * (negative for BCE). Counts each family that the viewer may see once, with
     * its earliest visible divorce.
     *
     * @return array<int, int>
     */
    public function divorcesByCentury(): array
    {
        return EventCenturyTally::countByCentury($this->visibleMarriages->divorces());
    }

    /**
     * Divorces grouped by GEDCOM month code. Counts each family that the viewer may
     * see once, with its earliest visible divorce. A divorce without a month is not
     * counted.
     *
     * @return array<string, int>
     */
    public function divorcesByMonth(): array
    {
        return EventMonthTally::countByMonth($this->visibleMarriages->divorces());
    }

    /**
     * Age-at-divorce histogram for one sex (10-year bands up to 80+), from the
     * earliest birth to the earliest divorce that the viewer may see. An imprecise
     * date counts with its lower bound, see {@see EarliestFact::date()}.
     *
     * @param string $sex 'M' for husband, 'F' for wife
     *
     * @return array<string, int>
     */
    public function ageAtDivorceDistribution(string $sex): array
    {
        $side    = Sex::from($sex);
        $buckets = AgeBuckets::init(0, self::AGE_AT_DIVORCE_MAX, self::AGE_AT_DIVORCE_BUCKET);

        foreach ($this->visibleMarriages->couples() as $couple) {
            $birthDay   = $couple->partner($side)?->birthDay;
            $divorceDay = $couple->divorce?->julianDay;

            if (
                ($birthDay === null)
                || ($divorceDay === null)
                || ($divorceDay <= $birthDay)
            ) {
                continue;
            }

            $years = CalendarSpan::wholeYears($birthDay, $divorceDay);
            $label = AgeBuckets::label($years, self::AGE_AT_DIVORCE_MAX, self::AGE_AT_DIVORCE_BUCKET);

            $buckets[$label] = ($buckets[$label] ?? 0) + 1;
        }

        return $buckets;
    }

    /**
     * The share of divorced marriages per decade of the wedding, keyed by the
     * first year of the decade, as a fraction between 0 and 1. Only the marriages
     * and divorces the viewer may see count, see
     * {@see VisibleMarriageRepository::all()}.
     *
     * A decade counts when it holds enough marriages for the size of the tree.
     * The axis runs from the first to the last such decade, and a decade between
     * them with fewer marriages is a null gap. A decade that counts and has no
     * visible divorce has a real rate of zero.
     *
     * @return array<int, float|null> The rate per decade
     */
    public function divorceRateByMarriageCohort(): array
    {
        $perCohort = [];

        foreach ($this->visibleMarriages->all() as $marriage) {
            $cohort = intdiv($marriage->year, 10) * 10;

            $perCohort[$cohort] ??= ['total' => 0, 'divorced' => 0];

            ++$perCohort[$cohort]['total'];

            if ($marriage->divorced) {
                ++$perCohort[$cohort]['divorced'];
            }
        }

        // With fewer marriages a single divorce would move the rate too far.
        $threshold  = max(3, intdiv(count($this->visibleMarriages->all()), 100));
        $qualifying = array_filter(
            $perCohort,
            static fn (array $tally): bool => $tally['total'] >= $threshold,
        );

        if ($qualifying === []) {
            return [];
        }

        $decades = array_keys($qualifying);
        $rates   = [];

        foreach (range(min($decades), max($decades), 10) as $decade) {
            $tally = $qualifying[$decade] ?? null;

            $rates[$decade] = $tally === null
                ? null
                : round($tally['divorced'] / $tally['total'], 4);
        }

        return $rates;
    }
}
