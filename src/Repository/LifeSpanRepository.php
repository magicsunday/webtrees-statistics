<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Repository;

use Fisharebest\Webtrees\GedcomRecord;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\StatisticsData;
use Fisharebest\Webtrees\Tree;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use MagicSunday\Webtrees\ModuleBase\Processor\NameProcessor;
use MagicSunday\Webtrees\ModuleBase\Support\Locale\IsoCountryMap;
use MagicSunday\Webtrees\Statistic\Aggregator\EventMonthTally;
use MagicSunday\Webtrees\Statistic\Model\LineChart\LineChartSeries;
use MagicSunday\Webtrees\Statistic\Model\Metric\WinterPeakScore;
use MagicSunday\Webtrees\Statistic\Model\Mortality\MortalityAnomaly;
use MagicSunday\Webtrees\Statistic\Model\Ranking\RankingEntry;
use MagicSunday\Webtrees\Statistic\Model\Record\IndividualAgeRecord;
use MagicSunday\Webtrees\Statistic\Payload\HeatmapPayload;
use MagicSunday\Webtrees\Statistic\Payload\LineChartPayload;
use MagicSunday\Webtrees\Statistic\Payload\PopulationPyramidPayload;
use MagicSunday\Webtrees\Statistic\Support\Calc\AgeBuckets;
use MagicSunday\Webtrees\Statistic\Support\Calc\CalendarSpan;
use MagicSunday\Webtrees\Statistic\Support\Calc\CenturySpan;
use MagicSunday\Webtrees\Statistic\Support\Calc\GregorianDate;
use MagicSunday\Webtrees\Statistic\Support\Calc\HeatmapPeriodBinner;
use MagicSunday\Webtrees\Statistic\Support\Calc\HistogramTrim;
use MagicSunday\Webtrees\Statistic\Support\Calc\MortalityAnomalies;
use MagicSunday\Webtrees\Statistic\Support\Database\BirthDeathPairsQuery;
use MagicSunday\Webtrees\Statistic\Support\Database\ChunkedWhereIn;
use MagicSunday\Webtrees\Statistic\Support\Database\DateAggregate;
use MagicSunday\Webtrees\Statistic\Support\Database\DatedEvents;
use MagicSunday\Webtrees\Statistic\Support\Database\LivingIds;
use MagicSunday\Webtrees\Statistic\Support\Database\LivingIndividuals;
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\GedcomScanner;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;
use MagicSunday\Webtrees\Statistic\Support\Locale\CenturyName;
use MagicSunday\Webtrees\Statistic\Support\Locale\HistoricalEventCatalog;
use MagicSunday\Webtrees\Statistic\Support\Locale\MonthName;

use function array_column;
use function array_fill_keys;
use function array_filter;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_reverse;
use function array_slice;
use function count;
use function getdate;
use function intdiv;
use function ksort;
use function max;
use function min;
use function round;
use function strcmp;
use function usort;

