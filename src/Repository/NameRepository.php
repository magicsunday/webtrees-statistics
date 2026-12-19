<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Repository;

use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Tree;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use MagicSunday\Webtrees\Statistic\Aggregator\TopNAggregator;
use MagicSunday\Webtrees\Statistic\Enum\Sex;
use MagicSunday\Webtrees\Statistic\Model\LineChart\LineChartSeries;
use MagicSunday\Webtrees\Statistic\Payload\LineChartPayload;
use MagicSunday\Webtrees\Statistic\Support\Calc\CenturySpan;
use MagicSunday\Webtrees\Statistic\Support\Database\ChildLinkJoin;
use MagicSunday\Webtrees\Statistic\Support\Database\DatedEvents;
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\GivenNameKeys;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\GivenNameNormalizer;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\SurnameSpellings;
use MagicSunday\Webtrees\Statistic\Support\Locale\CenturyName;

use function array_column;
use function array_filter;
use function array_intersect;
use function array_keys;
use function count;
use function round;
use function usort;

/**
 * Top-N lists and total counts for surnames and given names. Both the lists
 * and the headline counts are computed from a single source of truth in this
 * repository so they stay in lockstep.
 *
 * The aggregation deliberately diverges from webtrees core's
 * `StatisticsData::commonGivenNames()` / `commonSurnames()` in one respect: it
 * restricts the indexed `name` rows to the primary and standardised
 * transliteration name forms in {@see NAME_TYPE_WHITELIST} (an allow-list)
 * instead of merely excluding `_MARNM` (core's deny-list). Core's deny-list
 * lets every arbitrary custom name sub-tag through, so a record like
 * `1 NAME /Ditchi/` / `2 _LAST 05 May 2001` is indexed as a separate `name`
 * row whose `n_givn` is the literal date string and tokenises into `05` /
 * `May` / `2001` — junk that then surfaces as "common given names". The
 * allow-list keeps only `NAME` plus the romanised / phonetic / Hebrew
 * transliteration variants, which carry the real name in another script. Like
 * core it excludes `_MARNM`; unlike core it also drops the `_AKA` / `_AKAN`
 * aliases, so surnames and given names stay counted by primary (birth) name
 * rather than by married names or nicknames.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class NameRepository
{
    /**
     * Per-century sample floor for {@see sameSexNamePassdownByCentury}.
     * Centuries with fewer same-sex parent-child pairs are suppressed because a
     * single match would swing the rate by more than 10 percentage points and
     * read as noise rather than signal.
     */
    private const int MIN_COHORT_SIZE = 10;

    /**
     * Script and transliteration variants of a person's actual name that count
     * towards the name statistics: the primary name plus the romanised,
     * phonetic and Hebrew writings of the *same* name. Excluded are the
     * alternate-name forms (`_MARNM` married name, `_AKA` / `_AKAN` aliases) —
     * so surnames are counted by primary (birth) name exactly as webtrees core
     * does — and every arbitrary custom `_…` tag (e.g. a misused
     * `_LAST 05 May 2001`) whose free-text value would otherwise leak into the
     * aggregation.
     *
     * @var list<string>
     */
    private const array NAME_TYPE_WHITELIST = ['NAME', 'ROMN', 'FONE', '_HEB'];

    /**
     * Sentinel sex selector for the given-name aggregations meaning "every
     * sex": skip the `individuals` join and count names regardless of the
     * recorded sex. The binary {@see Sex} enum only models the M / F spouse
     * selector, so the all-sexes case needs its own named token rather than a
     * raw `'ALL'` literal at every call site.
     */
    public const string SEX_ALL = 'ALL';

    /**
     * Per-sex memo of the tokenised given-name fold — the expensive `name`-table
     * scan plus per-token tokenise that both the distinct-count card and the
     * Top-N card consume. Keyed by the sex selector; the threshold and limit are
     * applied on top of a shared fold, so a tab that renders the count and the
     * Top-N for the same sex scans the rows once, not once per card (GH-154).
     *
     * @var array<string, array{counts: array<string, int>, rawByFold: array<string, array<string, int>>}>
     */
    private array $givenNameFoldCache = [];

    /**
     * The tokens and fold keys of every given-name value this repository has
     * seen, so each distinct value is split and folded once however many rows,
     * sexes and cards read it.
     */
    private readonly GivenNameKeys $givenNameKeys;

    /**
     * Unique bearer totals by representative surname, read once per request.
     *
     * @var array<array-key, int>|null
     */
    private ?array $surnameBearerTotals = null;

    /**
     * @param Tree        $tree        The tree whose names to aggregate
     * @param DatedEvents $datedEvents The dated events of the tree, read once per request
     */
    public function __construct(
        private readonly Tree $tree,
        private readonly DatedEvents $datedEvents,
    ) {
        $this->givenNameKeys = new GivenNameKeys();
    }

    /**
     * Top-N surnames as `[{label, value}]`, ready for the chart widget. The
     * spellings that webtrees merges count as one surname and show the most
     * frequent spelling ({@see SurnameSpellings}). The surnames are ranked by
     * descending occurrence, equal counts by the byte order of the shown
     * spelling, and the result is sorted alphabetically for a stable display
     * order.
     *
     * @param int $limit     Maximum number of surnames to return
     * @param int $threshold Lower bound on the occurrences a surname must reach
     *
     * @return list<array{label: string, value: int}>
     */
    public function topSurnames(int $limit, int $threshold = 1): array
    {
        if ($limit === 0) {
            return [];
        }

        $totals  = $this->surnameTotals($threshold);
        $entries = [];

        foreach (TopNAggregator::rankKeys($totals, $limit) as $surname) {
            $entries[] = ['label' => $surname, 'value' => $totals[$surname] ?? 0];
        }

        return $this->sortEntriesByLabel($entries);
    }

    /**
     * Number of distinct surnames in the tree whose occurrence reaches
     * `$threshold`, counted like {@see topSurnames()}.
     *
     * @param int $threshold Lower bound on the occurrences a surname must have
     */
    public function countDistinctSurnames(int $threshold = 1): int
    {
        return count($this->surnameTotals($threshold));
    }

    /**
     * Number of different individuals with each surname that reaches the threshold.
     *
     * @param int $threshold Lower bound on the number of people with the surname
     *
     * @return array<array-key, int>
     */
    private function surnameTotals(int $threshold): array
    {
        $totals = $this->surnameBearerTotals ??= $this->countSurnameBearers();

        return array_filter($totals, static fn (int $total): bool => $total >= $threshold);
    }

    /**
     * Count each spelling once per individual for the display label, and count
     * each normalised surname only once per individual for the displayed total.
     *
     * @return array<array-key, int>
     */
    private function countSurnameBearers(): array
    {
        $rows = $this->baseSurnameQuery()
            ->select(['n_id', DB::binaryColumn('n_surn', 'surname')])
            ->orderBy(DB::binaryColumn('n_id'))
            ->cursor();

        $lastId        = null;
        $seenSpellings = [];
        $seenKeys      = [];
        $keys          = [];
        $spellingCount = [];
        $bearerCount   = [];

        foreach ($rows as $row) {
            $id = RowCast::string($row, 'n_id');

            if ($id !== $lastId) {
                $lastId        = $id;
                $seenSpellings = [];
                $seenKeys      = [];
            }

            $spelling = RowCast::string($row, 'surname');

            if (isset($seenSpellings[$spelling])) {
                continue;
            }

            $seenSpellings[$spelling] = true;
            $spellingCount[$spelling] = ($spellingCount[$spelling] ?? 0) + 1;
            $key                      = $keys[$spelling] ??= SurnameSpellings::key($spelling);

            if (!isset($seenKeys[$key])) {
                $seenKeys[$key]    = true;
                $bearerCount[$key] = ($bearerCount[$key] ?? 0) + 1;
            }
        }

        $totals = [];

        foreach (SurnameSpellings::representatives($spellingCount) as $spelling => $representative) {
            $totals[$representative] = $bearerCount[$keys[$spelling]];
        }

        return $totals;
    }

    /**
     * Top-N given names for a sex as `[{label, value}]`, ready for the chart
     * widget. Selection is by descending occurrence (so the most common names
     * win the limited slots), with equal-count ties at the boundary broken by
     * the shared {@see TopNAggregator::rankKeys()} on the fold key in PHP byte
     * order (engine-independent, unlike a SQL collation tie-break); the returned
     * list is then sorted alphabetically for a stable display order.
     *
     * @param string $sex       GEDCOM sex token — a {@see Sex} case value or {@see SEX_ALL} for every sex
     * @param int    $threshold Lower bound on the occurrences a name must reach
     * @param int    $limit     Maximum number of names to return
     *
     * @return list<array{label: string, value: int}>
     */
    public function topGivenNames(string $sex, int $threshold, int $limit): array
    {
        $entries = [];

        foreach ($this->aggregateGivenNames($sex, $threshold, $limit) as $name => $count) {
            $entries[] = ['label' => $name, 'value' => $count];
        }

        return $this->sortEntriesByLabel($entries);
    }

    /**
     * Number of distinct given names for a sex, computed from the same
     * aggregation that feeds the Top-N given-name list.
     *
     * @param string $sex       GEDCOM sex token — a {@see Sex} case value or {@see SEX_ALL} for every sex
     * @param int    $threshold Lower bound on the occurrences a given name must have
     */
    public function countDistinctGivenNames(string $sex, int $threshold = 1): int
    {
        // Count the folded keys that clear the threshold directly off the shared
        // fold — no Top-N rank/sort is needed for a cardinality, and the fold is
        // reused by the Top-N card for the same sex (GH-154).
        $counts = $this->foldGivenNames($sex)['counts'];

        // Every fold key has at least one bearer, so the default threshold of 1
        // admits all of them — skip the filter scan and closure-per-name on the
        // hot path (the dashboard always queries with threshold 1).
        if ($threshold <= 1) {
            return count($counts);
        }

        return count(
            array_filter($counts, static fn (int $count): bool => $count >= $threshold),
        );
    }

    /**
     * Sort a Top-N `[{label, value}]` list alphabetically by label for a stable
     * display order. Selection by occurrence already happened upstream; this is
     * the shared display sort for both the surname and given-name lists.
     *
     * @param array<int, array{label: string, value: int}> $entries
     *
     * @return list<array{label: string, value: int}>
     */
    private function sortEntriesByLabel(array $entries): array
    {
        usort(
            $entries,
            static fn (array $x, array $y): int => $x['label'] <=> $y['label'],
        );

        return $entries;
    }

    /**
     * Shared filter stack for the surname aggregations: scope to the tree,
     * restrict to the whitelisted name forms, and drop empty / `NOMEN_NESCIO`
     * surnames.
     */
    private function baseSurnameQuery(): Builder
    {
        return DB::table('name')
            ->where('n_file', '=', $this->tree->id())
            ->whereIn('n_type', self::NAME_TYPE_WHITELIST)
            ->whereNotIn('n_surn', ['', Individual::NOMEN_NESCIO]);
    }

    /**
     * Tokenised given-name frequency map, restricted to the whitelisted name
     * forms. Each name is split into tokens and folded to a grouping key by
     * {@see GivenNameNormalizer} (mirroring webtrees core's particle/initial
     * filter, plus case + diacritics folding), and every individual is counted
     * once per fold key — so a person carrying the same name in several forms
     * (a primary NAME plus a ROMN/FONE transliteration that folds onto it) is
     * not double-counted. Core's `n_type <> '_MARNM'` blacklist is swapped for
     * the whitelist so arbitrary custom sub-tags never reach the tokeniser.
     *
     * Reads the shared per-sex fold ({@see foldGivenNames}) and applies only the
     * Top-N rank + threshold filter on top, so the count card and the Top-N card
     * for the same sex re-use a single `name`-table scan (GH-154).
     *
     * @param string $sex       GEDCOM sex token — a {@see Sex} case value or {@see SEX_ALL} for every sex
     * @param int    $threshold Lower bound on the individuals a folded name must reach
     * @param int    $limit     Maximum number of folded names to keep, by descending count
     *
     * @return Collection<string, int>
     */
    private function aggregateGivenNames(string $sex, int $threshold, int $limit): Collection
    {
        $fold = $this->foldGivenNames($sex);

        // Order by count descending, then by fold key ascending, before the
        // limit slice — the shared {@see TopNAggregator::rankKeys()} tie-break
        // (PHP byte order, independent of the database collation), so the
        // surviving Top-N is identical across database engines. The dominant raw
        // spelling of each surviving fold key becomes its display label. The
        // threshold filter runs after the slice, matching the prior order.
        $givenNames = TopNAggregator::rank(
            $fold['counts'],
            static fn (int|string $key): string => GivenNameNormalizer::dominantForm($fold['rawByFold'][$key] ?? []),
            $limit,
        );

        return (new Collection($givenNames))
            ->filter(static fn (int $count): bool => $count >= $threshold);
    }

    /**
     * The expensive half of the given-name aggregation: scan the whitelisted
     * `name` rows for one sex and fold each individual's tokens into a
     * `[foldKey => individual count]` map plus a `[foldKey => raw spelling
     * frequencies]` map for the display label. Memoised per sex selector so the
     * distinct-count card and the Top-N card for the same sex share one scan
     * instead of repeating it — the threshold and limit only shape the result
     * downstream, never the scan (GH-154).
     *
     * @param string $sex GEDCOM sex token — a {@see Sex} case value or {@see SEX_ALL} for every sex
     *
     * @return array{counts: array<string, int>, rawByFold: array<string, array<string, int>>}
     */
    private function foldGivenNames(string $sex): array
    {
        if (isset($this->givenNameFoldCache[$sex])) {
            return $this->givenNameFoldCache[$sex];
        }

        $query = DB::table('name')
            ->where('n_file', '=', $this->tree->id())
            ->whereIn('n_type', self::NAME_TYPE_WHITELIST)
            ->where('n_givn', '<>', Individual::PRAENOMEN_NESCIO)
            ->where(new Expression('LENGTH(n_givn)'), '>', 1);

        if ($sex !== self::SEX_ALL) {
            $query
                ->join('individuals', static function (JoinClause $join): void {
                    $join
                        ->on('i_file', '=', 'n_file')
                        ->on('i_id', '=', 'n_id');
                })
                ->where('i_sex', '=', $sex);
        }

        // Select the distinct (individual, name) pairs rather than a
        // GROUP BY n_givn + COUNT(DISTINCT n_id): folding happens per token in
        // PHP, and a person carrying the same name in several forms (a primary
        // NAME plus a ROMN/FONE transliteration that Latin-folds onto it) must
        // be counted ONCE per fold key, not once per name form. Ordering by
        // n_id groups an individual's rows adjacently, so the fold keys can be
        // de-duplicated per individual in a single pass — no O(individuals)
        // membership map (only the n_id ORDER is used; the limit-slice
        // tie-break is made engine-independent in PHP below).
        // cursor() streams a SINGLE query via a database cursor: one row is
        // hydrated in PHP at a time, so the PHP-object memory stays constant
        // (the driver may still buffer the raw rows client-side). The real win
        // is avoiding lazy()'s LIMIT/OFFSET pagination, which re-runs the query
        // per chunk and re-sorts the whole DISTINCT set on each deep offset
        // (O(N²) on a large tree). A single ordered query also makes adjacency
        // trivial — ORDER BY n_id groups each individual's rows contiguously for
        // the single-pass dedup below, with no chunk seam to split them. The
        // loop issues no further DB queries, so holding the cursor open is safe.
        $rows = $query
            ->select(['n_id', 'n_givn'])
            ->distinct()
            ->orderBy('n_id')
            ->cursor();

        /** @var array<string, int> $countsByKey */
        $countsByKey = [];

        /** @var array<string, array<string, int>> $rawByFold */
        $rawByFold = [];

        $currentXref = null;

        /** @var array<string, true> $currentKeys */
        $currentKeys = [];

        foreach ($rows as $row) {
            $xref = RowCast::string($row, 'n_id');

            // Adjacent rows belong to the same individual; on the boundary,
            // flush the previous individual's distinct fold keys (one count
            // each) and reset.
            if ($xref !== $currentXref) {
                foreach (array_keys($currentKeys) as $key) {
                    $countsByKey[$key] = ($countsByKey[$key] ?? 0) + 1;
                }

                $currentXref = $xref;
                $currentKeys = [];
            }

            // Split "John Thomas" into "John" / "Thomas" and fold each token's
            // spelling variants (diacritics / case) into one group, so
            // "José"/"Jose" count once. The dominant raw spelling becomes the
            // display label.
            foreach ($this->givenNameKeys->keyed(RowCast::string($row, 'n_givn')) as ['token' => $token, 'key' => $key]) {
                $currentKeys[$key]       = true;
                $rawByFold[$key][$token] = ($rawByFold[$key][$token] ?? 0) + 1;
            }
        }

        // Flush the final individual.
        foreach (array_keys($currentKeys) as $key) {
            $countsByKey[$key] = ($countsByKey[$key] ?? 0) + 1;
        }

        return $this->givenNameFoldCache[$sex] = [
            'counts'    => $countsByKey,
            'rawByFold' => $rawByFold,
        ];
    }

    /**
     * Same-sex given-name passdown rate per child's birth century. Builds two
     * series on the same X axis: father → son and mother → daughter. For every
     * same-sex parent-child pair where both individuals carry an indexed
     * primary NAME record and the child carries a dated BIRT, the widget
     * collects every given-name token from each `n_givn` column (folded on case
     * and diacritics via {@see GivenNameNormalizer}, so a father "José" matches a
     * son "Jose") and counts the pair as a match when at least one token appears
     * on both sides. Order and position do not matter — a father named "Johann
     * Friedrich" matches a son named "Wilhelm Friedrich" because "Friedrich"
     * appears in both names. That mirrors the historical naming-tradition
     * pattern in German-speaking regions, where the leading token was often a
     * fixed baptismal name ("Johann", "Maria") while the actual everyday name
     * lived in a later token; a strict first-token comparison would
     * systematically miss the passdown signal it tries to measure.
     *
     * Per-century cohorts with fewer than {@see MIN_COHORT_SIZE} parent-child
     * pairs are suppressed independently per series (no value + "no data"
     * tooltip). The X axis runs from the first to the last century in which at
     * least one of the two series passes the floor, so one sparse series cannot
     * hide the other.
     *
     * Two SQL passes (one per parent / child sex pair). The walk is symmetric
     * between the two: father / son uses HUSB + SEX=M, mother / daughter uses
     * WIFE + SEX=F. All token work runs in PHP so collation quirks in the
     * different storage engines do not skew the result.
     */
    public function sameSexNamePassdownByCentury(): LineChartPayload
    {
        // Resolve every child's lower-bound birth year once, keyed by xref, and
        // look the century up in PHP instead of joining the grouped subquery per
        // family row.
        $birthYears = $this->datedEvents->gregorianYears('BIRT');

        $fatherSon      = $this->passdownPairsByCentury(Sex::Male->spouseColumn(), Sex::Male->value, $birthYears);
        $motherDaughter = $this->passdownPairsByCentury(Sex::Female->spouseColumn(), Sex::Female->value, $birthYears);

        $qualifying = [
            ...$this->centuriesReachingPassdownFloor($fatherSon),
            ...$this->centuriesReachingPassdownFloor($motherDaughter),
        ];

        if ($qualifying === []) {
            return new LineChartPayload(categories: [], series: []);
        }

        $categories            = [];
        $sonValues             = [];
        $sonTooltips           = [];
        $sonTooltipLabels      = [];
        $daughterValues        = [];
        $daughterTooltips      = [];
        $daughterTooltipLabels = [];

        foreach (CenturySpan::covering($qualifying) as $century) {
            $longLabel = CenturyName::longLabel($century);

            $categories[] = CenturyName::compactLabel($century);

            [$sonValues[], $sonTooltips[]]           = $this->seriesRow($fatherSon[$century] ?? null, 'son');
            $sonTooltipLabels[]                      = $longLabel;
            [$daughterValues[], $daughterTooltips[]] = $this->seriesRow($motherDaughter[$century] ?? null, 'daughter');
            $daughterTooltipLabels[]                 = $longLabel;
        }

        return new LineChartPayload(
            categories: $categories,
            series: [
                new LineChartSeries(
                    name: I18N::translate('Father → son'),
                    values: $sonValues,
                    tooltips: $sonTooltips,
                    tooltipLabels: $sonTooltipLabels,
                    class: 'male',
                ),
                new LineChartSeries(
                    name: I18N::translate('Mother → daughter'),
                    values: $daughterValues,
                    tooltips: $daughterTooltips,
                    tooltipLabels: $daughterTooltipLabels,
                    class: 'female',
                ),
            ],
        );
    }

    /**
     * The centuries of one sex pairing that hold enough pairs for a rate.
     *
     * @param array<int, array{matches: int, total: int}> $byCentury Pair counts per century
     *
     * @return list<int>
     */
    private function centuriesReachingPassdownFloor(array $byCentury): array
    {
        $centuries = [];

        foreach ($byCentury as $century => $counts) {
            if ($counts['total'] >= self::MIN_COHORT_SIZE) {
                $centuries[] = $century;
            }
        }

        return $centuries;
    }

    /**
     * Run the per-century passdown aggregation for a single parent / child sex
     * pair. `$parentColumn` is the `families` column holding the parent xref
     * (`f_husb` for fathers, `f_wife` for mothers); `$childSex` is the GEDCOM
     * SEX token the CHIL is filtered to (`M` for sons, `F` for daughters).
     *
     * The child's birth century is resolved from `$birthYears` — the
     * deduplicated lower-bound year per individual read by
     * {@see DatedEvents::gregorianYears()} — so an imprecise `BET`/`FROM` birth — two
     * stored rows — places the pair in its lower-bound century once rather than
     * counting it twice and, on a century-straddling range, inventing a phantom
     * second-century slot. A child whose xref is absent from the map has no
     * Gregorian / Julian dated birth and is skipped, mirroring the inner join on
     * the birth subquery this method used to carry.
     *
     * @param string             $parentColumn `families` column holding the parent xref (`f_husb` / `f_wife`)
     * @param string             $childSex     GEDCOM SEX token the child is filtered to (`M` / `F`)
     * @param array<string, int> $birthYears   Child xref → lower-bound birth year (deduped, never 0)
     *
     * @return array<int, array{matches: int, total: int}>
     */
    private function passdownPairsByCentury(string $parentColumn, string $childSex, array $birthYears): array
    {
        $treeId = $this->tree->id();

        $rows = TreeScope::table($this->tree, 'families', 'fam')
            ->join('link AS famc', static function (JoinClause $join): void {
                ChildLinkJoin::famc($join);
            })
            ->join('individuals AS child', static function (JoinClause $join) use ($childSex): void {
                $join
                    ->on('child.i_file', '=', 'famc.l_file')
                    ->on('child.i_id', '=', 'famc.l_from')
                    ->where('child.i_sex', '=', $childSex);
            })
            ->join('name AS parent_name', static function (JoinClause $join) use ($treeId, $parentColumn): void {
                $join
                    ->on('parent_name.n_file', '=', 'fam.f_file')
                    ->on('parent_name.n_id', '=', 'fam.' . $parentColumn)
                    ->where('parent_name.n_num', '=', 0)
                    ->where('parent_name.n_file', '=', $treeId);
            })
            ->join('name AS child_name', static function (JoinClause $join) use ($treeId): void {
                $join
                    ->on('child_name.n_file', '=', 'famc.l_file')
                    ->on('child_name.n_id', '=', 'famc.l_from')
                    ->where('child_name.n_num', '=', 0)
                    ->where('child_name.n_file', '=', $treeId);
            })
            ->whereNotNull('fam.' . $parentColumn)
            ->where('fam.' . $parentColumn, '<>', '')
            ->select([
                'famc.l_from AS child_xref',
                'parent_name.n_givn AS parent_givn',
                'child_name.n_givn AS child_givn',
            ])
            ->get();

        /** @var array<int, array{matches: int, total: int}> $byCentury */
        $byCentury = [];

        foreach ($rows as $row) {
            $childXref = RowCast::string($row, 'child_xref');

            // No deduped, dated birth for this child — drop the pair, exactly as
            // the former inner join on the birth subquery did. The map never
            // carries year 0 (DedupedEventDates filters `d_year <> 0`), and BCE
            // (negative) years fold into negative centuries via
            // CenturyName::fromYear().
            if (!isset($birthYears[$childXref])) {
                continue;
            }

            $year = $birthYears[$childXref];

            $parentTokens = $this->givenNameTokens(RowCast::string($row, 'parent_givn'));
            $childTokens  = $this->givenNameTokens(RowCast::string($row, 'child_givn'));

            if ($parentTokens === []) {
                continue;
            }

            if ($childTokens === []) {
                continue;
            }

            $century = CenturyName::fromYear($year);
            $byCentury[$century] ??= ['matches' => 0, 'total' => 0];
            ++$byCentury[$century]['total'];

            if (array_intersect($parentTokens, $childTokens) !== []) {
                ++$byCentury[$century]['matches'];
            }
        }

        return $byCentury;
    }

    /**
     * Render one century's `{matches, total}` cell into the `(value, tooltip)`
     * pair the LineChart series consumes. A null counts argument means the
     * century did not collect any pair for this sex pairing, and the point
     * then carries no value and the "no data" tooltip.
     *
     * @param array{matches: int, total: int}|null $counts
     * @param string                               $kind   'son' or 'daughter' — picks the tooltip wording
     *
     * @return array{0: float|null, 1: string}
     */
    private function seriesRow(?array $counts, string $kind): array
    {
        if ($counts === null) {
            return [null, I18N::translate('no data (n < %s)', I18N::number(self::MIN_COHORT_SIZE))];
        }

        if ($counts['total'] < self::MIN_COHORT_SIZE) {
            return [null, I18N::translate('no data (n < %s)', I18N::number(self::MIN_COHORT_SIZE))];
        }

        $percentage = round(($counts['matches'] / $counts['total']) * 100, 1);

        $tooltip = ($kind === 'son')
            ? I18N::translate(
                '%1$s%% — %2$s of %3$s sons share at least one given name with the father',
                I18N::number($percentage, 1),
                I18N::number($counts['matches']),
                I18N::number($counts['total']),
            )
            : I18N::translate(
                '%1$s%% — %2$s of %3$s daughters share at least one given name with the mother',
                I18N::number($percentage, 1),
                I18N::number($counts['matches']),
                I18N::number($counts['total']),
            );

        return [$percentage, $tooltip];
    }

    /**
     * Reduce a `n_givn` column to the folded set of given-name keys, so a
     * father and child sharing a name match regardless of spelling drift
     * (diacritics / case): "José" and "Jose" fold to the same key. Built on the
     * shared {@see GivenNameNormalizer}, the keys also drop initials and
     * particles, and the unknown-name placeholder ({@see
     * Individual::PRAENOMEN_NESCIO}) collapses to an empty set — which the
     * passdown guards then drop so it neither dilutes a cohort nor falsely
     * matches another unknown name.
     *
     * @return list<string>
     */
    private function givenNameTokens(string $givn): array
    {
        return array_column($this->givenNameKeys->keyed($givn), 'key');
    }
}
