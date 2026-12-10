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
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use MagicSunday\Webtrees\Statistic\Model\Metric\RateCount;
use MagicSunday\Webtrees\Statistic\Support\Calc\GregorianDate;
use MagicSunday\Webtrees\Statistic\Support\Database\DatedEvents;
use MagicSunday\Webtrees\Statistic\Support\Database\DedupedEventDates;
use MagicSunday\Webtrees\Statistic\Support\Database\LivingIndividuals;
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\GedcomScanner;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;
use MagicSunday\Webtrees\Statistic\Support\Locale\CenturyName;

use function array_keys;
use function array_sum;
use function count;
use function ksort;

/**
 * Tree-wide data-quality metrics: source-citation coverage, missing-event gap
 * rates, and the average parent-to-child birth-year delta. Counters lean on the
 * shared {@see GedcomScanner} so PHP-side scans and SQL-side NOT LIKE filters
 * stay in lockstep with the same anchoring rules.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class TreeHealthRepository
{
    /**
     * Minimum per-century sample below which the sourced percentage is dropped
     * from the breakdown. Five recorded births is the smallest cohort at which
     * a single sourced ancestor doesn't skew the bar by ≥ 20 percentage points.
     */
    private const int MIN_CENTURY_SAMPLE = 5;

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
     * Fraction of individuals with at least one SOUR citation, expressed as
     * `{value, total}` so consumers can derive both the percentage and the
     * absolute counts from the same DTO.
     */
    public function sourceCitationCoverage(): RateCount
    {
        $total = $this->countIndividuals();

        if ($total === 0) {
            return new RateCount(value: 0, total: 0);
        }

        $withSources = TreeScope::table($this->tree, 'individuals')
            ->whereExists(static function (Builder $query): void {
                $query
                    ->select(new Expression('1'))
                    ->from('link')
                    ->whereColumn('link.l_file', 'individuals.i_file')
                    ->whereColumn('link.l_from', 'individuals.i_id')
                    ->where('link.l_type', '=', 'SOUR');
            })
            ->count('i_id');

        return new RateCount(value: $withSources, total: $total);
    }

    /**
     * Source-citation coverage broken down by birth century. Surfaces which
     * historical eras carry their share of source-backed documentation and
     * which rely on family lore. Per-century companion to {@see
     * sourceCitationCoverage()}.
     *
     * The birth dates come from the request-scoped {@see DatedEvents} set, which
     * is built on {@see DedupedEventDates} and collapses the multi-row pairs
     * persisted by webtrees' minimum/maximum date storage to a single row so no
     * individual is counted twice. A query of its own collects the set of
     * individual ids that have at least one SOUR citation. The view-side
     * intersection happens in PHP
     * rather than as an EXISTS subquery so the planner can hit each table's
     * indices independently. The SOUR-link query joins to `individuals` so
     * polymorphic `l_from` values pointing at families / media / notes are
     * filtered out — the breakdown is about individuals, not
     * records-with-citations.
     *
     * BCE births bucket alongside CE ones: {@see CenturyName::fromYear()} folds
     * negative years toward negative infinity, so an ancient cohort lands in a
     * negative century the view layer labels as "%s BCE" rather than merging
     * into the 1st-century-CE bar. Only the degenerate `d_year = 0` (an
     * unparseable year) is excluded.
     *
     * Centuries with fewer than {@see self::MIN_CENTURY_SAMPLE} dated births
     * are dropped: a single sourced ancestor would otherwise pin the bar to 0 %
     * or 100 % on a cohort too small to read as data quality.
     *
     * @return list<array{century: int, total: int, sourced: int, percentage: float}>
     */
    public function sourceCitationCoverageByCentury(): array
    {
        // The shared set holds each individual's birth as its single lower-bound
        // representative row, so the d_type, d_year and d_julianday1 are coherent
        // (taken from one row), which independent `MIN()`s over a multi-calendar
        // individual would not guarantee.
        $births = $this->datedEvents->forFact('BIRT');

        // SOUR links anchored at individuals only — join filters out
        // l_from values that reference families, media, notes, or
        // repositories so the breakdown stays in lockstep with
        // sourceCitationCoverage()'s individuals-only definition.
        $sourceLinks = TreeScope::table($this->tree, 'individuals')
            ->join('link', static function (JoinClause $join): void {
                $join
                    ->on('link.l_file', '=', 'individuals.i_file')
                    ->on('link.l_from', '=', 'individuals.i_id')
                    ->where('link.l_type', '=', 'SOUR');
            })
            ->select(['individuals.i_id AS individual'])
            ->distinct()
            ->get();

        $sourcedIndividualSet = [];

        foreach ($sourceLinks as $linkRow) {
            $individualId                        = RowCast::string($linkRow, 'individual');
            $sourcedIndividualSet[$individualId] = true;
        }

        $perCentury = [];

        foreach ($births->dates() as $birth) {
            $individualId = $birth->id;

            // The century key is the GREGORIAN birth year: native d_year for
            // Gregorian/Julian, the lower-bound julian day converted otherwise.
            $birthYear = GregorianDate::year($birth->type, $birth->year, $birth->julianDay);

            $century = CenturyName::fromYear($birthYear);

            $perCentury[$century] ??= ['total' => 0, 'sourced' => 0];

            ++$perCentury[$century]['total'];

            if (isset($sourcedIndividualSet[$individualId])) {
                ++$perCentury[$century]['sourced'];
            }
        }

        ksort($perCentury);
        $out = [];

        foreach ($perCentury as $century => $counts) {
            if ($counts['total'] < self::MIN_CENTURY_SAMPLE) {
                continue;
            }

            $out[] = [
                'century'    => $century,
                'total'      => $counts['total'],
                'sourced'    => $counts['sourced'],
                'percentage' => ($counts['sourced'] / $counts['total']) * 100,
            ];
        }

        return $out;
    }

    /**
     * Per-event missing-data rates for BIRT, DEAT, and MARR. Each event yields
     * two ProgressList rows, one for its date and one for its `2 PLAC`
     * sub-line. The place of an event is read from the GEDCOM blob in PHP, so
     * the place check is scoped to the right event block. A date counts as
     * present when the `dates` table holds a row of the fact with a Julian day
     * above zero, and the living individuals come from SQL.
     *
     * Every date row counts the individuals whose event is missing or has no
     * usable date. Every place row counts the individuals whose event is
     * missing or has no place. The death rows take the deceased
     * individuals of {@see LivingIndividuals} as their base, because a living
     * person has no death to record. Marriage gaps use the individuals who are
     * spouses in at least one family as their base, since counting every minor
     * and never-married person as "missing MARR" would dilute the data-quality
     * signal we care about.
     *
     * @return array<string, array{event: string, kind: string, value: int, total: int}>
     */
    public function missingEventGaps(): array
    {
        // Read every i_gedcom blob once and aggregate the BIRT and DEAT
        // counts in PHP, then do the same for MARR through the family records
        // and the spouse links.
        //
        // Aggregated counts on the individual side:
        //   birthMissing   : no `\n1 BIRT`
        //   birthNoPlace   : BIRT present but no `\n2 PLAC` under it
        //   birthNoDate    : no BIRT with a usable date
        //   deceasedTotal  : individuals that are not living by the shared definition
        //   deathMissing   : deceased without `\n1 DEAT`
        //   deathNoPlace   : deceased with DEAT but no `\n2 PLAC` under it
        //   deathNoDate    : deceased without a DEAT with a usable date
        // Aggregated counts on the spouse side (per individual):
        //   spouseTotal              : has at least one FAMS link
        //   spousesMissingMarrEvent  : every FAMS family lacks MARR
        //   spousesMissingMarrPlace  : every MARR-bearing family lacks `\n2 PLAC`
        //   spousesMissingMarrDate   : no FAMS family has a MARR with a usable date
        $birthMissing  = 0;
        $birthNoPlace  = 0;
        $birthNoDate   = 0;
        $deathMissing  = 0;
        $deathNoPlace  = 0;
        $deathNoDate   = 0;
        $deceasedTotal = 0;
        $total         = 0;

        $living = [];

        $livingRows = LivingIndividuals::restrict(TreeScope::table($this->tree, 'individuals'), $this->tree)
            ->select(['i_id'])
            ->cursor();

        foreach ($livingRows as $livingRow) {
            $living[RowCast::string($livingRow, 'i_id')] = true;
        }

        // Facts that carry a usable date, as `fact => [id => true]`. A ranged date
        // writes two rows, so the pairs are collapsed to one.
        $dated = ['BIRT' => [], 'DEAT' => [], 'MARR' => []];

        $dateRows = DB::table('dates')
            ->where('d_file', '=', $this->tree->id())
            ->whereIn('d_fact', array_keys($dated))
            ->where('d_julianday1', '>', 0)
            ->select(['d_gid', 'd_fact'])
            ->distinct()
            ->cursor();

        foreach ($dateRows as $dateRow) {
            $dated[RowCast::string($dateRow, 'd_fact')][RowCast::string($dateRow, 'd_gid')] = true;
        }

        $individualBlobs = TreeScope::table($this->tree, 'individuals')
            ->select(['i_id', 'i_gedcom'])
            ->cursor();

        foreach ($individualBlobs as $row) {
            ++$total;
            $blob = RowCast::string($row, 'i_gedcom');

            $individualId = RowCast::string($row, 'i_id');

            if (!isset($dated['BIRT'][$individualId])) {
                ++$birthNoDate;
            }

            $hasBirth = GedcomScanner::hasTagAnchored($blob, 'BIRT');

            if (!$hasBirth) {
                ++$birthMissing;
            } elseif (!GedcomScanner::hasEventPlace($blob, 'BIRT')) {
                ++$birthNoPlace;
            }

            if (isset($living[$individualId])) {
                continue;
            }

            ++$deceasedTotal;

            if (!isset($dated['DEAT'][$individualId])) {
                ++$deathNoDate;
            }

            if (!GedcomScanner::hasTagAnchored($blob, 'DEAT')) {
                ++$deathMissing;
            } elseif (!GedcomScanner::hasEventPlace($blob, 'DEAT')) {
                ++$deathNoPlace;
            }
        }

        // Family side: stream the spouse links and the family records once and
        // keep only two flags per family, so no family row object stays,
        // then walk the FAMS chain per individual in PHP.
        $famsLinks = DB::table('link')
            ->where('l_file', '=', $this->tree->id())
            ->where('l_type', '=', 'FAMS')
            ->select(['l_from AS individual', 'l_to AS family'])
            ->cursor();

        /** @var array<string, true> $familyHasMarr Families whose record carries a MARR fact */
        $familyHasMarr = [];

        /** @var array<string, true> $familyMarrHasPlace Families whose MARR fact carries a place */
        $familyMarrHasPlace = [];

        $familyRows = TreeScope::table($this->tree, 'families')
            ->select(['f_id', 'f_gedcom'])
            ->cursor();

        foreach ($familyRows as $familyRow) {
            $famGedcom = RowCast::string($familyRow, 'f_gedcom');

            if (!GedcomScanner::hasTagAnchored($famGedcom, 'MARR')) {
                continue;
            }

            $familyHasMarr[RowCast::string($familyRow, 'f_id')] = true;

            if (GedcomScanner::hasEventPlace($famGedcom, 'MARR')) {
                $familyMarrHasPlace[RowCast::string($familyRow, 'f_id')] = true;
            }
        }

        // individual → list of family-ids
        $spouseFamilies = [];

        foreach ($famsLinks as $link) {
            $individualId = RowCast::string($link, 'individual');
            $familyId     = RowCast::string($link, 'family');

            if ($individualId === '') {
                continue;
            }

            if ($familyId === '') {
                continue;
            }

            $spouseFamilies[$individualId][] = $familyId;
        }

        $spouseTotal             = count($spouseFamilies);
        $spousesMissingMarrEvent = 0;
        $spousesMissingMarrPlace = 0;
        $spousesMissingMarrDate  = 0;

        foreach ($spouseFamilies as $familyIds) {
            $anyHasMarr      = false;
            $anyMarrHasPlace = false;
            $anyMarrHasDate  = false;

            foreach ($familyIds as $familyId) {
                if (isset($dated['MARR'][$familyId])) {
                    $anyMarrHasDate = true;
                }

                if (isset($familyHasMarr[$familyId])) {
                    $anyHasMarr = true;
                }

                if (isset($familyMarrHasPlace[$familyId])) {
                    $anyMarrHasPlace = true;
                }
            }

            if (!$anyMarrHasDate) {
                ++$spousesMissingMarrDate;
            }

            if (!$anyHasMarr) {
                ++$spousesMissingMarrEvent;

                // A spouse without any MARR also lacks the place, so
                // the place row adds this count to the spouses whose
                // MARR has no place.
                continue;
            }

            if (!$anyMarrHasPlace) {
                ++$spousesMissingMarrPlace;
            }
        }

        return [
            'BIRT_date'  => ['event' => 'BIRT', 'kind' => 'date', 'value' => $birthNoDate, 'total' => $total],
            'BIRT_place' => ['event' => 'BIRT', 'kind' => 'place', 'value' => $birthMissing + $birthNoPlace, 'total' => $total],
            'MARR_date'  => ['event' => 'MARR', 'kind' => 'date', 'value' => $spousesMissingMarrDate, 'total' => $spouseTotal],
            'MARR_place' => ['event' => 'MARR', 'kind' => 'place', 'value' => $spousesMissingMarrEvent + $spousesMissingMarrPlace, 'total' => $spouseTotal],
            'DEAT_date'  => ['event' => 'DEAT', 'kind' => 'date', 'value' => $deathNoDate, 'total' => $deceasedTotal],
            'DEAT_place' => ['event' => 'DEAT', 'kind' => 'place', 'value' => $deathMissing + $deathNoPlace, 'total' => $deceasedTotal],
        ];
    }

    /**
     * Mean parent-to-child birth-year delta across every parent-child pair
     * where both ends carry a parseable `1 BIRT / 2 DATE` line. Returns null
     * when the tree has fewer than one usable pair.
     *
     * The birth year per individual is extracted ONCE into an xref → year map
     * (same {@see GedcomScanner::extractEventYear()} semantics as before), then
     * the parent-child edges are pulled through a thin xref-only join. The
     * previous form selected BOTH `parent.i_gedcom` and `child.i_gedcom` on every
     * edge, so a parent of k children had their birth-record blob transferred and
     * regex-parsed k times — quadratic-ish blob traffic on a large tree. Parsing
     * each individual's blob once and joining on xref alone keeps the result
     * identical (a dangling link xref is simply absent from the map, exactly as
     * the old inner join on `individuals` excluded it) while collapsing the cost
     * to O(individuals) parses + O(edges) integer lookups.
     */
    public function averageGenerationLength(): ?float
    {
        $birthYearByXref = [];
        $birthPatterns   = GedcomScanner::anchoredLikePatterns('BIRT');

        // Anchor-LIKE the BIRT-bearers (an individual without a `1 BIRT` line
        // yields no year and is dropped at the `!== null` guard anyway) and
        // stream with a cursor: only the extracted year (an int) is retained
        // per individual, so no collection of row objects is built. The driver
        // may still buffer the raw result set.
        foreach (
            TreeScope::table($this->tree, 'individuals')
                ->where(static function (Builder $query) use ($birthPatterns): void {
                    foreach ($birthPatterns as $pattern) {
                        $query->orWhere('i_gedcom', 'like', $pattern);
                    }
                })
                ->select(['i_id', 'i_gedcom'])
                ->cursor() as $individual
        ) {
            $year = GedcomScanner::extractEventYear(RowCast::string($individual, 'i_gedcom'), 'BIRT');

            if ($year !== null) {
                $birthYearByXref[RowCast::string($individual, 'i_id')] = $year;
            }
        }

        if ($birthYearByXref === []) {
            return null;
        }

        $edges = DB::table('link AS parent_link')
            ->select(
                'parent_link.l_to AS parent_xref',
                'child_link.l_to AS child_xref',
            )
            ->join('families', static function (JoinClause $join): void {
                $join
                    ->on('families.f_id', '=', 'parent_link.l_from')
                    ->on('families.f_file', '=', 'parent_link.l_file');
            })
            ->join('link AS child_link', static function (JoinClause $join): void {
                $join
                    ->on('child_link.l_from', '=', 'families.f_id')
                    ->on('child_link.l_file', '=', 'families.f_file')
                    ->where('child_link.l_type', '=', 'CHIL');
            })
            ->where('parent_link.l_file', '=', $this->tree->id())
            ->whereIn('parent_link.l_type', ['HUSB', 'WIFE'])
            ->get();

        $deltas = [];

        foreach ($edges as $edge) {
            $parentYear = $birthYearByXref[RowCast::string($edge, 'parent_xref')] ?? null;
            $childYear  = $birthYearByXref[RowCast::string($edge, 'child_xref')] ?? null;

            if (($parentYear !== null) && ($childYear !== null) && ($childYear > $parentYear)) {
                $deltas[] = $childYear - $parentYear;
            }
        }

        if ($deltas === []) {
            return null;
        }

        return array_sum($deltas) / count($deltas);
    }

    /**
     * Total individual count for the tree, scoped to the same connection the
     * other repository methods use so the percentages always reconcile.
     */
    private function countIndividuals(): int
    {
        return TreeScope::table($this->tree, 'individuals')
            ->count('i_id');
    }
}