/**
 * Life-span aggregations for the LifeSpan tab. Wraps the public accessors
 * core's {@see StatisticsData} exposes (statsAgeQuery, topTenOldestQuery) and
 * the queries of this repository into the widget-ready shapes the tabs/life-span.phtml
 * partials consume.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class LifeSpanRepository
{
    /**
     * 10-year buckets up to "100+" — caps the histogram so the long-tail
     * outliers (a documented 110-year-old) don't stretch the x-axis. Anything ≥
     * 100 collapses onto the 100+ bucket.
     */
    private const int BUCKET_WIDTH = 10;

    private const int MAX_BUCKET = 100;

    /**
     * Minimum per-cohort sample size for the lifespan-by-sex × century
     * LineChart. A century × sex group below it carries no value (a gap in the
     * line), so a lone outlier doesn't drag the cohort mean.
     */
    private const int MIN_COHORT_SIZE = 5;

    /**
     * Minimum per-cohort sample size for the survival-function chart. A century
     * with fewer recorded BIRT+DEAT pairs is dropped from the chart entirely —
     * a 20-person cohort already lets a single death move the survival rate by
     * 5 percentage points, and below that the curve reads as noise.
     */
    private const int MIN_COHORT_SIZE_SURVIVAL = 30;

    /**
     * Age thresholds (in years) at which the survival fraction is sampled. 0 is
     * included so every cohort starts at 100 %; 100 caps the centenarian tail
     * at one anchor regardless of the documented extremes in the underlying
     * data.
     *
     * @var list<int>
     */
    private const array SURVIVAL_AGE_THRESHOLDS = [0, 10, 20, 30, 40, 50, 60, 70, 80, 90, 100];

    /**
     * Minimum recorded-deaths sample below which the {@see
     * deathWinterPeakScore()} returns null because the baseline-to-season ratio
     * is too noisy to be meaningful at lower sample sizes. 12 = at least one
     * death per calendar month on average.
     */
    private const int WINTER_PEAK_MIN_SAMPLE = 12;

    /**
     * Northern-hemisphere winter months as a `[month => true]` hash for O(1)
     * lookup. Map shape (vs a list) lets the foreach in {@see
     * deathWinterPeakScore()} test membership via `isset` without paying for an
     * `in_array` linear scan per iteration.
     */
    private const array WINTER_MONTHS = ['DEC' => true, 'JAN' => true, 'FEB' => true];

    /**
     * The twelve valid GEDCOM month codes. Acts as a whitelist when tallying
     * deaths-by-month rows so individuals without a dated BIRT/DEAT month
     * (returned by core under an empty string key) don't inflate the
     * seasonality baseline.
     */
    private const array GEDCOM_MONTHS = [
        'JAN' => true, 'FEB' => true, 'MAR' => true, 'APR' => true,
        'MAY' => true, 'JUN' => true, 'JUL' => true, 'AUG' => true,
        'SEP' => true, 'OCT' => true, 'NOV' => true, 'DEC' => true,
    ];

    /**
     * Living-individual age-band cut-offs. The buckets are designed to read as
     * life-stages (minor / young adult / working age / retired) rather than
     * equal-width decades.
     *
     * @var list<array{label: string, max: int|null}>
     */
    private const array LIVING_AGE_BANDS = [
        ['label' => '0–17', 'max' => 17],
        ['label' => '18–35', 'max' => 35],
        ['label' => '36–65', 'max' => 65],
        ['label' => '66+', 'max' => null],
    ];

    /**
     * Minimum datable death places a country must have in an anomaly year for
     * that year to be annotated with the country's historical events — a single
     * emigrant record must not pull in its host country's events.
     */
    private const int MIN_DEATHS_PER_COUNTRY = 2;

    /**
     * The lifespan observations of the tree, read once for the cards that tally
     * the birth and death pairs.
     *
     * @var list<array{century: int, years: int, sex: string}>|null
     */
    private ?array $lifespanObservations = null;

    /**
     * The lowest usable birth Julian day of each living individual, read once
     * per instance.
     *
     * @var array<int|string, int>|null
     */
    private ?array $livingBirthDays = null;

    /**
     * @param Tree           $tree        The tree the statistics are computed for
     * @param StatisticsData $data        Core accessor that already exposes the queries we need
     * @param IsoCountryMap  $isoMap      Resolves death-place strings to ISO-3166-1 alpha-2 country codes
     * @param DatedEvents    $datedEvents The dated events of the tree, read once per request
     */
    public function __construct(
        private readonly Tree $tree,
        private readonly StatisticsData $data,
        private readonly IsoCountryMap $isoMap,
        private readonly DatedEvents $datedEvents,
        private readonly LivingIds $livingIds,
    ) {
    }

    /**
     * Age-at-death distribution bucketed into 10-year bands plus a "100+"
     * overflow. Empty buckets are kept in the output so the histogram renders a
     * continuous x-axis without gaps. Has no century axis, but shares the cohort
     * decoder with the per-century surfaces, so BCE-born deceased contribute to
     * their age band like any other individual (only the degenerate year-0
     * sentinel and date-validity failures are dropped).
     *
     * @return array<string, int>
     */
    public function ageAtDeathDistribution(): array
    {
        $buckets = AgeBuckets::init(0, self::MAX_BUCKET, self::BUCKET_WIDTH);

        foreach ($this->lifespanObservations() as $observation) {
            $label = AgeBuckets::label($observation['years'], self::MAX_BUCKET, self::BUCKET_WIDTH);

            $buckets[$label] = ($buckets[$label] ?? 0) + 1;
        }

        return $buckets;
    }

    /**
     * Births grouped by decade across the entire tree — the
     * family-tree growth indicator for the TreeHealth tab. Births are
     * deduplicated to one representative row per individual first, so an
     * imprecise `BET`/`FROM` birth contributes a single tick to its lower-bound
     * decade rather than one tick to each of its two stored bounds. Leading and
     * trailing zero-decades are trimmed via {@see HistogramTrim::dropZeroEnds()}
     * so the visible range starts at the first decade with a recorded birth and
     * ends at the last; inner zero-decades stay so a gap in the recorded history
     * remains visible.
     *
     * Decade keys are integer starts (e.g. `1900` for the 1900s); the display
     * layer renders them through `I18N::translate('%ss', $decade)` so the
     * suffix follows the user's locale ("1900s", "1900er", …).
     *
     * @return array<int, int>
     */
    public function birthsByDecade(): array
    {
        $byDecade = [];

        foreach ($this->datedEvents->forFact('BIRT')->dates() as $birth) {
            $year = GregorianDate::year($birth->type, $birth->year, $birth->julianDay);

            $decade            = intdiv($year, 10) * 10;
            $byDecade[$decade] = ($byDecade[$decade] ?? 0) + 1;
        }

        if ($byDecade === []) {
            return [];
        }

        // Fill internal zero-decades so the histogram renders the
        // gaps as zero bars rather than collapsing them. Iterate
        // from the first to the last seen decade in 10-year steps.
        ksort($byDecade);
        $decadeKeys = array_keys($byDecade);
        $firstDec   = $decadeKeys[0];
        $lastDec    = $decadeKeys[array_key_last($decadeKeys)];
        $dense      = [];

        for ($d = $firstDec; $d <= $lastDec; $d += 10) {
            $dense[$d] = $byDecade[$d] ?? 0;
        }

        return HistogramTrim::dropZeroEnds($dense);
    }

    /**
     * Years whose recorded death count stands out against the surrounding
     * baseline — the statistical fingerprint of an epidemic, war or famine
     * year. Death counts are aggregated per year, then
     * {@see MortalityAnomalies::detect()} compares each year against its
     * rolling 11-year window: the window median is the expected baseline, and a
     * year is flagged when its standard score reaches `$zScoreThreshold`. Only
     * years with a full window on both sides are considered, so the most recent
     * and oldest years are never falsely flagged. The anomalies are selected by
     * descending standard score, capped at `$topN`, and returned chronologically.
     *
     * Each anomaly is then annotated with the broadly-documented historical
     * events it coincides with ({@see HistoricalEventCatalog}), correlated via
     * the countries the year's death places resolve to: only a country with at
     * least {@see MIN_DEATHS_PER_COUNTRY} distinct individuals dying there that
     * year counts, so a single emigrant record cannot pull in its host
     * country's events.
     *
     * @param float $zScoreThreshold Minimum standard score for a year to count as an anomaly
     * @param int   $topN            Maximum number of anomaly years to return
     *
     * @return list<MortalityAnomaly>
     */
    public function mortalityAnomalies(float $zScoreThreshold = 2.0, int $topN = 10): array
    {
        // Count distinct individuals per year: webtrees stores two `dates` rows
        // for an imprecise date (its lower and upper bound), so a row count would
        // double an individual whose death is recorded as ABT / BET … AND … .
        $rows = TreeScope::table($this->tree, 'dates')
            ->where('d_fact', '=', 'DEAT')
            ->whereIn('d_type', ['@#DGREGORIAN@', '@#DJULIAN@'])
            ->where('d_year', '>', 0)
            ->groupBy('d_year')
            ->select(['d_year', new Expression('COUNT(DISTINCT d_gid) AS deaths')])
            ->get();

        $deathsByYear = [];

        foreach ($rows as $row) {
            $year = RowCast::int($row, 'd_year');

            if ($year <= 0) {
                continue;
            }

            $deathsByYear[$year] = RowCast::int($row, 'deaths');
        }

        $detected        = MortalityAnomalies::detect($deathsByYear, $zScoreThreshold, $topN);
        $countriesByYear = $this->deathPlaceCountriesByYear(array_column($detected, 'year'));

        $anomalies = [];

        foreach ($detected as $anomaly) {
            $countries = $countriesByYear[$anomaly['year']] ?? [];

            $anomalies[] = new MortalityAnomaly(
                year: $anomaly['year'],
                deaths: $anomaly['deaths'],
                baseline: $anomaly['baseline'],
                multiplier: $anomaly['multiplier'],
                zScore: $anomaly['zScore'],
                events: HistoricalEventCatalog::labelsFor($anomaly['year'], $countries),
            );
        }

        return $anomalies;
    }

    /**
     * The ISO-3166-1 alpha-2 countries that each of the given years' death
     * places resolve to, restricted to countries with at least
     * {@see MIN_DEATHS_PER_COUNTRY} *distinct individuals* whose death place that
     * year resolves to the country. Counting individuals (not `dates` rows)
     * keeps an imprecise date — for which webtrees stores two bound rows — from
     * crossing the threshold on its own. Death places are read from each
     * individual's GEDCOM (the `dates` table does not carry the place) and
     * resolved via {@see IsoCountryMap::resolveFromPlace()}. Years with no
     * qualifying country are omitted.
     *
     * Resolution relies on the death place carrying a recognisable country
     * segment ("…, Germany"). A place recorded as bare "City, State" without a
     * country (common in some regions) does not resolve to its country, so that
     * year simply stays unannotated rather than being mis-attributed.
     *
     * @param list<int> $years The anomaly years to resolve
     *
     * @return array<int, list<string>> Year → list of qualifying ISO-3166-1 alpha-2 codes
     */
    private function deathPlaceCountriesByYear(array $years): array
    {
        if ($years === []) {
            return [];
        }

        $rows = TreeScope::table($this->tree, 'dates')
            ->where('d_fact', '=', 'DEAT')
            ->whereIn('d_type', ['@#DGREGORIAN@', '@#DJULIAN@'])
            ->whereIn('d_year', $years)
            ->join('individuals', static function (JoinClause $join): void {
                $join
                    ->on('i_file', '=', 'd_file')
                    ->on('i_id', '=', 'd_gid');
            })
            ->select(['d_year', 'd_gid', 'i_gedcom'])
            ->get();

        // [year][iso2][individualXref => true] — the inner set deduplicates the
        // two date-bound rows webtrees writes for an imprecise death date.
        /** @var array<int, array<string, array<string, bool>>> $individuals */
        $individuals = [];

        foreach ($rows as $row) {
            $year  = RowCast::int($row, 'd_year');
            $place = GedcomScanner::extractEventPlace(RowCast::string($row, 'i_gedcom'), 'DEAT');

            if ($place === null) {
                continue;
            }

            $iso2 = $this->isoMap->resolveFromPlace($place);

            if ($iso2 === null) {
                continue;
            }

            $individuals[$year][$iso2][RowCast::string($row, 'd_gid')] = true;
        }

        $countriesByYear = [];

        foreach ($individuals as $year => $isoIndividuals) {
            $countries = [];

            foreach ($isoIndividuals as $iso2 => $individualSet) {
                if (count($individualSet) >= self::MIN_DEATHS_PER_COUNTRY) {
                    $countries[] = $iso2;
                }
            }

            if ($countries !== []) {
                $countriesByYear[$year] = $countries;
            }
        }

        return $countriesByYear;
    }

    /**
     * Age-at-death samples grouped by birth century. Each entry carries the raw
     * integer ages so the consumer (typically the chart-lib BoxPlot widget) can
     * compute quartiles, whiskers and outliers itself. Ages are whole years via
     * {@see CalendarSpan::wholeYears()}, so a death before the first birthday is
     * a valid age of zero, also when both events fall on the same day. A death
     * before the birth date and an age above the tree's plausible-age cap are
     * filtered out. BCE birth years fold into negative centuries rather than
     * being dropped.
     *
     * Cohorts below {@see self::MIN_COHORT_SIZE} samples are skipped — a
     * five-number summary on a 1-person cohort is noise.
     *
     * @return list<array{century: int, values: list<int>, n: int}>
     */
    public function deathAgeDistributionByCentury(): array
    {
        /** @var array<int, list<int>> $cohorts */
        $cohorts = [];

        foreach ($this->lifespanObservations() as $observation) {
            $cohorts[$observation['century']][] = $observation['years'];
        }

        if ($cohorts === []) {
            return [];
        }

        ksort($cohorts);
        $out = [];

        foreach ($cohorts as $century => $ages) {
            $n = count($ages);

            if ($n < self::MIN_COHORT_SIZE) {
                continue;
            }

            $out[] = [
                'century' => $century,
                'values'  => $ages,
                'n'       => $n,
            ];
        }

        return $out;
    }

    /**
     * Running cumulative population: for each decade in the visible birth
     * window, the total number of individuals born up to and including that
     * decade. Layers a running sum on top of the existing {@see
     * birthsByDecade()} payload — same decade keys, same trimmed window,
     * monotonically non-decreasing values.
     *
     * Empty when no dated birth exists.
     *
     * Decade keys are integer starts (e.g. `1900` for the 1900s); the display
     * layer renders them through `I18N::translate('%ss', $decade)`.
     *
     * @return array<int, int>
     */
    public function cumulativeBirthsByDecade(): array
    {
        $byDecade = $this->birthsByDecade();

        if ($byDecade === []) {
            return [];
        }

        $running    = 0;
        $cumulative = [];

        foreach ($byDecade as $decade => $count) {
            $running += $count;
            $cumulative[$decade] = $running;
        }

        return $cumulative;
    }

    /**
     * Winter-peak indicator for deaths — relative density of December + January
     * + February death events compared to a perfectly-even 12-month baseline.
     * Returns null when fewer than {@see self::WINTER_PEAK_MIN_SAMPLE} dated
     * deaths are recorded (below that threshold the score is too noisy to be
     * meaningful).
     *
     * Score = (winterDeaths / 3) / (totalDeaths / 12); 1.0 means the season
     * carries its proportional share, > 1.0 means an actual winter peak, < 1.0
     * means winter is under-represented.
     */
    public function deathWinterPeakScore(): ?WinterPeakScore
    {
        $monthCounts = EventMonthTally::countByMonth($this->datedEvents->forFact('DEAT'));

        // The tally already drops month-less deaths and counts each
        // deceased individual once (a ranged DEAT would otherwise split
        // across two months and inflate the baseline), so the GEDCOM_MONTHS
        // whitelist below is now a defensive guard rather than the filter
        // that keeps the seasonality numerator and denominator aligned.
        $total       = 0;
        $winterCount = 0;

        foreach ($monthCounts as $month => $count) {
            if (!isset(self::GEDCOM_MONTHS[$month])) {
                continue;
            }

            $total += $count;

            if (isset(self::WINTER_MONTHS[$month])) {
                $winterCount += $count;
            }
        }

        if ($total < self::WINTER_PEAK_MIN_SAMPLE) {
            return null;
        }

        $score = round(($winterCount / 3) / ($total / 12), 2);

        return new WinterPeakScore(score: $score, seasonCount: $winterCount, total: $total);
    }

    /**
     * Top-N oldest deceased individuals across the tree. Each row carries the
     * XREF, display name and age in years, so two same-named individuals stay
     * distinct.
     *
     * @param int $limit Maximum number of rows to return.
     *
     * @return list<RankingEntry>
     */
    public function topOldestDeceased(int $limit): array
    {
        return $this->shapeOldest(
            $this->data->topTenOldestQuery('ALL', $limit),
        );
    }

    /**
     * Top-N oldest living individuals across the tree. Same shape as {@see
     * topOldestDeceased()} — age is the difference between today and the BIRT
     * date.
     *
     * @param int $limit Maximum number of rows to return.
     *
     * @return list<RankingEntry>
     */
    public function topOldestLiving(int $limit): array
    {
        // The candidate cut-off precedes the privacy and date checks. Keep
        // a margin so hidden candidates or unusable dates do not immediately
        // leave the card short, then rank the valid candidates.
        $overFetch  = ($limit > 0) ? ($limit * 3) : $limit;
        $candidates = $this->oldestLivingCandidates($overFetch);

        if ($limit > 0) {
            $candidates = array_slice($candidates, 0, $limit);
        }

        return array_map(
            fn (array $candidate): RankingEntry => new RankingEntry(
                $candidate['individual']->xref(),
                $this->plainName($candidate['individual']),
                $candidate['years'],
            ),
            $candidates,
        );
    }

    /**
     * Single oldest-deceased record holder: the individual with the highest
     * shown age (ties go to the larger DEAT − BIRT julian-day delta, then to the
     * lower XREF), capped at the tree's MAX_ALIVE_AGE preference so a single typo
     * cannot win the slot. Used by the Hall-of-Fame widget on the Overview tab.
     */
    public function oldestDeceasedRecord(): ?IndividualAgeRecord
    {
        $maxAge = LivingIndividuals::maxAliveAge($this->tree);

        // Scan the top-N for the plausible ages (≤ MAX_ALIVE_AGE), because
        // data-entry typos like "DEAT 9999" otherwise steal the slot. The scan
        // depth below is enough, real outliers always have a real record-holder
        // just below them. The core query orders by the raw day span only, so
        // the winner is picked here by the shown age, the exact span and the
        // XREF, the order of the ranking list.
        $candidates = [];

        foreach ($this->data->topTenOldestQuery('ALL', 10) as $entry) {
            $span = $this->resolveDeceasedSpan($entry);

            if ($span === null) {
                continue;
            }

            $years = CalendarSpan::wholeYears($span['birthJd'], $span['deathJd']);

            if ($years <= 0) {
                continue;
            }

            if ($years > $maxAge) {
                continue;
            }

            $candidates[] = [
                'individual' => $span['individual'],
                'years'      => $years,
                'span'       => $span['deathJd'] - $span['birthJd'],
            ];
        }

        if ($candidates === []) {
            return null;
        }

        usort(
            $candidates,
            static fn (array $a, array $b): int => [$b['years'], $b['span'], $a['individual']->xref()]
                <=> [$a['years'], $a['span'], $b['individual']->xref()],
        );

        return new IndividualAgeRecord(individual: $candidates[0]['individual'], ageYears: $candidates[0]['years']);
    }

    /**
     * Single oldest-living record holder: the living individual, by the shared
     * definition of {@see LivingIndividuals}, whose BIRT julian-day is earliest
     * in the tree.
     */
    public function oldestLivingRecord(): ?IndividualAgeRecord
    {
        // The candidates come sorted, so the first one with a positive age is
        // the record holder, and among equal birth days the first XREF in byte order wins.
        foreach ($this->oldestLivingCandidates(10) as $candidate) {
            if ($candidate['years'] > 0) {
                return new IndividualAgeRecord(individual: $candidate['individual'], ageYears: $candidate['years']);
            }
        }

        return null;
    }

    /**
     * The oldest living individuals, with a usable birth date, ordered by birth
     * day and then by XREF in byte order. With no DEAT date, the age is today
     * minus the BIRT Julian day. The candidates are sorted again
     * here by the birth day of the parsed date and then by XREF, because the
     * cut-off ranks by the lowest stored bound of a ranged date.
     *
     * @param int $fetch How many individuals the cut-off keeps.
     *
     * @return list<array{individual: Individual, birthJd: int, years: int}>
     */
    private function oldestLivingCandidates(int $fetch): array
    {
        $todayJulianDay = LivingIndividuals::todayJulianDay();
        $maxAge         = LivingIndividuals::maxAliveAge($this->tree);
        $candidates     = [];

        foreach ($this->livingIndividualsByBirth($fetch) as $individual) {
            $birthDate = $individual->getBirthDate();

            if (!$birthDate->isOK()) {
                continue;
            }

            $birthJd = $birthDate->minimumJulianDay();

            // A birth after today is a typing error and has no age.
            if (($birthJd <= 0) || ($birthJd > $todayJulianDay)) {
                continue;
            }

            $years = CalendarSpan::wholeYears($birthJd, $todayJulianDay);

            // A living person whose birth is a range that starts before the
            // horizon has an age above the maximum only by the lower bound.
            if ($years > $maxAge) {
                continue;
            }

            $candidates[] = [
                'individual' => $individual,
                'birthJd'    => $birthJd,
                'years'      => $years,
            ];
        }

        usort(
            $candidates,
            static fn (array $a, array $b): int => self::compareLivingBirths(
                $a['birthJd'],
                $a['individual']->xref(),
                $b['birthJd'],
                $b['individual']->xref(),
            ),
        );

        return $candidates;
    }

    /**
     * The living individuals, by the shared definition of {@see
     * LivingIndividuals}, with a usable birth date, the earliest birth first.
     * Equal birth days are ordered by XREF in byte order. The cut-off applies
     * to the shared birth-day map before records are loaded and checked for
     * access, so hidden candidates do not reach the caller.
     *
     * @param int $limit How many candidate XREFs to keep before access checks
     *
     * @return Collection<int, Individual>
     */
    private function livingIndividualsByBirth(int $limit): Collection
    {
        $ranked = [];

        foreach ($this->livingBirthDays() as $id => $birthJd) {
            $ranked[] = ['id' => (string) $id, 'birthJd' => $birthJd];
        }

        // The earliest birth first, equal days by id in byte order, so the cap
        // keeps the same individuals on every run.
        usort(
            $ranked,
            static fn (array $a, array $b): int => self::compareLivingBirths(
                $a['birthJd'],
                $a['id'],
                $b['birthJd'],
                $b['id'],
            ),
        );

        $ids = array_map(
            static fn (array $entry): string => $entry['id'],
            array_slice($ranked, 0, $limit),
        );

        $individuals = [];

        foreach (ChunkedWhereIn::get(TreeScope::table($this->tree, 'individuals'), 'i_id', $ids) as $row) {
            $individual = Registry::individualFactory()->mapper($this->tree)($row);

            $individuals[$individual->xref()] = $individual;
        }

        $ordered = [];

        foreach ($ids as $id) {
            if (isset($individuals[$id])) {
                $ordered[] = $individuals[$id];
            }
        }

        return (new Collection($ordered))->filter(GedcomRecord::accessFilter());
    }

    /**
     * Compare by earliest birth day, then by XREF in byte order (not numeric order).
     */
    private static function compareLivingBirths(int $dayA, string $xrefA, int $dayB, string $xrefB): int
    {
        $byDay = $dayA <=> $dayB;

        return $byDay !== 0 ? $byDay : strcmp($xrefA, $xrefB);
    }

    /**
     * The lowest usable birth Julian day of every living individual, read once.
     * A birth range writes one row per bound, so the lowest one counts, and a
     * date-less birth row with a day of zero never wins it.
     *
     * @return array<int|string, int>
     */
    private function livingBirthDays(): array
    {
        if ($this->livingBirthDays === null) {
            $this->livingBirthDays = [];

            $rows = ChunkedWhereIn::get(
                DB::table('dates')
                    ->where('d_file', '=', $this->tree->id())
                    ->where('d_fact', '=', 'BIRT')
                    ->where('d_julianday1', '>', 0)
                    ->groupBy('d_gid')
                    ->select(['d_gid', new Expression('MIN(d_julianday1) AS birth_jd')]),
                'd_gid',
                $this->livingIds->xrefs(),
            );

            foreach ($rows as $row) {
                $this->livingBirthDays[RowCast::string($row, 'd_gid')] = RowCast::int($row, 'birth_jd');
            }
        }

        return $this->livingBirthDays;
    }

    /**
     * Mean lifespan grouped by birth-century × sex. Returns the standard
     * `{categories, series}` shape so it can feed straight into the chart-lib
     * LineChart multi-series render path — categories are the localised century
     * labels in chronological order, two series (Male / Female). Per-cohort
     * sample counts below {@see MIN_COHORT_SIZE} carry no value, a gap in the
     * line, so a single outlier doesn't dominate the visual. The axis runs from
     * the first to the last century in which a sex reaches that count. Lifespans are whole
     * years, and a death before the first birthday counts as zero years.
     */
    public function averageLifespanBySexAndCentury(): LineChartPayload
    {
        // Per-birth-century × sex aggregation. Sums of whole years divided
        // by sample counts produce the cohort mean, both numerator and
        // denominator live in PHP.
        /** @var array<int, array{M: array{sum: int, n: int}, F: array{sum: int, n: int}}> $cohorts */
        $cohorts = [];

        foreach ($this->lifespanObservations() as $observation) {
            $sex = $observation['sex'];

            if (($sex !== 'M') && ($sex !== 'F')) {
                continue;
            }

            $cohorts[$observation['century']] ??= ['M' => ['sum' => 0, 'n' => 0], 'F' => ['sum' => 0, 'n' => 0]];
            $cohorts[$observation['century']][$sex]['sum'] += $observation['years'];
            ++$cohorts[$observation['century']][$sex]['n'];
        }

        if ($cohorts === []) {
            return new LineChartPayload(categories: [], series: []);
        }

        ksort($cohorts);

        $categories          = [];
        $maleValues          = [];
        $femaleValues        = [];
        $maleTooltips        = [];
        $femaleTooltips      = [];
        $maleTooltipLabels   = [];
        $femaleTooltipLabels = [];

        $qualifying = array_keys(
            array_filter(
                $cohorts,
                static fn (array $perSex): bool => ($perSex['M']['n'] >= self::MIN_COHORT_SIZE)
                    || ($perSex['F']['n'] >= self::MIN_COHORT_SIZE),
            )
        );

        foreach (CenturySpan::covering($qualifying) as $century) {
            $perSex = $cohorts[$century] ?? ['M' => ['sum' => 0, 'n' => 0], 'F' => ['sum' => 0, 'n' => 0]];

            $categories[] = CenturyName::compactLabel($century);

            $maleAverage = $perSex['M']['n'] >= self::MIN_COHORT_SIZE
                ? round($perSex['M']['sum'] / $perSex['M']['n'], 1)
                : null;
            $femaleAverage = $perSex['F']['n'] >= self::MIN_COHORT_SIZE
                ? round($perSex['F']['sum'] / $perSex['F']['n'], 1)
                : null;
            $maleValues[]   = $maleAverage;
            $femaleValues[] = $femaleAverage;

            $maleTooltips[] = $maleAverage !== null
                ? I18N::translate(
                    '%1$s years (n = %2$s)',
                    I18N::number($maleAverage, 1),
                    I18N::number($perSex['M']['n']),
                )
                : I18N::translate('no data (n < %s)', I18N::number(self::MIN_COHORT_SIZE));
            $femaleTooltips[] = $femaleAverage !== null
                ? I18N::translate(
                    '%1$s years (n = %2$s)',
                    I18N::number($femaleAverage, 1),
                    I18N::number($perSex['F']['n']),
                )
                : I18N::translate('no data (n < %s)', I18N::number(self::MIN_COHORT_SIZE));

            $longLabel             = CenturyName::longLabel($century);
            $maleTooltipLabels[]   = $longLabel;
            $femaleTooltipLabels[] = $longLabel;
        }

        return new LineChartPayload(
            categories: $categories,
            series: [
                new LineChartSeries(
                    name: I18N::translate('Male'),
                    values: $maleValues,
                    tooltips: $maleTooltips,
                    tooltipLabels: $maleTooltipLabels,
                    class: 'male',
                ),
                new LineChartSeries(
                    name: I18N::translate('Female'),
                    values: $femaleValues,
                    tooltips: $femaleTooltips,
                    tooltipLabels: $femaleTooltipLabels,
                    class: 'female',
                ),
            ],
        );
    }

    /**
     * Survival curve per birth century. For every individual with a recorded
     * BIRT+DEAT pair, derives the lifespan in whole years and counts at each
     * {@see SURVIVAL_AGE_THRESHOLDS} threshold how many cohort members reached
     * at least that age. The fraction is rendered as a percentage relative to
     * the cohort size at age 0 (the full count of individuals with both events
     * recorded), so every series starts at 100 % and falls monotonically.
     * Centuries below {@see MIN_COHORT_SIZE_SURVIVAL} are dropped entirely — a
     * 20-person cohort already lets one death shift a threshold by 5 percentage
     * points.
     */
    public function survivalFunctionByCentury(): LineChartPayload
    {
        /** @var array<int, array{size: int, ages: list<int>}> $cohorts */
        $cohorts = [];

        foreach ($this->lifespanObservations() as $observation) {
            $cohorts[$observation['century']] ??= ['size' => 0, 'ages' => []];
            ++$cohorts[$observation['century']]['size'];
            $cohorts[$observation['century']]['ages'][] = $observation['years'];
        }

        if ($cohorts === []) {
            return new LineChartPayload(categories: [], series: []);
        }

        ksort($cohorts);

        $categories = array_map(
            static fn (int $age): string => (string) $age,
            self::SURVIVAL_AGE_THRESHOLDS,
        );

        $series = [];

        foreach ($cohorts as $century => $cohort) {
            if ($cohort['size'] < self::MIN_COHORT_SIZE_SURVIVAL) {
                continue;
            }

            $values        = [];
            $tooltips      = [];
            $tooltipLabels = [];

            foreach (self::SURVIVAL_AGE_THRESHOLDS as $threshold) {
                $survivors = 0;

                foreach ($cohort['ages'] as $age) {
                    if ($age >= $threshold) {
                        ++$survivors;
                    }
                }

                $share           = round(($survivors / $cohort['size']) * 100, 1);
                $values[]        = $share;
                $tooltipLabels[] = I18N::translate('Age %s', I18N::number($threshold));
                $tooltips[]      = I18N::translate(
                    '%1$s %% (%2$s of %3$s individuals reached this age)',
                    I18N::number($share, 1),
                    I18N::number($survivors),
                    I18N::number($cohort['size']),
                );
            }

            $series[] = new LineChartSeries(
                name: CenturyName::compactLabel($century),
                values: $values,
                tooltips: $tooltips,
                tooltipLabels: $tooltipLabels,
            );
        }

        if ($series === []) {
            return new LineChartPayload(categories: [], series: []);
        }

        return new LineChartPayload(
            categories: $categories,
            series: $series,
        );
    }

    /**
     * Age-at-death distribution split by sex, faceted by birth century — the
     * payload behind the population-pyramid widget. Reuses the exact cohort
     * definition the box-plot sibling ({@see deathAgeDistributionByCentury()})
     * applies: one BIRT+DEAT pair per individual, birth-century classification,
     * and age in whole years. Both cards leave out lifespans above the tree's
     * plausibility ceiling and keep zero-year lifespans. An infant death
     * belongs in the youngest band.
     *
     * Bands are emitted oldest-first (100+ at the top) so the chart reads as a
     * conventional pyramid with the youngest cohort at the base. Centuries with
     * no qualifying death never enter the output, so the picker only ever lists
     * populated columns. An empty tree yields empty axes, which the widget
     * renders as its empty state.
     */
    public function deathsByCenturyAgeBandSex(): PopulationPyramidPayload
    {
        $bands = $this->ageBandLabels();

        // Two flat `[century][band] => count` tallies kept separate per sex.
        // Building the `{m, f}` cells as literals at the end (rather than
        // mutating a pre-filled map through a dynamic band key) keeps the
        // static array{m: int, f: int} shape the payload constructor expects.
        /** @var array<int, array<string, int>> $male */
        $male = [];
        /** @var array<int, array<string, int>> $female */
        $female = [];
        /** @var array<int, bool> $seenCenturies */
        $seenCenturies = [];

        foreach ($this->lifespanObservations() as $observation) {
            $sex = $observation['sex'];

            if (($sex !== 'M') && ($sex !== 'F')) {
                continue;
            }

            $century = $observation['century'];
            $band    = $this->ageBandLabel($observation['years']);

            $seenCenturies[$century] = true;

            if ($sex === 'F') {
                $female[$century][$band] = ($female[$century][$band] ?? 0) + 1;
            } else {
                $male[$century][$band] = ($male[$century][$band] ?? 0) + 1;
            }
        }

        if ($seenCenturies === []) {
            return new PopulationPyramidPayload(groups: [], bands: [], data: []);
        }

        ksort($seenCenturies);

        $centuries = [];
        $data      = [];

        foreach ($seenCenturies as $century => $_present) {
            $centuries[] = CenturyName::compactLabel($century);

            $column = [];

            foreach ($bands as $band) {
                // Map the sex tally onto the widget's neutral two-sided cell:
                // male → left, female → right (the LifeSpan card pins the
                // captions to match).
                $column[] = [
                    'left'  => $male[$century][$band] ?? 0,
                    'right' => $female[$century][$band] ?? 0,
                ];
            }

            $data[] = $column;
        }

        return new PopulationPyramidPayload(
            groups: $centuries,
            bands: $bands,
            data: $data,
        );
    }

    /**
     * Events of one fact type faceted by period × calendar month — feeds the
     * chart-lib heatmap on the LifeSpan tab. Each date with a known year and
     * month contributes one tick to the `period × (month − 1)` cell. Gregorian
     * and Julian dates are taken as stored, other calendars are converted by
     * {@see GregorianDate}. A period starts at the base width of
     * {@see HeatmapPeriodBinner} and widens so the grid stays compact however far
     * back the tree reaches.
     *
     * Rows are dense from the first to the last period that carries any event
     * (one step per period width). Inner empty periods stay as all-zero rows, so a
     * gap in the recorded history reads as a blank band rather than collapsing.
     * Leading and trailing empty periods never appear because a period row is
     * only seeded once an event lands in it. A row label is the period-start
     * year, followed by the era marker for a period before the common era
     * ("100 BCE"). The columns are the abbreviated month names, with the full
     * names carried alongside for the tooltip.
     *
     * @param string $fact GEDCOM fact tag to tally (e.g. `BIRT`, `DEAT`)
     *
     * @return HeatmapPayload Period rows × twelve month columns of event counts, with the period width it binned by
     */
    public function eventHeatmapByPeriodMonth(string $fact): HeatmapPayload
    {
        // The shared set holds one lower-bound entry per individual, so a range
        // date (`BET … AND …`), which webtrees stores as two `dates` rows, counts
        // the individual ONCE in its lower-bound period/month instead of seeding
        // a second cell from the upper-bound row. The year-0 sentinel never
        // reaches the set, BCE (negative) years do, and the adaptive period width
        // below stops a far-back event from ballooning the matrix into hundreds
        // of empty rows. A date without a month is skipped, a non-Gregorian month
        // index is converted, not read literally, and a future lower bound is
        // cut on the GREGORIAN year, because a non-Gregorian native year (Hebrew
        // 5784, An XII) is not comparable to `$currentYear`.
        $currentYear = getdate()['year'];

        /** @var list<array{year: int, month: int}> $events */
        $events = [];
        $years  = [];

        foreach ($this->datedEvents->forFact($fact)->dates() as $date) {
            if ($date->month < 1) {
                continue;
            }

            [$year, $month] = GregorianDate::fromEventRow(
                $date->type,
                $date->year,
                $date->month,
                $date->day,
                $date->julianDay,
            );

            // Drop a non-physical future lower bound (a typo dated past today),
            // measured on the converted Gregorian year.
            if ($year > $currentYear) {
                continue;
            }

            $events[] = ['year' => $year, 'month' => $month];
            $years[]  = $year;
        }

        if ($years === []) {
            return new HeatmapPayload(rows: [], cols: [], values: []);
        }

        // Widen the base period (BASE_PERIOD_YEARS) up the ladder until the dense
        // fill from the earliest to the latest event fits the row cap, so a
        // BCE-to-modern tree collapses into a legible matrix, not millennia of blanks.
        $periodYears = HeatmapPeriodBinner::pickPeriodYears(min($years), max($years));

        /** @var array<int, array<int, int>> $byPeriodMonth Period start year → month index (0-11) → count */
        $byPeriodMonth = [];

        foreach ($events as $event) {
            $period     = HeatmapPeriodBinner::periodStart($event['year'], $periodYears);
            $monthIndex = $event['month'] - 1;

            $byPeriodMonth[$period][$monthIndex] = ($byPeriodMonth[$period][$monthIndex] ?? 0) + 1;
        }

        ksort($byPeriodMonth);
        $periodKeys  = array_keys($byPeriodMonth);
        $firstPeriod = $periodKeys[0] ?? 0;
        $lastPeriod  = $periodKeys[count($periodKeys) - 1] ?? 0;

        $rowLabels = [];
        $values    = [];

        for ($period = $firstPeriod; $period <= $lastPeriod; $period += $periodYears) {
            // BCE period rows carry the era marker; CE rows stay the bare
            // period-start year the existing axis renders.
            $rowLabels[] = ($period < 0)
                ? I18N::translate('%s BCE', (string) (-$period))
                : (string) $period;

            $monthCounts = $byPeriodMonth[$period] ?? [];
            $rowValues   = [];

            for ($monthIndex = 0; $monthIndex < 12; ++$monthIndex) {
                $rowValues[] = $monthCounts[$monthIndex] ?? 0;
            }

            $values[] = $rowValues;
        }

        return new HeatmapPayload(
            rows: $rowLabels,
            cols: MonthName::abbreviated(),
            values: $values,
            colTitles: MonthName::ordered(),
            periodYears: $periodYears,
        );
    }

    /**
     * Column set that the lifespan observation query selects on top of {@see
     * BirthDeathPairsQuery}, so the per-individual aggregation collapses the
     * range rows of a date.
     *
     * Webtrees writes TWO rows into the `dates` table for every BET..AND /
     * FROM..TO date (one per range bound), so a JOIN without `GROUP BY
     * individuals.i_id` would see the same individual twice and double-count
     * them. Aggregating the earliest BIRT julian-day with
     * `MIN(birth.d_julianday1)` and the latest DEAT julian-day with
     * `MAX(death.d_julianday2)` collapses the doubled rows into a single
     * per-individual lifespan; the convention also matches webtrees core's
     * `death.d_julianday2 - birth.d_julianday1` idiom (see
     * `StatisticsData::averageLifespan*` queries) which produces the
     * maximum-possible lifespan for year-only / modifier rows instead of the
     * lower-bound figure the inline `d_julianday1` pair returned previously.
     *
     * @return list<Expression<non-falsy-string>>
     */
    private function aggregatedPairColumns(): array
    {
        return [
            DateAggregate::min('birth', 'd_type', 'birth_type'),
            DateAggregate::min('birth', 'd_year', 'birth_year'),
            DateAggregate::min('birth', 'd_julianday1', 'birth_jd'),
            DateAggregate::max('death', 'd_julianday2', 'death_jd'),
        ];
    }

    /**
     * Decode one row from {@see BirthDeathPairsQuery} into a `[century, years]`
     * tuple, applying every date-validity guard of a lifespan observation.
     * Returns null when the row should be skipped:
     * the degenerate unparseable year 0, missing julian-day anchors, death-before-
     * birth, or a lifespan above the plausibility ceiling. A death on the day of
     * birth is a valid lifespan of zero years. BCE (negative) birth years are
     * kept and fold into negative centuries through {@see
     * CenturyName::fromYear()}. Callers use the tuple as it is.
     *
     * @return array{century: int, years: int}|null
     */
    private function birthDeathCohortOrNull(object $row, int $maxAge): ?array
    {
        $birthJd = RowCast::int($row, 'birth_jd');
        $deathJd = RowCast::int($row, 'death_jd');

        if ($birthJd <= 0) {
            return null;
        }

        // The century key is the GREGORIAN birth year: native d_year for
        // Gregorian/Julian, the lower-bound julian day converted for every other
        // calendar. The year-0 guard then still catches the unparseable
        // Gregorian/Julian sentinel (a converted non-Gregorian year is never 0).
        $year = GregorianDate::year(
            RowCast::string($row, 'birth_type'),
            RowCast::int($row, 'birth_year'),
            $birthJd,
        );

        if ($year === 0) {
            return null;
        }

        if ($deathJd < $birthJd) {
            return null;
        }

        $years = CalendarSpan::wholeYears($birthJd, $deathJd);

        if ($years > $maxAge) {
            return null;
        }

        return [
            'century' => CenturyName::fromYear($year),
            'years'   => $years,
        ];
    }

    /**
     * One observation per individual with a plausible birth and death date:
     * the Gregorian birth century, the lifespan in whole years and the sex. A
     * death before the first birthday is a valid observation of zero years. The
     * cards that tally the birth and death pairs share one read of them, the
     * sex-aware ones filter on the sex.
     *
     * @return list<array{century: int, years: int, sex: string}>
     */
    private function lifespanObservations(): array
    {
        if ($this->lifespanObservations !== null) {
            return $this->lifespanObservations;
        }

        $maxAge = LivingIndividuals::maxAliveAge($this->tree);

        // Collapse the two-row range-date encoding to one lifespan per
        // individual (`GROUP BY individuals.i_id` with MIN of the birth julian
        // day and MAX of the death julian day), so a ranged BIRT or DEAT counts
        // the person once instead of once per range bound.
        $rows = BirthDeathPairsQuery::for($this->tree)
            ->select([
                'i_sex AS sex',
                ...$this->aggregatedPairColumns(),
            ])
            ->groupBy('individuals.i_id', 'individuals.i_sex')
            ->cursor();

        $observations = [];

        foreach ($rows as $row) {
            $cohort = $this->birthDeathCohortOrNull($row, $maxAge);

            if ($cohort === null) {
                continue;
            }

            $observations[] = [
                'century' => $cohort['century'],
                'years'   => $cohort['years'],
                'sex'     => RowCast::string($row, 'sex'),
            ];
        }

        return $this->lifespanObservations = $observations;
    }

    /**
     * Living-individual count grouped by life-stage age-band. The
     * `data-widget=donut` partial reads this as `[{label, value, class}]`; the
     * `class` slot is wired through to the SVG slice so the CSS palette can
     * colour them consistently with the existing donut widgets.
     *
     * Each individual counts once with the lowest usable birth Julian day of its
     * birth rows, so an imprecise `BET`/`FROM` birth — two stored rows —
     * contributes its lower-bound (oldest) age once instead of being tallied
     * into a band for each of its two bounds.
     *
     * @return list<array{label: string, value: int, class: string}>
     */
    public function livingByAgeBand(): array
    {
        $todayJulianDay = LivingIndividuals::todayJulianDay();

        $bandCounts = array_fill_keys(
            array_map(static fn (array $b): string => $b['label'], self::LIVING_AGE_BANDS),
            0,
        );

        // Age each individual calendar-aware against today. The read keeps only
        // a positive birth Julian day; only a future-dated birth
        // (typo) has no meaningful band and drops. A birth exactly today is a
        // valid age-0 individual and stays.
        foreach ($this->livingBirthDays() as $birthJd) {
            if ($birthJd > $todayJulianDay) {
                continue;
            }

            $band              = $this->bandLabel(CalendarSpan::wholeYears($birthJd, $todayJulianDay));
            $bandCounts[$band] = ($bandCounts[$band] ?? 0) + 1;
        }

        $palette = ['age-band-0', 'age-band-1', 'age-band-2', 'age-band-3'];
        $entries = [];
        $index   = 0;

        foreach ($bandCounts as $label => $count) {
            $entries[] = [
                'label' => $label,
                'value' => $count,
                'class' => $palette[$index] ?? 'age-band-default',
            ];
            ++$index;
        }

        return $entries;
    }

    /**
     * Resolve a core oldest-query row to the individual and the birth/death
     * Julian days an age-at-death span is measured between, or null when the row
     * carries no individual or a non-positive / inverted span. Shared by the
     * single-record holder and the ranking list so the deceased-span rule —
     * earliest birth to latest death, both strictly positive — lives once.
     *
     * @param object $entry A `{individual, …}` row from {@see StatisticsData::topTenOldestQuery()}
     *
     * @return array{individual: Individual, birthJd: int, deathJd: int}|null
     */
    private function resolveDeceasedSpan(object $entry): ?array
    {
        $individual = $entry->individual ?? null;

        if (!$individual instanceof Individual) {
            return null;
        }

        $birthJd = $individual->getBirthDate()->minimumJulianDay();
        $deathJd = $individual->getDeathDate()->maximumJulianDay();

        if ($birthJd <= 0) {
            return null;
        }

        if ($deathJd <= $birthJd) {
            return null;
        }

        return ['individual' => $individual, 'birthJd' => $birthJd, 'deathJd' => $deathJd];
    }

    /**
     * @param iterable<object> $individuals Core query result (rows carrying an `individual`).
     *
     * @return list<RankingEntry>
     */
    private function shapeOldest(iterable $individuals): array
    {
        $ranked = [];

        foreach ($individuals as $entry) {
            $span = $this->resolveDeceasedSpan($entry);

            if ($span === null) {
                continue;
            }

            $ranked[] = [
                'entry' => new RankingEntry(
                    $span['individual']->xref(),
                    $this->plainName($span['individual']),
                    CalendarSpan::wholeYears($span['birthJd'], $span['deathJd']),
                ),
                'span' => $span['deathJd'] - $span['birthJd'],
            ];
        }

        // The core query ranks by raw day span, but the displayed age is a
        // calendar-aware whole-year count which is not monotonic in that span
        // (two spans a few days apart can floor to different years). Re-rank by
        // the shown age, then the exact span, then XREF, so the ranking reads
        // monotonically and stays deterministic on ties.
        usort(
            $ranked,
            static fn (array $a, array $b): int => [$b['entry']->value, $b['span'], $a['entry']->xref]
                <=> [$a['entry']->value, $a['span'], $b['entry']->xref],
        );

        return array_map(static fn (array $row): RankingEntry => $row['entry'], $ranked);
    }

    /**
     * Plain-text full name suitable for dropping into a progress-bar
     * aria-label. Delegates to module-base's {@see
     * NameProcessor::getFullName()}, which strips the HTML `<span
     * class="NAME">…</span>` wrappers that webtrees' `Individual::fullName()`
     * emits and would otherwise tear apart a double-quoted attribute value.
     */
    private function plainName(Individual $individual): string
    {
        return (new NameProcessor($individual))->getFullName();
    }

    /**
     * Map a 0-indexed age value to the life-stage label whose `max` is the
     * smallest cap that still contains it.
     */
    private function bandLabel(int $age): string
    {
        foreach (self::LIVING_AGE_BANDS as $band) {
            if (($band['max'] === null) || ($age <= $band['max'])) {
                return $band['label'];
            }
        }

        return self::LIVING_AGE_BANDS[array_key_last(self::LIVING_AGE_BANDS)]['label'];
    }

    /**
     * The full age-at-death band axis in oldest-first order — "100+", "90–99",
     * …, "0–9" — so the population pyramid stacks the oldest cohort at the top
     * and the youngest at the base. Mirrors the bucketing of {@see
     * ageAtDeathDistribution()} so the two LifeSpan widgets bin identically.
     *
     * @return list<string>
     */
    private function ageBandLabels(): array
    {
        return array_reverse(
            array_keys(
                AgeBuckets::init(0, self::MAX_BUCKET, self::BUCKET_WIDTH)
            )
        );
    }

    /**
     * Map a whole-year age at death onto its {@see ageBandLabels()} band,
     * collapsing everything at or beyond {@see MAX_BUCKET} onto the "100+"
     * overflow band.
     */
    private function ageBandLabel(int $years): string
    {
        return AgeBuckets::label($years, self::MAX_BUCKET, self::BUCKET_WIDTH);
    }
}
