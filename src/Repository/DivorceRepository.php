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
use Illuminate\Database\Query\JoinClause;
use MagicSunday\Webtrees\Statistic\Aggregator\EventCenturyTally;
use MagicSunday\Webtrees\Statistic\Aggregator\EventMonthTally;
use MagicSunday\Webtrees\Statistic\Enum\Sex;
use MagicSunday\Webtrees\Statistic\Support\Calc\AgeBuckets;
use MagicSunday\Webtrees\Statistic\Support\Calc\CalendarSpan;
use MagicSunday\Webtrees\Statistic\Support\Database\DateAggregate;
use MagicSunday\Webtrees\Statistic\Support\Database\DatedEvents;
use MagicSunday\Webtrees\Statistic\Support\Database\DateJoin;
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;

use function array_filter;
use function array_keys;
use function count;
use function intdiv;
use function max;
use function min;
use function range;
use function round;

/**
 * Divorce-related aggregations for the Family tab. Built on the same join chain
 * core uses for marriage stats but anchored on `1 DIV` events. `1 DIVF`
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
     * @param Tree                      $tree             The tree the statistics are computed for
     * @param DatedEvents               $datedEvents      The dated events of the tree, read once per request
     * @param VisibleMarriageRepository $visibleMarriages The marriages the viewer may see, read once per request
     */
    public function __construct(
        private Tree $tree,
        private DatedEvents $datedEvents,
        private VisibleMarriageRepository $visibleMarriages,
    ) {
    }

    /**
     * Divorces grouped by century, keyed by the signed 1-based century number
     * (negative for BCE). Counts each family once even when its DIV is a range
     * date (stored as two `dates` rows).
     *
     * @return array<int, int>
     */
    public function divorcesByCentury(): array
    {
        return EventCenturyTally::countByCentury($this->datedEvents->forFact('DIV'));
    }

    /**
     * Divorces grouped by GEDCOM month code. Counts each family once even when
     * its DIV is a month-spanning range date (stored as two `dates` rows).
     *
     * @return array<string, int>
     */
    public function divorcesByMonth(): array
    {
        return EventMonthTally::countByMonth($this->datedEvents->forFact('DIV'));
    }

    /**
     * Age-at-divorce histogram for one sex (10-year bands up to 80+).
     *
     * @param string $sex 'M' for husband, 'F' for wife
     *
     * @return array<string, int>
     */
    public function ageAtDivorceDistribution(string $sex): array
    {
        $spouseColumn = Sex::from($sex)->spouseColumn();

        // Ranged DIV / BIRT dates produce two `dates` rows per anchor,
        // so a FAM with a ranged DIV or a ranged spouse BIRT would
        // surface multiple times with slightly different julian-day
        // pairs. Grouping by `families.f_id` and aggregating each
        // anchor with `MIN(d_julianday1)` collapses the duplicates
        // onto the lower-bound julian day; one row per FAM.
        $rows = TreeScope::table($this->tree, 'families')
            ->join('dates AS divr', static function (JoinClause $join): void {
                DateJoin::on($join, 'divr', 'f_file', 'f_id', 'DIV');
            })
            ->join('dates AS birth', static function (JoinClause $join) use ($spouseColumn): void {
                DateJoin::on($join, 'birth', 'f_file', $spouseColumn, 'BIRT');
            })
            ->select([
                DateAggregate::min('divr', 'd_julianday1', 'div_jd'),
                DateAggregate::min('birth', 'd_julianday1', 'birth_jd'),
            ])
            ->groupBy('families.f_id')
            ->get();

        $buckets = AgeBuckets::init(0, self::AGE_AT_DIVORCE_MAX, self::AGE_AT_DIVORCE_BUCKET);

        foreach ($rows as $row) {
            $divJd   = RowCast::int($row, 'div_jd');
            $birthJd = RowCast::int($row, 'birth_jd');

            if ($divJd <= 0) {
                continue;
            }

            if ($birthJd <= 0) {
                continue;
            }

            if ($divJd <= $birthJd) {
                continue;
            }

            $years = CalendarSpan::wholeYears($birthJd, $divJd);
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
