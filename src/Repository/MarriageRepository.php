<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Repository;

use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use MagicSunday\Webtrees\Statistic\Aggregator\EventCenturyTally;
use MagicSunday\Webtrees\Statistic\Aggregator\EventMonthTally;
use MagicSunday\Webtrees\Statistic\Aggregator\IndividualAgeRecordResolver;
use MagicSunday\Webtrees\Statistic\Enum\AgePairExtremum;
use MagicSunday\Webtrees\Statistic\Enum\MarriageEndReason;
use MagicSunday\Webtrees\Statistic\Enum\Sex;
use MagicSunday\Webtrees\Statistic\Model\Marriage\MarriageDurationExtreme;
use MagicSunday\Webtrees\Statistic\Model\Record\FamilyDurationDaysRecord;
use MagicSunday\Webtrees\Statistic\Model\Record\FamilyDurationYearsRecord;
use MagicSunday\Webtrees\Statistic\Model\Record\IndividualAgeRecord;
use MagicSunday\Webtrees\Statistic\Model\Record\IndividualCountRecord;
use MagicSunday\Webtrees\Statistic\Support\Calc\AgeBuckets;
use MagicSunday\Webtrees\Statistic\Support\Calc\CalendarSpan;
use MagicSunday\Webtrees\Statistic\Support\Database\DateAggregate;
use MagicSunday\Webtrees\Statistic\Support\Database\DatedEvents;
use MagicSunday\Webtrees\Statistic\Support\Database\DateJoin;
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RecordName;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\VisibleFamily;

use function array_chunk;
use function array_column;
use function array_fill_keys;
use function array_reverse;
use function array_slice;
use function array_values;
use function count;
use function in_array;
use function intdiv;
use function is_numeric;
use function min;
use function strcmp;
use function usort;

