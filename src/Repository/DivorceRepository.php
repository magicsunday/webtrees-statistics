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
use MagicSunday\Webtrees\Statistic\Support\Calc\GregorianDate;
use MagicSunday\Webtrees\Statistic\Support\Database\DateAggregate;
use MagicSunday\Webtrees\Statistic\Support\Database\DatedEvents;
use MagicSunday\Webtrees\Statistic\Support\Database\DateJoin;
use MagicSunday\Webtrees\Statistic\Support\Database\FamiliesWithFact;
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;

use function array_filter;
use function array_keys;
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
     * decimals. The display layer renders the suffix via
     * `I18N::translate('%ss', $cohort)`. A family counts as divorced only when
     * the viewer may see the family and one of its `DIV` facts, with or without
     * a date, see {@see FamiliesWithFact::ids()}.
     *
     * A decade needs at least max(3, total_marriages / 100) marriages to
     * anchor the axis or contribute a rate. Thin and absent decades inside
     * the first and last qualifying decade remain null gaps. A qualifying
     * decade without a visible divorce has a real rate of zero.
     *
     * @return array<int, float|null>
     */
    public function divorceRateByMarriageCohort(): array
    {
        // A ranged MARR date produces two `dates` rows, so a FAM with a ranged
        // MARR surfaces twice. Collapse to one tick per FAM in PHP onto its
        // earliest marriage. The lower-bound MARR row is resolved row-coherently
        // (its d_type, d_year and d_julianday1 taken together) so a FAM whose
        // two marriages are dated in different calendars still converts the
        // cohort year from the earlier one. The divorced families come from the
        // facts the viewer may see, dated or not, because the date index holds no
        // row for a divorce without a date line and carries no privacy check.
        $divorcedFamilies = FamiliesWithFact::ids($this->tree, 'DIV');

        $rows = TreeScope::table($this->tree, 'families')
            ->join('dates AS marr', static function (JoinClause $join): void {
                DateJoin::on($join, 'marr', 'f_file', 'f_id', 'MARR');
                $join->where('marr.d_year', '<>', 0);
            })
            ->select([
                'families.f_id AS family_id',
                'marr.d_type AS marr_type',
                'marr.d_year AS marr_year',
                'marr.d_julianday1 AS marr_jd',
            ])
            ->get();

        /** @var array<string, array{marrJd: int, marrType: string, marrYear: int, divorced: bool}> $perFamily */
        $perFamily = [];

        foreach ($rows as $row) {
            $familyId = RowCast::string($row, 'family_id');
            $marrJd   = RowCast::int($row, 'marr_jd');

            if ($familyId === '') {
                continue;
            }

            if ($marrJd <= 0) {
                continue;
            }

            $divorced = isset($divorcedFamilies[$familyId]);

            if (!isset($perFamily[$familyId])) {
                $perFamily[$familyId] = [
                    'marrJd'   => $marrJd,
                    'marrType' => RowCast::string($row, 'marr_type'),
                    'marrYear' => RowCast::int($row, 'marr_year'),
                    'divorced' => $divorced,
                ];

                continue;
            }

            if ($marrJd < $perFamily[$familyId]['marrJd']) {
                $perFamily[$familyId]['marrJd']   = $marrJd;
                $perFamily[$familyId]['marrType'] = RowCast::string($row, 'marr_type');
                $perFamily[$familyId]['marrYear'] = RowCast::int($row, 'marr_year');
            }
        }

        $perCohort = [];

        foreach ($perFamily as $family) {
            // Bucket by the GREGORIAN marriage year: native d_year for
            // Gregorian/Julian, the lower-bound julian day converted otherwise.
            $marrYear = GregorianDate::year($family['marrType'], $family['marrYear'], $family['marrJd']);

            if ($marrYear === 0) {
                continue;
            }

            $cohort = intdiv($marrYear, 10) * 10;

            $perCohort[$cohort] ??= ['total' => 0, 'divorced' => 0];

            ++$perCohort[$cohort]['total'];

            if ($family['divorced']) {
                ++$perCohort[$cohort]['divorced'];
            }
        }

        // Adaptive sample threshold: 1% of total marriages, floored at 3.
        $totalMarriages = 0;

        foreach ($perCohort as $tally) {
            $totalMarriages += $tally['total'];
        }

        $threshold = max(3, intdiv($totalMarriages, 100));

        $qualifying = array_keys(array_filter(
            $perCohort,
            static fn (array $tally): bool => $tally['total'] >= $threshold,
        ));

        if ($qualifying === []) {
            return [];
        }

        $rates = [];

        foreach (range(min($qualifying), max($qualifying), 10) as $cohort) {
            $tally = $perCohort[$cohort] ?? null;

            $rates[$cohort] = (($tally !== null) && ($tally['total'] >= $threshold))
                ? round($tally['divorced'] / $tally['total'], 4)
                : null;
        }

        return $rates;
    }
}
