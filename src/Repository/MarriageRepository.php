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
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use Generator;
use Illuminate\Database\Query\Expression;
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
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\EarliestFact;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RecordName;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\VisibleFamily;

use function array_chunk;
use function array_column;
use function array_fill_keys;
use function array_reverse;
use function array_slice;
use function count;
use function in_array;
use function intdiv;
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
     * @param Tree                      $tree             The tree the statistics are computed for
     * @param VisibleMarriageRepository $visibleMarriages The marriages the viewer may see, read once per request
     */
    public function __construct(
        private readonly Tree $tree,
        private readonly VisibleMarriageRepository $visibleMarriages,
    ) {
    }

    /**
     * Age-at-marriage distribution for one sex, bucketed into 5-year bands plus
     * a 60+ overflow. The age runs from the first day of the birth, see
     * {@see EarliestFact::date()}, to the last day that the dates of the wedding
     * name.
     *
     * @param string $sex 'M' for husbands, 'F' for wives
     *
     * @return array<string, int>
     */
    public function ageAtMarriageDistribution(string $sex): array
    {
        $side    = Sex::from($sex);
        $buckets = AgeBuckets::init(0, self::AGE_AT_MARRIAGE_MAX, self::AGE_AT_MARRIAGE_BUCKET);

        foreach ($this->visibleMarriages->couples() as $couple) {
            $birthDay   = $couple->partner($side)?->birthDay;
            $weddingDay = $couple->lastWeddingDay;

            if (
                ($birthDay === null)
                || ($weddingDay === null)
                || ($weddingDay <= $birthDay)
            ) {
                continue;
            }

            $years = CalendarSpan::wholeYears($birthDay, $weddingDay);
            $label = AgeBuckets::label($years, self::AGE_AT_MARRIAGE_MAX, self::AGE_AT_MARRIAGE_BUCKET);

            $buckets[$label] = ($buckets[$label] ?? 0) + 1;
        }

        return $buckets;
    }

    /**
     * Years from the visible wedding to the end selected by
     * {@see VisibleMarriageRepository::ended()}, bucketed by DURATION_BUCKET up to
     * DURATION_MAX.
     *
     * @return array<string, int>
     */
    public function durationDistribution(): array
    {
        $buckets = AgeBuckets::init(0, self::DURATION_MAX, self::DURATION_BUCKET);

        foreach ($this->visibleMarriages->ended() as $marriage) {
            $years           = CalendarSpan::wholeYears($marriage->weddingDay, $marriage->endDay);
            $label           = AgeBuckets::label($years, self::DURATION_MAX, self::DURATION_BUCKET);
            $buckets[$label] = ($buckets[$label] ?? 0) + 1;
        }

        return $buckets;
    }

    /**
     * Single longest-marriage record holder, ranked by whole years and then
     * by XREF in byte order. The end follows the visible-fact rule in
     * {@see VisibleMarriageRepository::ended()}. Returns null when no marriage
     * within the limit lasted at least one whole year. Spans beyond
     * {@see MAX_PLAUSIBLE_MARRIAGE_DURATION} years are skipped.
     */
    public function longestMarriageRecord(): ?FamilyDurationYearsRecord
    {
        $bestYears = 0;
        $bestXref  = null;

        foreach ($this->visibleMarriages->ended() as $marriage) {
            $years = CalendarSpan::wholeYears($marriage->weddingDay, $marriage->endDay);

            // An implausible span is skipped, so the next candidate can still
            // hold the record instead of one data-entry error hiding the card.
            if ($years > self::MAX_PLAUSIBLE_MARRIAGE_DURATION) {
                continue;
            }

            // The marriages come in no defined order, so the smaller XREF in byte
            // order wins a tie. A comparison with `<` would read digit-only XREFs
            // as numbers.
            if (($bestXref === null) || ($years > $bestYears) || (($years === $bestYears) && (strcmp($marriage->xref, $bestXref) < 0))) {
                $bestYears = $years;
                $bestXref  = $marriage->xref;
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

        foreach ($this->visibleMarriages->ended() as $marriage) {
            $days = $marriage->endDay - $marriage->weddingDay;

            // Strict-less, with a byte-order (strcmp) tie-break on the smaller
            // xref so an equal-duration tie picks a stable, engine-independent
            // holder. No explicit null-guard on $bestXref: reaching the tie
            // operand means the `$bestDays === null` seed already fired, which
            // sets $bestDays and $bestXref together, so $bestXref is a string
            // here.
            if (($bestDays === null) || ($days < $bestDays) || (($days === $bestDays) && (strcmp($marriage->xref, $bestXref) < 0))) {
                $bestDays = $days;
                $bestXref = $marriage->xref;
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
     * the same marriages as the single-record holders, ranks them by day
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

        foreach ($this->visibleMarriages->ended() as $marriage) {
            $days  = $marriage->endDay - $marriage->weddingDay;
            $years = CalendarSpan::wholeYears($marriage->weddingDay, $marriage->endDay);

            if ($years > self::MAX_PLAUSIBLE_MARRIAGE_DURATION) {
                continue;
            }

            $candidates[] = [
                'xref'      => $marriage->xref,
                'days'      => $days,
                'years'     => $years,
                'endReason' => $marriage->endReason,
            ];
        }

        // Rank by day delta once, with a stable XREF tiebreak so equal-duration
        // marriages keep a reproducible order at the list cutoff. The couple
        // labels are resolved for the listed rows only.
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
            // Keep the end-cause gate as defence in depth when resolving the
            // family again (AGENTS.md, Privacy).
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
     * Youngest spouse at marriage: the shortest time from the birth to the wedding
     * among the couples and dates that the viewer may see. Restricted to one sex
     * per call ('M' = husband, 'F' = wife). Implausible young ages (below {@see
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
     * Most marriages per individual: the person who takes part as husband or wife
     * in the largest number of families that the viewer may see, on a tie the one
     * with the smaller XREF. The accepted links decide who is checked and in which
     * order, and the search ends when no further person has enough of them. A link
     * that only a pending change adds counts for a person who is checked, but it
     * neither brings a person in nor changes the order.
     *
     * @return IndividualCountRecord|null The person and the number of families, null
     *                                    when nobody belongs to more than one
     */
    public function mostSpousesRecord(): ?IndividualCountRecord
    {
        $rows = TreeScope::table($this->tree, 'link')
            ->where('l_type', '=', 'FAMS')
            ->groupBy('l_from')
            ->havingRaw('COUNT(*) > 1')
            ->orderByRaw('COUNT(*) DESC')
            ->orderBy('l_from')
            ->select(['l_from AS xref', new Expression('COUNT(*) AS marriage_count')])
            ->get()
            ->all();

        $holder = null;
        $most   = 1;

        foreach (array_chunk($rows, VisibleFamily::CHUNK_SIZE) as $chunk) {
            [$holder, $most] = VisibleFamily::withinScope(
                $this->tree,
                function () use ($chunk, $holder, $most): array {
                    foreach ($chunk as $row) {
                        $links = RowCast::int($row, 'marriage_count');
                        $xref  = RowCast::string($row, 'xref');

                        if ($links < $most) {
                            break;
                        }

                        $winsTie = ($holder !== null) && (strcmp($xref, $holder) < 0);

                        if (($links === $most) && !$winsTie) {
                            continue;
                        }

                        $count = $this->visibleFamilyCount($xref);

                        if (($count > $most) || (($count === $most) && $winsTie)) {
                            $holder = $xref;
                            $most   = $count;
                        }
                    }

                    return [$holder, $most];
                },
            );
        }

        $individual = $holder === null
            ? null
            : Registry::individualFactory()->make($holder, $this->tree);

        return $individual instanceof Individual
            ? new IndividualCountRecord(individual: $individual, count: $most)
            : null;
    }

    /**
     * The number of families that a person belongs to as a spouse, as far as the
     * viewer may see the person, the family and the link between them.
     *
     * @param string $xref The XREF of the person
     *
     * @return int The number of families
     */
    private function visibleFamilyCount(string $xref): int
    {
        $families = [];

        foreach (Registry::individualFactory()->make($xref, $this->tree)?->facts(['FAMS'], ignore_deleted: true) ?? [] as $fact) {
            $family = $fact->target();

            if (
                ($family instanceof Family)
                && $family->canShow()
                && VisibleFamily::showsLink($family, 'HUSB', $xref)
                && VisibleFamily::showsLink($family, 'WIFE', $xref)
            ) {
                $families[$family->xref()] = true;
            }
        }

        return count($families);
    }

    /**
     * The age of each visible partner of one sex at the wedding, for the youngest
     * and the oldest record. The age runs between the first days of both dates, see
     * {@see EarliestFact::date()}, so an imprecise wedding does not invent an
     * extreme. The distribution
     * {@see ageAtMarriageDistribution()} takes the last day of the wedding instead,
     * so the two must not be merged.
     *
     * @param string $sex 'M' or 'F'
     *
     * @return Generator<int, array{years: int, xref: string}>
     */
    private function spouseAgeAtMarriage(string $sex): Generator
    {
        $side = Sex::from($sex);

        foreach ($this->visibleMarriages->couples() as $couple) {
            $partner    = $couple->partner($side);
            $weddingDay = $couple->wedding?->julianDay;

            if (
                ($partner?->birthDay === null)
                || ($weddingDay === null)
                || ($weddingDay <= $partner->birthDay)
            ) {
                continue;
            }

            yield [
                'years' => CalendarSpan::wholeYears($partner->birthDay, $weddingDay),
                'xref'  => $partner->xref,
            ];
        }
    }

    /**
     * Couple age-gap distribution as a two-sided bucket histogram. The absolute
     * birth-year gap is binned into seven shared 5-year magnitude bands; each
     * band carries the count of couples where the husband is the older partner
     * (`left`) and where the wife is (`right`), so the two sides read against
     * the same band labels. An imprecise birth counts with its lower bound, see
     * {@see EarliestFact::date()}.
     *
     * @return array<string, array{left: int, right: int}> Band label → `{left: husband-older, right: wife-older}` counts
     */
    public function ageGapDistribution(): array
    {
        $bands = self::AGE_GAP_BANDS;
        $dist  = [];

        foreach ($bands as $band) {
            $dist[$band] = ['left' => 0, 'right' => 0];
        }

        foreach ($this->visibleMarriages->couples() as $couple) {
            $husbandBirth = $couple->husband?->birthDay;
            $wifeBirth    = $couple->wife?->birthDay;

            if (
                ($husbandBirth === null)
                || ($wifeBirth === null)
            ) {
                continue;
            }

            // Husband born first (smaller julian day) → husband older; the sign
            // of the raw day difference settles couples less than a year apart,
            // and an exact same-day tie is neither partner older and drops out.
            $diff = $husbandBirth - $wifeBirth;

            if ($diff === 0) {
                continue;
            }

            $years = CalendarSpan::wholeYears($husbandBirth, $wifeBirth);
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
     * Widowhood / widower-interval histogram: for every family where the viewer
     * sees a dated death of both spouses, computes the number of full years the
     * survivor outlived the first-deceased partner and groups the results into
     * 5-year bands up to a 50+ overflow. Couples where both spouses died on the
     * same julian day land in the 0–4 band. An imprecise death counts with its
     * upper bound.
     *
     * The repository keeps the result in `[bucketLabel => count]` shape so the
     * consumer mirrors the existing duration / age-gap histograms instead of
     * carrying a new payload contract.
     *
     * @return array<string, int>
     */
    public function widowhoodYearsDistribution(): array
    {
        $buckets = AgeBuckets::init(0, self::WIDOWHOOD_MAX, self::WIDOWHOOD_BUCKET);

        foreach ($this->visibleMarriages->couples() as $couple) {
            $husbandDeath = $couple->husband?->lastDeathDay;
            $wifeDeath    = $couple->wife?->lastDeathDay;

            if (
                ($husbandDeath === null)
                || ($wifeDeath === null)
            ) {
                continue;
            }

            // The span is read as widowhood length regardless of which spouse
            // outlived the other — the histogram is about the gap between the
            // two deaths, not the sex of the survivor — so the endpoint order
            // is immaterial.
            $years = CalendarSpan::wholeYears($husbandDeath, $wifeDeath);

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
     * next marriage) and widows who never remarried contribute nothing. Only the
     * weddings and deaths that the viewer may see count.
     *
     * @return array<string, int>
     */
    public function remarriageIntervalDistribution(): array
    {
        // Group each person's marriages so consecutive ones can be paired.
        $marriagesByPerson = [];

        foreach ($this->visibleMarriages->couples() as $couple) {
            $husband    = $couple->husband;
            $wife       = $couple->wife;
            $weddingDay = $couple->lastWeddingDay;

            if ($weddingDay === null) {
                continue;
            }

            // The wedding stays in the sequence of the one partner when the other
            // is hidden or missing. Otherwise the marriages around it would pair.
            if ($husband !== null) {
                $marriagesByPerson[$husband->xref][] = [$weddingDay, $wife?->lastDeathDay];
            }

            if ($wife !== null) {
                $marriagesByPerson[$wife->xref][] = [$weddingDay, $husband?->lastDeathDay];
            }
        }

        $buckets = array_fill_keys(self::REMARRIAGE_INTERVAL_BANDS, 0);

        foreach ($marriagesByPerson as $marriages) {
            usort($marriages, static fn (array $first, array $second): int => $first[0] <=> $second[0]);

            $previousSpouseDeath = null;

            foreach ($marriages as [$weddingDay, $spouseDeath]) {
                $death               = $previousSpouseDeath;
                $previousSpouseDeath = $spouseDeath;

                // Only a previous spouse with a visible dated death on or before
                // this wedding makes it a remarriage after widowhood.
                if (
                    ($death === null)
                    || ($death > $weddingDay)
                ) {
                    continue;
                }

                $months = CalendarSpan::wholeMonths($death, $weddingDay);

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
     * Weddings grouped by GEDCOM month abbreviation. Every family that the viewer
     * may see counts with the month of its earliest visible wedding, also a later
     * marriage of a person who married before. A marriage without a month is not
     * counted, so the total can be lower than that of {@see weddingsByCentury()}.
     * Months without a wedding are absent from the map.
     *
     * @return array<string, int>
     */
    public function weddingsByMonth(): array
    {
        return EventMonthTally::countByMonth($this->visibleMarriages->weddings());
    }

    /**
     * Weddings grouped by century, keyed by the signed 1-based century number
     * (negative for BCE). Output shape is `[century => count]`. Counts each
     * family that the viewer may see once, with its earliest visible wedding.
     *
     * @return array<int, int>
     */
    public function weddingsByCentury(): array
    {
        return EventCenturyTally::countByCentury($this->visibleMarriages->weddings());
    }
}