/**
 * Marriage-related aggregations for the Family tab: age at marriage per sex,
 * duration distribution, couple age-gap distribution, weddings by month and
 * century, and the marriage records.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class MarriageRepository
{
    /**
     * Age-at-marriage histogram uses 5-year bands. Smaller than the lifespan
     * histogram because the relevant span (15–60) is also narrower.
     */
    private const int AGE_AT_MARRIAGE_BUCKET = 5;

    private const int AGE_AT_MARRIAGE_MAX = 60;

    /**
     * Marriage-duration histogram uses 10-year bands up to 60+.
     */
    private const int DURATION_BUCKET = 10;

    private const int DURATION_MAX = 60;

    /**
     * Couple-age-gap histogram bucket width in years. The absolute birth-year
     * gap is binned into the seven shared magnitude bands below, with the side
     * (husband-older / wife-older) decided by the sign of the day difference.
     */
    private const int AGE_GAP_BUCKET = 5;

    /**
     * The seven shared age-gap magnitude bands, both sides read against these.
     *
     * @var list<string>
     */
    private const array AGE_GAP_BANDS = ['0–4', '5–9', '10–14', '15–19', '20–24', '25–29', '30+'];

    /**
     * Widowhood / widower interval histogram is 5-year wide and runs up to a
     * 50+ overflow band. 50 years matches the lifespan ceiling beyond which the
     * survivor's own death is most likely a stale data import rather than a
     * real long widowhood; the overflow band still anchors the long tail.
     */
    private const int WIDOWHOOD_BUCKET = 5;

    private const int WIDOWHOOD_MAX = 50;

    /**
     * Ordered month bands for the remarriage interval after widowhood. The
     * first mourning year is split into two halves (`<6`, `6–11`) — the window
     * where social convention bites hardest — then whole years up to five, with
     * a `60+` long tail. Months, not years, are the meaningful granularity: a
     * remarriage within six months reads very differently from one after the
     * traditional year of mourning.
     */
    private const array REMARRIAGE_INTERVAL_BANDS = ['<6', '6–11', '12–23', '24–35', '36–47', '48–59', '60+'];

    /**
     * Plausibility band for the spouse-at-marriage records. Anything below this
     * minimum is most likely a data-entry error (BIRT and MARR swapped),
     * anything above is either a stepparent relationship or a stale BIRT. The
     * records reject candidates outside the band so neither extreme is captured
     * by a single bad row.
     */
    private const int MIN_PLAUSIBLE_SPOUSE_AGE = 10;

    private const int MAX_PLAUSIBLE_SPOUSE_AGE = 90;

    /**
     * Upper bound for the duration of a marriage in the longest-marriage
     * records. A span beyond it is most likely a stale or wrong end date. It is
     * a statement about a marriage and independent of the spouse age band.
     */
    private const int MAX_PLAUSIBLE_MARRIAGE_DURATION = 90;

    /**
     * Per-instance cache for the marriage-duration row plucks.
     * `longestMarriageRecord` + `shortestMarriageRecord` +
     * `durationDistribution` all walk the same rows; sharing the materialised
     * list collapses three SELECTs into one.
     *
     * @var array<int, array{marrJd: int, endJd: int, xref: string, endReason: MarriageEndReason}>|null
     */
    private ?array $marriageDurationPairsCache = null;

    /**
     * Per-instance cache for `spouseAgeAtMarriage`, keyed by the sex argument.
     * Both the youngest- and oldest-spouse records walk the same rows for a
     * given sex; sharing the materialised list halves the SELECTs the Overview
     * tab triggers.
     *
     * @var array<string, array<int, array{years: int, xref: string}>>
     */
    private array $spouseAgeAtMarriageCache = [];

    /**
     * @param Tree        $tree        The tree the statistics are computed for
     * @param DatedEvents $datedEvents The dated events of the tree, read once per request
     */
    public function __construct(
        private readonly Tree $tree,
        private readonly DatedEvents $datedEvents,
    ) {
    }

    /**
     * Age-at-marriage distribution for one sex, bucketed into 5-year bands plus
     * a 60+ overflow.
     *
     * @param string $sex 'M' for husbands, 'F' for wives
     *
     * @return array<string, int>
     */
    public function ageAtMarriageDistribution(string $sex): array
    {
        $spouseColumn = Sex::from($sex)->spouseColumn();

        // Ranged MARR / spouse BIRT dates produce two `dates` rows per anchor,
        // so a FAM with a ranged MARR or ranged spouse BIRT would surface once
        // per range bound. Grouping by `families.f_id` and collapsing the MARR
        // onto its upper-bound julian day (MAX(d_julianday2), the maximum-
        // possible age idiom core's statsMarrAgeQuery used) and the BIRT onto
        // its lower-bound julian day (MIN(d_julianday1)) yields one age per
        // family.
        $rows = TreeScope::table($this->tree, 'families')
            ->join('dates AS married', static function (JoinClause $join): void {
                DateJoin::on($join, 'married', 'f_file', 'f_id', 'MARR');
            })
            ->join('dates AS birth', static function (JoinClause $join) use ($spouseColumn): void {
                DateJoin::on($join, 'birth', 'f_file', $spouseColumn, 'BIRT', DateJoin::JD_GREATER_THAN_ZERO);
            })
            ->select([
                DateAggregate::max('married', 'd_julianday2', 'marr_jd'),
                DateAggregate::min('birth', 'd_julianday1', 'birth_jd'),
            ])
            ->groupBy('families.f_id')
            ->get();

        $buckets = AgeBuckets::init(0, self::AGE_AT_MARRIAGE_MAX, self::AGE_AT_MARRIAGE_BUCKET);

        foreach ($rows as $row) {
            $marrJd  = RowCast::int($row, 'marr_jd');
            $birthJd = RowCast::int($row, 'birth_jd');

            if ($marrJd <= $birthJd) {
                continue;
            }

            $years = CalendarSpan::wholeYears($birthJd, $marrJd);
            $label = AgeBuckets::label($years, self::AGE_AT_MARRIAGE_MAX, self::AGE_AT_MARRIAGE_BUCKET);

            $buckets[$label] = ($buckets[$label] ?? 0) + 1;
        }

        return $buckets;
    }

    /**
     * Marriage-duration distribution: years between the visible MARR and the
     * first visible DIV or spouse DEAT after it, bucketed by DURATION_BUCKET up to
     * DURATION_MAX. A marriage whose visible divorces carry no usable date is left
     * out.
     *
     * @return array<string, int>
     */
    public function durationDistribution(): array
    {
        $buckets = AgeBuckets::init(0, self::DURATION_MAX, self::DURATION_BUCKET);

        foreach ($this->marriageDurationPairs() as $pair) {
            $years           = CalendarSpan::wholeYears($pair['marrJd'], $pair['endJd']);
            $label           = AgeBuckets::label($years, self::DURATION_MAX, self::DURATION_BUCKET);
            $buckets[$label] = ($buckets[$label] ?? 0) + 1;
        }

        return $buckets;
    }

    /**
     * Single longest-marriage record holder: the family with the biggest (end
     * julian-day − MARR julian-day) delta, where the end is the first visible
     * event after the wedding, the DIV, the husband's DEAT or the wife's DEAT.
     * Returns null when no family has both a MARR date AND a determinable end
     * date. Spans beyond
     * {@see MAX_PLAUSIBLE_MARRIAGE_DURATION} years are skipped.
     */
    public function longestMarriageRecord(): ?FamilyDurationYearsRecord
    {
        $bestYears = 0;
        $bestXref  = null;

        foreach ($this->marriageDurationPairs() as $pair) {
            $years = CalendarSpan::wholeYears($pair['marrJd'], $pair['endJd']);

            // An implausible span is skipped, so the next candidate can still
            // hold the record instead of one data-entry error hiding the card.
            if ($years > self::MAX_PLAUSIBLE_MARRIAGE_DURATION) {
                continue;
            }

            // Seed on the first pair ($bestXref === null), then strict-greater,
            // with a byte-order (strcmp) tie-break on the smaller xref so an
            // equal-duration tie picks a stable, engine-independent holder (the
            // pairs query carries no ORDER BY; strcmp, not `<`, so numeric-
            // looking xrefs compare byte-wise). The seed mirrors
            // shortestMarriageRecord and makes the pick independent of the
            // $bestYears start value; the $bestYears <= 0 cap below still drops
            // a zero-year-only result.
            if (($bestXref === null) || ($years > $bestYears) || (($years === $bestYears) && (strcmp($pair['xref'], $bestXref) < 0))) {
                $bestYears = $years;
                $bestXref  = $pair['xref'];
            }
        }

        if (($bestXref === null) || ($bestYears <= 0)) {
            return null;
        }

        $family = Registry::familyFactory()->make($bestXref, $this->tree);

        if (!$family instanceof Family) {
            return null;
        }

        return new FamilyDurationYearsRecord(family: $family, durationYears: $bestYears);
    }

    /**
     * Shortest recorded marriage: smallest positive `(end julian-day − MARR
     * julian-day)` delta. A divorce one day after the wedding wins; a same-day
     * end is excluded because the underlying iterator only accepts a
     * terminating event strictly after the marriage. Returns the duration in
     * days rather than years so a one-week or one-month "fastest split" stays
     * meaningful.
     */
    public function shortestMarriageRecord(): ?FamilyDurationDaysRecord
    {
        $bestDays = null;
        $bestXref = null;

        foreach ($this->marriageDurationPairs() as $pair) {
            $days = $pair['endJd'] - $pair['marrJd'];

            // Strict-less, with a byte-order (strcmp) tie-break on the smaller
            // xref so an equal-duration tie picks a stable, engine-independent
            // holder. No explicit null-guard on $bestXref: reaching the tie
            // operand means the `$bestDays === null` seed already fired, which
            // sets $bestDays and $bestXref together, so $bestXref is a string
            // here.
            if (($bestDays === null) || ($days < $bestDays) || (($days === $bestDays) && (strcmp($pair['xref'], $bestXref) < 0))) {
                $bestDays = $days;
                $bestXref = $pair['xref'];
            }
        }

        if (($bestXref === null) || ($bestDays <= 0)) {
            return null;
        }

        $family = Registry::familyFactory()->make($bestXref, $this->tree);

        if (!$family instanceof Family) {
            return null;
        }

        return new FamilyDurationDaysRecord(family: $family, durationDays: $bestDays);
    }

    /**
     * Top-N shortest and longest marriages, each carrying how it ended. Walks
     * the same duration pairs as the single-record holders, ranks them by day
     * delta, and returns the `$topN` shortest (ascending) and `$topN` longest
     * (descending). Spans beyond {@see MAX_PLAUSIBLE_MARRIAGE_DURATION} years are
     * dropped from both lists, matching {@see longestMarriageRecord()}. Only the
     * families that actually make a list are resolved to a label, through the
     * factory so {@see Family::fullName()} applies webtrees' own privacy
     * filtering.
     *
     * @param int $topN Number of marriages to return in each list
     *
     * @return array{shortest: list<MarriageDurationExtreme>, longest: list<MarriageDurationExtreme>}
     */
    public function getMarriageDurationExtremes(int $topN = 3): array
    {
        if ($topN < 1) {
            return ['shortest' => [], 'longest' => []];
        }

        $candidates = [];

        foreach ($this->marriageDurationPairs() as $pair) {
            $days  = $pair['endJd'] - $pair['marrJd'];
            $years = CalendarSpan::wholeYears($pair['marrJd'], $pair['endJd']);

            if ($years > self::MAX_PLAUSIBLE_MARRIAGE_DURATION) {
                continue;
            }

            $candidates[] = [
                'xref'      => $pair['xref'],
                'days'      => $days,
                'years'     => $years,
                'endReason' => $pair['endReason'],
            ];
        }

        // Rank by day delta once, with a stable XREF tiebreak so equal-duration
        // marriages keep a reproducible order at the list cutoff. The label is
        // resolved only for the rows that actually make a list.
        usort(
            $candidates,
            static function (array $a, array $b): int {
                $byDays = $a['days'] <=> $b['days'];

                if ($byDays !== 0) {
                    return $byDays;
                }

                return strcmp($a['xref'], $b['xref']);
            }
        );

        $shortest      = array_slice($candidates, 0, $topN);
        $shortestXrefs = array_column($shortest, 'xref');

        // Build the longest list from the far end, skipping any marriage already
        // shown as a shortest one — so a tree with fewer than 2 * $topN datable
        // marriages never lists the same couple in both columns.
        $longest = [];

        foreach (array_reverse($candidates) as $candidate) {
            if (count($longest) >= $topN) {
                break;
            }

            if (in_array($candidate['xref'], $shortestXrefs, true)) {
                continue;
            }

            $longest[] = $candidate;
        }

        return [
            'shortest' => $this->toMarriageExtremes($shortest),
            'longest'  => $this->toMarriageExtremes($longest),
        ];
    }

    /**
     * Resolve each ranked duration row to a {@see MarriageDurationExtreme},
     * dropping rows whose family no longer resolves.
     *
     * @param list<array{xref: string, days: int, years: int, endReason: MarriageEndReason}> $rows
     *
     * @return list<MarriageDurationExtreme>
     */
    private function toMarriageExtremes(array $rows): array
    {
        $out = [];

        foreach ($rows as $row) {
            $family = Registry::familyFactory()->make($row['xref'], $this->tree);

            if (!$family instanceof Family) {
                continue;
            }

            // A family the viewer may not see never reaches this list, and
            // fullName() applies webtrees' own name privacy to the couple label.
            // The end-cause gate is a second check on the record resolved here
            // (AGENTS.md, Privacy).
            $out[] = new MarriageDurationExtreme(
                familyXref: $row['xref'],
                label: RecordName::plain($family->fullName()),
                durationDays: $row['days'],
                durationYears: $row['years'],
                endReason: $family->canShow() ? $row['endReason'] : null,
            );
        }

        return $out;
    }

    /**
     * Youngest spouse at marriage: smallest positive (MARR julian- day −
     * spouse-BIRT julian-day) across the tree. Restricted to one sex per call
     * ('M' = husband, 'F' = wife). Implausible young ages (below {@see
     * self::MIN_PLAUSIBLE_SPOUSE_AGE}) are dropped to filter out data-entry
     * errors where BIRT and MARR were swapped.
     *
     * @param string $sex 'M' for husbands, 'F' for wives
     */
    public function youngestSpouseAtMarriageRecord(string $sex): ?IndividualAgeRecord
    {
        return $this->spouseAtMarriageRecord($sex, AgePairExtremum::Lowest);
    }

    /**
     * Oldest spouse at marriage: mirror of {@see
     * youngestSpouseAtMarriageRecord()}.
     *
     * @param string $sex 'M' for husbands, 'F' for wives
     */
    public function oldestSpouseAtMarriageRecord(string $sex): ?IndividualAgeRecord
    {
        return $this->spouseAtMarriageRecord($sex, AgePairExtremum::Highest);
    }

    /**
     * Shared min / max walk over the spouse-age iterator with the plausibility
     * band applied before the comparison. The caller picks the direction via
     * {@see AgePairExtremum}.
     */
    private function spouseAtMarriageRecord(string $sex, AgePairExtremum $direction): ?IndividualAgeRecord
    {
        $plausible = (function () use ($sex): iterable {
            foreach ($this->spouseAgeAtMarriage($sex) as $entry) {
                if ($entry['years'] < self::MIN_PLAUSIBLE_SPOUSE_AGE) {
                    continue;
                }

                if ($entry['years'] > self::MAX_PLAUSIBLE_SPOUSE_AGE) {
                    continue;
                }

                yield $entry;
            }
        })();

        $best = $direction->pick($plausible);

        return IndividualAgeRecordResolver::resolve(
            $this->tree,
            $best['xref'] ?? null,
            $best['years'] ?? null,
        );
    }

    /**
     * Most marriages per individual: the person who participated in the largest
     * number of FAM records (as husband or wife). Recorded via the `link` table
     * — one FAMS link per marriage.
     */
    public function mostSpousesRecord(): ?IndividualCountRecord
    {
        $row = TreeScope::table($this->tree, 'link')
            ->where('l_type', '=', 'FAMS')
            ->groupBy('l_from')
            ->orderByRaw('COUNT(*) DESC')
            // Deterministic tie-break: on an equal marriage count keep the
            // smaller xref so the single record holder is stable across runs
            // and engines, not row-order-dependent.
            ->orderBy('l_from')
            ->select(['l_from AS xref', new Expression('COUNT(*) AS marriage_count')])
            ->first();

        if ($row === null) {
            return null;
        }

        $xref  = RowCast::string($row, 'xref');
        $count = RowCast::int($row, 'marriage_count');

        if (($xref === '') || ($count < 2)) {
            return null;
        }

        $individual = Registry::individualFactory()->make($xref, $this->tree);

        if (!$individual instanceof Individual) {
            return null;
        }

        return new IndividualCountRecord(individual: $individual, count: $count);
    }

    /**
     * Per-spouse age at marriage, one row per family, carrying the husband or
     * wife xref so the youngest / oldest-spouse records can resolve the
     * individual. Ranged dates are collapsed onto their lower-bound julian day
     * (MIN(d_julianday1)) so a single spouse never surfaces twice. This is
     * deliberately the lower bound, unlike {@see ageAtMarriageDistribution()}
     * which collapses the marriage onto its upper bound (MAX(d_julianday2), the
     * maximum-possible-age idiom): the record path reports the conservative
     * extreme, so the two must not be merged. Result is memoised per `$sex` so
     * the Overview tab's young/old extreme pair shares a single SELECT per sex.
     *
     * @param string $sex 'M' or 'F'
     *
     * @return array<int, array{years: int, xref: string}>
     */
    private function spouseAgeAtMarriage(string $sex): array
    {
        if (isset($this->spouseAgeAtMarriageCache[$sex])) {
            return $this->spouseAgeAtMarriageCache[$sex];
        }

        $spouseColumn = Sex::from($sex)->spouseColumn();

        $rows = TreeScope::table($this->tree, 'families', 'fam')
            ->join('dates AS marr', static function (JoinClause $join): void {
                DateJoin::on($join, 'marr', 'fam.f_file', 'fam.f_id', 'MARR', DateJoin::JD_GREATER_THAN_ZERO);
            })
            ->join('dates AS birth', static function (JoinClause $join) use ($spouseColumn): void {
                DateJoin::on($join, 'birth', 'fam.f_file', 'fam.' . $spouseColumn, 'BIRT', DateJoin::JD_GREATER_THAN_ZERO);
            })
            // Ranged MARR / spouse BIRT dates produce two `dates` rows per
            // anchor, so a FAM with a ranged date would surface once per range
            // bound and invent a phantom extreme. Group by the family and
            // collapse both anchors onto their lower-bound julian day
            // (MIN(d_julianday1)) so each spouse contributes one age.
            ->groupBy('fam.f_id', 'fam.' . $spouseColumn)
            ->select([
                'fam.' . $spouseColumn . ' AS xref',
                DateAggregate::min('marr', 'd_julianday1', 'marr_jd'),
                DateAggregate::min('birth', 'd_julianday1', 'birth_jd'),
            ])
            ->get();

        $out = [];

        foreach ($rows as $row) {
            $marrJd  = RowCast::int($row, 'marr_jd');
            $birthJd = RowCast::int($row, 'birth_jd');
            $xref    = RowCast::string($row, 'xref');

            if ($xref === '') {
                continue;
            }

            if ($marrJd <= 0) {
                continue;
            }

            if ($birthJd <= 0) {
                continue;
            }

            if ($marrJd <= $birthJd) {
                continue;
            }

            $out[] = ['years' => CalendarSpan::wholeYears($birthJd, $marrJd), 'xref' => $xref];
        }

        $this->spouseAgeAtMarriageCache[$sex] = $out;

        return $out;
    }

    /**
     * Every family the viewer may see with a dated wedding and a dated end,
     * returned as a `{marrJd, endJd, xref, endReason}` row. The accepted dates
     * decide which families are read, so a date that only a change awaiting
     * approval adds does not bring a family in. Callers turn it into
     * years (durationDistribution, longestMarriageRecord) or days
     * (shortestMarriageRecord). The days come from the facts the viewer may see
     * in webtrees. The end is the first visible divorce or visible death of a
     * spouse after the wedding, and `endReason` names that same event. Of several
     * deaths of a spouse the first one listed counts. A family with a visible
     * divorce but no usable divorce date is left out, because the end of its
     * marriage is unknown. Memoised per instance.
     *
     * @return array<int, array{marrJd: int, endJd: int, xref: string, endReason: MarriageEndReason}>
     */
    private function marriageDurationPairs(): array
    {
        if ($this->marriageDurationPairsCache !== null) {
            return $this->marriageDurationPairsCache;
        }

        // Ranged MARR / DIV / DEAT dates (BET..AND / FROM..TO) each
        // produce two `dates` rows, so the four-way JOIN can return
        // up to 2^4 = 16 rows per FAM if every anchor is ranged.
        // Grouping by `f_id` keeps one candidate per family. The
        // aggregated days only decide whether a family has a wedding
        // and a possible end, the days themselves come from the
        // visible facts in visibleDurationPair().
        //
        // `families.f_id AS xref` carries the full alias because
        // strict `ONLY_FULL_GROUP_BY` MySQL parsers (e.g. issue #46
        // on Strato) demand the GROUP BY column and the SELECT
        // reference name the same qualified identifier; an
        // unprefixed `f_id` would be rejected even though both
        // resolve to the same primary-key column.
        $rows = TreeScope::table($this->tree, 'families')
            ->join('dates AS marr', static function (JoinClause $join): void {
                DateJoin::on($join, 'marr', 'f_file', 'f_id', 'MARR');
            })
            ->leftJoin('dates AS divr', static function (JoinClause $join): void {
                DateJoin::on($join, 'divr', 'f_file', 'f_id', 'DIV');
            })
            ->leftJoin('dates AS husb_d', static function (JoinClause $join): void {
                DateJoin::on($join, 'husb_d', 'f_file', 'f_husb', 'DEAT');
            })
            ->leftJoin('dates AS wife_d', static function (JoinClause $join): void {
                DateJoin::on($join, 'wife_d', 'f_file', 'f_wife', 'DEAT');
            })
            ->select([
                'families.f_id AS xref',
                DateAggregate::min('marr', 'd_julianday1', 'marr_jd'),
                DateAggregate::min('divr', 'd_julianday1', 'div_jd'),
                DateAggregate::min('husb_d', 'd_julianday1', 'husb_jd'),
                DateAggregate::min('wife_d', 'd_julianday1', 'wife_jd'),
            ])
            ->groupBy('families.f_id')
            ->get();

        // The date index carries no privacy check, so it only narrows the
        // candidates: a family with a wedding and a possible end. The days
        // themselves come from the facts the viewer may see.
        $candidates = [];

        foreach ($rows as $row) {
            $xref = RowCast::string($row, 'xref');

            if (
                ($xref === '')
                || (RowCast::int($row, 'marr_jd') <= 0)
                || ((RowCast::int($row, 'div_jd') <= 0) && (RowCast::int($row, 'husb_jd') <= 0) && (RowCast::int($row, 'wife_jd') <= 0))
            ) {
                continue;
            }

            $candidates[] = $xref;
        }

        $out = [];

        foreach (array_chunk($candidates, VisibleFamily::CHUNK_SIZE) as $chunk) {
            $gedcoms = [];

            foreach (TreeScope::table($this->tree, 'families')->whereIn('f_id', $chunk)->select(['f_id', 'f_gedcom'])->get() as $gedcomRow) {
                $gedcoms[RowCast::string($gedcomRow, 'f_id')] = RowCast::string($gedcomRow, 'f_gedcom');
            }

            $pairs = VisibleFamily::withinScope(
                $this->tree,
                function () use ($chunk, $gedcoms): array {
                    VisibleFamily::preloadMembers($this->tree, array_values($gedcoms));

                    $visible = [];

                    foreach ($chunk as $xref) {
                        $pair = $this->visibleDurationPair($xref, $gedcoms[$xref] ?? '');

                        if ($pair !== null) {
                            $visible[] = $pair;
                        }
                    }

                    return $visible;
                },
            );

            foreach ($pairs as $pair) {
                $out[] = $pair;
            }
        }

        $this->marriageDurationPairsCache = $out;

        return $out;
    }

    /**
     * The duration row of one family as the viewer sees it in webtrees, or null
     * when the viewer may not see the family or no visible fact dates the
     * wedding and an end. The wedding is the earliest visible marriage fact.
     * Visible divorces of which none carries a usable date leave the end
     * unknown, so the family is left out.
     *
     * @param string $xref   The XREF of the family
     * @param string $gedcom The raw `f_gedcom` text of the family
     *
     * @return array{marrJd: int, endJd: int, xref: string, endReason: MarriageEndReason}|null
     */
    private function visibleDurationPair(
        string $xref,
        string $gedcom,
    ): ?array {
        $family = VisibleFamily::find($this->tree, $xref, $gedcom);

        if (!$family instanceof Family) {
            return null;
        }

        // A fact that waits for deletion is left out, so for a family read here
        // an editor gets the days of the pending record, not a mix of old and new.
        $marrJd = $this->earliestFactDay($family->facts(['MARR'], false, null, true));

        if ($marrJd === null) {
            return null;
        }

        $divorces = $family->facts(['DIV'], false, null, true);

        if ($divorces->isNotEmpty() && ($this->earliestFactDay($divorces) === null)) {
            return null;
        }

        // The first divorce after the wedding, so a divorce dated before a
        // visible remarriage of the couple does not hide a later one.
        $divJd = $this->earliestFactDay($divorces, $marrJd);

        // The marriage's end is the earliest terminating event recorded
        // after the wedding. A divorce or death dated on or before the
        // marriage cannot end it — a data-entry inversion or an event
        // mis-attached to the family — so such a date is ignored rather
        // than letting it drop the whole (otherwise datable) marriage.
        $endJd = $this->earliestAfter($marrJd, [
            $divJd,
            $this->spouseDeathDay($family, 'HUSB', $family->husband()),
            $this->spouseDeathDay($family, 'WIFE', $family->wife()),
        ]);

        if ($endJd === null) {
            return null;
        }

        // A divorce wins only when it is the earliest end, so a spouse who died
        // before a recorded divorce still classifies as ended by death.
        $endReason = ($divJd === $endJd) ? MarriageEndReason::Divorce : MarriageEndReason::Death;

        return ['marrJd' => $marrJd, 'endJd' => $endJd, 'xref' => $xref, 'endReason' => $endReason];
    }

    /**
     * The day of the visible death of a spouse, or null when the viewer may not
     * see the spouse, the link to the spouse or a dated death. Of several deaths
     * the first one listed with a valid date counts, the one the webtrees pages
     * show as the date of death.
     *
     * @param Family          $family The family of the spouse
     * @param string          $tag    `HUSB` or `WIFE`
     * @param Individual|null $spouse The spouse
     *
     * @return int|null The julian day of the death
     */
    private function spouseDeathDay(
        Family $family,
        string $tag,
        ?Individual $spouse,
    ): ?int {
        if (!$spouse instanceof Individual) {
            return null;
        }

        if (!VisibleFamily::showsSpouse($family, $tag, $spouse->xref())) {
            return null;
        }

        foreach ($spouse->facts(['DEAT'], false, null, true) as $death) {
            if ($death->date()->isOK()) {
                return $death->date()->minimumJulianDay();
            }
        }

        return null;
    }

    /**
     * The lowest julian day after `$floor` of the dated facts, or null when no
     * fact carries a usable date after it. A ranged date counts at its lower
     * bound.
     *
     * @param iterable<Fact> $facts The facts the viewer may see
     * @param int            $floor The day the result must lie after
     *
     * @return int|null The julian day
     */
    private function earliestFactDay(
        iterable $facts,
        int $floor = 0,
    ): ?int {
        $earliest = null;

        foreach ($facts as $fact) {
            $day = $fact->date()->minimumJulianDay();

            if (($day > $floor) && (($earliest === null) || ($day < $earliest))) {
                $earliest = $day;
            }
        }

        return $earliest;
    }

    /**
     * Couple age-gap distribution as a two-sided bucket histogram. The absolute
     * birth-year gap is binned into seven shared 5-year magnitude bands; each
     * band carries the count of couples where the husband is the older partner
     * (`left`) and where the wife is (`right`), so the two sides read against
     * the same band labels.
     *
     * @return array<string, array{left: int, right: int}> Band label → `{left: husband-older, right: wife-older}` counts
     */
    public function ageGapDistribution(): array
    {
        // Webtrees writes TWO rows into the `dates` table for every
        // BET..AND / FROM..TO date — one per range bound — so a JOIN
        // without grouping would surface the same FAM twice per
        // ranged BIRT. Grouping by `f_id` and aggregating each
        // spouse's BIRT with `MIN(d_julianday1)` collapses ranged
        // rows into the lower-bound julian day, yielding one entry
        // per family.
        $rows = TreeScope::table($this->tree, 'families')
            ->join('dates AS hb', static function (JoinClause $join): void {
                DateJoin::on($join, 'hb', 'f_file', 'f_husb', 'BIRT');
            })
            ->join('dates AS wb', static function (JoinClause $join): void {
                DateJoin::on($join, 'wb', 'f_file', 'f_wife', 'BIRT');
            })
            ->select([
                DateAggregate::min('hb', 'd_julianday1', 'hb_jd'),
                DateAggregate::min('wb', 'd_julianday1', 'wb_jd'),
            ])
            ->groupBy('families.f_id')
            ->get();

        $bands = self::AGE_GAP_BANDS;
        $dist  = [];

        foreach ($bands as $band) {
            $dist[$band] = ['left' => 0, 'right' => 0];
        }

        foreach ($rows as $row) {
            $hbJd = RowCast::int($row, 'hb_jd');
            $wbJd = RowCast::int($row, 'wb_jd');

            if ($hbJd <= 0) {
                continue;
            }

            if ($wbJd <= 0) {
                continue;
            }

            // Husband born first (smaller julian day) → husband older; the sign
            // of the raw day difference settles couples less than a year apart,
            // and an exact same-day tie is neither partner older and drops out.
            $diff = $hbJd - $wbJd;

            if ($diff === 0) {
                continue;
            }

            $years = CalendarSpan::wholeYears($hbJd, $wbJd);
            $rank  = max(0, min(count($bands) - 1, intdiv($years, self::AGE_GAP_BUCKET)));
            $band  = $bands[$rank];

            if ($diff < 0) {
                ++$dist[$band]['left'];
            } else {
                ++$dist[$band]['right'];
            }
        }

        return $dist;
    }

    /**
     * Widowhood / widower-interval histogram: for every FAM where both spouses
     * carry a recorded DEAT date, computes the number of full years the
     * survivor outlived the first-deceased partner and groups the results into
     * 5-year bands up to a 50+ overflow. Couples where both spouses died on the
     * same julian day land in the 0–4 band; rows where neither spouse outlived
     * the other (impossible by construction once both DEAT exist) are still
     * tolerated and skipped silently.
     *
     * The repository keeps the result in `[bucketLabel => count]` shape so the
     * consumer mirrors the existing duration / age-gap histograms instead of
     * carrying a new payload contract.
     *
     * @return array<string, int>
     */
    public function widowhoodYearsDistribution(): array
    {
        // Ranged DEAT dates (BET..AND / FROM..TO) produce two `dates`
        // rows per spouse — without grouping by `f_id` a single
        // FAM with one ranged DEAT would surface twice with different
        // widowhood values. Aggregating each DEAT with the upper-
        // bound `MAX(d_julianday2)` matches the webtrees-core
        // "maximum-possible-lifespan" idiom and keeps the histogram
        // bucket at one entry per family.
        $rows = TreeScope::table($this->tree, 'families')
            ->join('dates AS husb_d', static function (JoinClause $join): void {
                DateJoin::on($join, 'husb_d', 'f_file', 'f_husb', 'DEAT');
            })
            ->join('dates AS wife_d', static function (JoinClause $join): void {
                DateJoin::on($join, 'wife_d', 'f_file', 'f_wife', 'DEAT');
            })
            ->select([
                DateAggregate::max('husb_d', 'd_julianday2', 'husb_jd'),
                DateAggregate::max('wife_d', 'd_julianday2', 'wife_jd'),
            ])
            ->groupBy('families.f_id')
            ->get();

        $buckets = AgeBuckets::init(0, self::WIDOWHOOD_MAX, self::WIDOWHOOD_BUCKET);

        foreach ($rows as $row) {
            $husbJd = RowCast::int($row, 'husb_jd');
            $wifeJd = RowCast::int($row, 'wife_jd');

            if ($husbJd <= 0) {
                continue;
            }

            if ($wifeJd <= 0) {
                continue;
            }

            // The span is read as widowhood length regardless of which spouse
            // outlived the other — the histogram is about the gap between the
            // two deaths, not the sex of the survivor — so the endpoint order
            // is immaterial.
            $years = CalendarSpan::wholeYears($husbJd, $wifeJd);

            $label           = AgeBuckets::label($years, self::WIDOWHOOD_MAX, self::WIDOWHOOD_BUCKET);
            $buckets[$label] = ($buckets[$label] ?? 0) + 1;
        }

        return $buckets;
    }

    /**
     * Months between a deceased spouse's death and the survivor's next marriage,
     * mapped onto the {@see REMARRIAGE_INTERVAL_BANDS} month bands — the
     * {@see widowhoodYearsDistribution()} cousin that asks how soon, not how
     * long. A person's marriages are ordered by date; for each marriage after
     * the first, when the previous spouse had already died the gap is bucketed.
     * Unions that ended in divorce (the previous spouse is still alive at the
     * next marriage) and widows who never remarried contribute nothing.
     *
     * @return array<string, int>
     */
    public function remarriageIntervalDistribution(): array
    {
        $marriageRows = TreeScope::table($this->tree, 'families')
            ->join('dates AS marr', static function (JoinClause $join): void {
                DateJoin::on($join, 'marr', 'families.f_file', 'families.f_id', 'MARR', DateJoin::JD_GREATER_THAN_ZERO);
            })
            ->select([
                'families.f_husb AS husb',
                'families.f_wife AS wife',
                DateAggregate::max('marr', 'd_julianday2', 'marr_jd'),
            ])
            // `f_husb` / `f_wife` are non-aggregated, so they must join `f_id`
            // in the GROUP BY: MySQL / MariaDB reject a bare selected column
            // under `ONLY_FULL_GROUP_BY`. Both are functionally determined by
            // the unique `f_id`, so the grouping unit stays one row per family.
            ->groupBy('families.f_id', 'families.f_husb', 'families.f_wife')
            ->get();

        $deathByXref = [];

        $deathRows = TreeScope::table($this->tree, 'individuals')
            ->join('dates AS deat', static function (JoinClause $join): void {
                DateJoin::on($join, 'deat', 'individuals.i_file', 'individuals.i_id', 'DEAT', DateJoin::JD_GREATER_THAN_ZERO);
            })
            ->select([
                'individuals.i_id AS xref',
                DateAggregate::max('deat', 'd_julianday2', 'deat_jd'),
            ])
            ->groupBy('individuals.i_id')
            ->get();

        foreach ($deathRows as $row) {
            $deathByXref[RowCast::string($row, 'xref')] = RowCast::int($row, 'deat_jd');
        }

        // Group each person's marriages so consecutive ones can be paired.
        $marriagesByPerson = [];

        foreach ($marriageRows as $row) {
            $marriageJd = RowCast::int($row, 'marr_jd');

            if ($marriageJd <= 0) {
                continue;
            }

            $husband = RowCast::string($row, 'husb');
            $wife    = RowCast::string($row, 'wife');

            if ($husband === '') {
                continue;
            }

            if ($wife === '') {
                continue;
            }

            $marriagesByPerson[$husband][] = ['jd' => $marriageJd, 'spouse' => $wife];
            $marriagesByPerson[$wife][]    = ['jd' => $marriageJd, 'spouse' => $husband];
        }

        $buckets = array_fill_keys(self::REMARRIAGE_INTERVAL_BANDS, 0);

        foreach ($marriagesByPerson as $marriages) {
            if (count($marriages) < 2) {
                continue;
            }

            usort($marriages, static fn (array $a, array $b): int => $a['jd'] <=> $b['jd']);

            for ($i = 1, $count = count($marriages); $i < $count; ++$i) {
                $previousMarriage    = $marriages[$i - 1] ?? ['jd' => 1, 'spouse' => '?'];
                $currentMarriage     = $marriages[$i] ?? ['jd' => 1, 'spouse' => '?'];
                $previousSpouseDeath = $deathByXref[$previousMarriage['spouse']] ?? 0;

                // Skip unless the previous spouse died on or before this
                // marriage — a still-living previous spouse means the earlier
                // union ended in divorce, not widowhood.
                if ($previousSpouseDeath <= 0) {
                    continue;
                }

                if ($previousSpouseDeath > $currentMarriage['jd']) {
                    continue;
                }

                $months = CalendarSpan::wholeMonths($previousSpouseDeath, $currentMarriage['jd']);

                $band           = $this->remarriageIntervalBand($months);
                $buckets[$band] = ($buckets[$band] ?? 0) + 1;
            }
        }

        return $buckets;
    }

    /**
     * Map a whole-month remarriage interval onto its
     * {@see REMARRIAGE_INTERVAL_BANDS} band: the first year split at six months,
     * then yearly up to five years, then a 60+ tail.
     */
    private function remarriageIntervalBand(int $months): string
    {
        return match (true) {
            $months < 6  => '<6',
            $months < 12 => '6–11',
            $months < 24 => '12–23',
            $months < 36 => '24–35',
            $months < 48 => '36–47',
            $months < 60 => '48–59',
            default      => '60+',
        };
    }

    /**
     * Weddings grouped by GEDCOM month abbreviation. Every recorded marriage
     * with a recorded month counts, also a later marriage of a person who
     * married before. A marriage without a month is not counted, so the total
     * can be lower than that of {@see weddingsByCentury()}. Months without a
     * wedding are absent from the map.
     *
     * @return array<string, int>
     */
    public function weddingsByMonth(): array
    {
        return EventMonthTally::countByMonth($this->datedEvents->forFact('MARR'));
    }

    /**
     * Weddings grouped by century, keyed by the signed 1-based century number
     * (negative for BCE). Output shape is `[century => count]`. Counts each
     * family once even when its MARR is a range date (which webtrees stores as
     * two `dates` rows).
     *
     * @return array<int, int>
     */
    public function weddingsByCentury(): array
    {
        return EventCenturyTally::countByCentury($this->datedEvents->forFact('MARR'));
    }

    /**
     * Earliest Julian-day number strictly greater than $floor from a list of
     * nullable candidates, or null when none qualify. A $floor of 0 selects the
     * earliest positive value; the marriage julian-day selects the earliest
     * terminating event after the wedding.
     *
     * @param int         $floor      Exclusive lower bound the candidate must exceed
     * @param list<mixed> $candidates Nullable, possibly non-numeric julian-day candidates
     */
    private function earliestAfter(int $floor, array $candidates): ?int
    {
        $earliest = null;

        foreach ($candidates as $candidate) {
            if (!is_numeric($candidate)) {
                continue;
            }

            $value = (int) $candidate;

            if ($value <= $floor) {
                continue;
            }

            if (($earliest === null) || ($value < $earliest)) {
                $earliest = $value;
            }
        }

        return $earliest;
    }
}
