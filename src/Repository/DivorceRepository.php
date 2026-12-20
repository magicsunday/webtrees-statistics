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
use Fisharebest\Webtrees\Tree;
use Illuminate\Database\Query\JoinClause;
use MagicSunday\Webtrees\Statistic\Aggregator\EventCenturyTally;
use MagicSunday\Webtrees\Statistic\Aggregator\EventMonthTally;
use MagicSunday\Webtrees\Statistic\Enum\Sex;
use MagicSunday\Webtrees\Statistic\Support\Calc\AgeBuckets;
use MagicSunday\Webtrees\Statistic\Support\Calc\CalendarSpan;
use MagicSunday\Webtrees\Statistic\Support\Calc\GregorianDate;
use MagicSunday\Webtrees\Statistic\Support\Database\DateAggregate;
use MagicSunday\Webtrees\Statistic\Support\Database\DatedEvents;
use MagicSunday\Webtrees\Statistic\Support\Database\DateJoin;
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\GedcomScanner;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\VisibleFamily;

use function array_chunk;
use function array_keys;
use function array_slice;
use function array_values;
use function intdiv;
use function ksort;
use function max;
use function round;
use function strval;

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
     * @param Tree        $tree        The tree the statistics are computed for
     * @param DatedEvents $datedEvents The dated events of the tree, read once per request
     */
    public function __construct(
        private Tree $tree,
        private DatedEvents $datedEvents,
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
     * Age-at-divorce histogram for one sex (5-year bands up to 80+).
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
     * Divorce rate per marriage cohort. Cohort = decade of MARR event; rate =
     * `divorced / total` within that decade. Output is keyed by integer decade
     * start (1900, 1910, …); the value is a fraction 0.0–1.0 rounded to 4
     * decimals.
     * The viewer must be able to see the family and its earliest usable marriage
     * fact. Only a visible divorce in that family contributes to the numerator,
     * even if the divorce date is not recorded.
     *
     * Three filters keep the result tight on real trees that span many
     * centuries:
     *
     *  1. Adaptive sample threshold: cohorts with fewer than
     *     `max(3, total_marriages / 100)` marriages drop out — at
     *     that size the rate is dominated by noise.
     *  2. Leading / trailing cohorts where divorced == 0 drop out
     *     so the visible range starts at the first cohort with a
     *     divorce and ends at the last.
     *  3. Inner cohorts with divorced == 0 stay so a quiet decade
     *     between two active ones is visible as a gap.
     *
     * @return array<int, float>
     */
    public function divorceRateByMarriageCohort(): array
    {
        // A dated MARR in the accepted index narrows the lookup, but the
        // index does not decide which facts the current viewer may see.
        $candidates = TreeScope::table($this->tree, 'families')
            ->join('dates AS marr', static function (JoinClause $join): void {
                DateJoin::on($join, 'marr', 'f_file', 'f_id', 'MARR');
                $join->where('marr.d_year', '<>', 0);
            })
            ->distinct()
            ->pluck('families.f_id')
            ->map(strval(...))
            ->all();

        /** @var array<int, array{total: int, divorced: int}> $perCohort */
        $perCohort = [];

        foreach (array_chunk($candidates, VisibleFamily::CHUNK_SIZE) as $chunk) {
            $gedcoms = [];

            foreach (TreeScope::table($this->tree, 'families')->whereIn('f_id', $chunk)->select(['f_id', 'f_gedcom'])->get() as $row) {
                $gedcoms[RowCast::string($row, 'f_id')] = RowCast::string($row, 'f_gedcom');
            }

            VisibleFamily::withinScope(
                $this->tree,
                function () use ($gedcoms, &$perCohort): void {
                    VisibleFamily::preloadMembers($this->tree, array_values($gedcoms));

                    foreach ($gedcoms as $id => $gedcom) {
                        $family = VisibleFamily::find($this->tree, (string) $id, $gedcom);

                        if (!$family instanceof Family) {
                            continue;
                        }

                        $year = $this->earliestVisibleMarriageYear($family);

                        if ($year === 0) {
                            continue;
                        }

                        $cohort = intdiv($year, 10) * 10;
                        $perCohort[$cohort] ??= ['total' => 0, 'divorced' => 0];
                        ++$perCohort[$cohort]['total'];

                        // Keep the accepted-tag boundary of the divorce share:
                        // a pending-only DIV is not discovered by this card.
                        if (GedcomScanner::hasTagAnchored($gedcom, 'DIV')
                            && $family->facts(['DIV'], ignore_deleted: !$family->isPendingDeletion())->isNotEmpty()
                        ) {
                            ++$perCohort[$cohort]['divorced'];
                        }
                    }
                },
            );
        }

        ksort($perCohort);

        // Adaptive sample threshold: 1% of total marriages, floored at 3.
        $totalMarriages = 0;

        foreach ($perCohort as $tally) {
            $totalMarriages += $tally['total'];
        }

        $threshold = max(3, intdiv($totalMarriages, 100));

        // Identify the cohort window — first / last cohort that BOTH
        // passes the sample threshold AND saw at least one divorce.
        // Everything between those two anchors stays in the window,
        // INCLUDING cohorts that didn't pass the threshold and
        // cohorts with rate == 0. That preserves the gap-visibility
        // user intent (a quiet decade between two active ones is
        // informative, dropping it would lie about the timeline).
        $keys        = array_keys($perCohort);
        $firstAnchor = null;
        $lastAnchor  = null;

        foreach ($keys as $index => $key) {
            $tally = $perCohort[$key] ?? ['total' => 1, 'divorced' => 0];

            if ($tally['total'] < $threshold) {
                continue;
            }

            if ($tally['divorced'] === 0) {
                continue;
            }

            $firstAnchor ??= $index;
            $lastAnchor = $index;
        }

        if (($firstAnchor === null) || ($lastAnchor === null)) {
            return [];
        }

        $window = array_slice(
            $perCohort,
            $firstAnchor,
            ($lastAnchor - $firstAnchor) + 1,
            true,
        );

        $rates = [];

        foreach ($window as $cohort => $cohortTally) {
            $rates[$cohort] = round($cohortTally['divorced'] / $cohortTally['total'], 4);
        }

        return $rates;
    }

    private function earliestVisibleMarriageYear(Family $family): int
    {
        $earliest = null;

        // A pending deletion of the whole record still counts until accepted,
        // as with the divorce fact. Ignore removed facts in other pending edits.
        foreach ($family->facts(['MARR'], ignore_deleted: !$family->isPendingDeletion()) as $fact) {
            $date = $fact->date();

            if (!$date->isOK()) {
                continue;
            }

            $candidate = $date->minimumDate();
            $day       = $candidate->minimumJulianDay();

            if (($day > 0) && (($earliest === null) || ($day < $earliest->minimumJulianDay()))) {
                $earliest = $candidate;
            }
        }

        return $earliest === null
            ? 0
            : GregorianDate::year($earliest->format('%@'), $earliest->year, $earliest->minimumJulianDay());
    }
}
