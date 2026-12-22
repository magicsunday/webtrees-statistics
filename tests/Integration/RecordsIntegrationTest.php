<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Integration;

use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\StatisticsData;
use Fisharebest\Webtrees\Tree;
use Illuminate\Support\Collection;
use MagicSunday\Webtrees\ModuleBase\Support\Locale\IsoCountryMap;
use MagicSunday\Webtrees\Statistic\Model\Ranking\RankingEntry;
use MagicSunday\Webtrees\Statistic\Model\Tree\TreeRecordsReport;
use MagicSunday\Webtrees\Statistic\Repository\FamilyRankingRepository;
use MagicSunday\Webtrees\Statistic\Repository\LifeSpanRepository;
use MagicSunday\Webtrees\Statistic\Repository\MarriageRepository;
use MagicSunday\Webtrees\Statistic\Repository\ParenthoodRepository;
use MagicSunday\Webtrees\Statistic\Repository\VisibleMarriageRepository;
use MagicSunday\Webtrees\Statistic\Support\Database\DatedEvents;
use MagicSunday\Webtrees\Statistic\Support\Database\LivingIds;
use MagicSunday\Webtrees\Statistic\Support\Database\NonBirthLinks;
use MagicSunday\Webtrees\Statistic\View\WidgetJson;
use PHPUnit\Framework\Attributes\Test;

use function array_column;
use function array_map;

/**
 * End-to-end tests for the Hall-of-Fame record-holder methods across LifeSpan /
 * Marriage / Children / Parenthood repositories. Each test imports
 * `records.ged`, runs one record method, and asserts the deliberate extreme it
 * was designed to surface:
 *
 *   I1 Centenarian (BIRT 1850, DEAT 1960, 110 years) — beats I2
 *       ShortLife (30 years) as oldest deceased.
 *
 *   F1 LongMarriedHusband + LongMarriedWife (MARR 1925, husband
 *       DEAT 1980 = 55 years) — beats F3 ShortMarried (1930
 *       MARR + DIV 06 Apr 1930 = 95 days). Two distinct record
 *       holders: longest AND shortest.
 *
 *   F2 BigDad + BigMom with 6 children — both `largestFamily`
 *       (6 children in one FAM) AND `mostChildrenPerPerson`
 *       (BigDad's only family is F2 with 6 children — beats
 *       I18 PolygamistA who has two FAMS but zero children).
 *
 *   F4 YoungParent + YoungParentWife → EarlyChild (BIRT 1915,
 *       parents born 1900 / 1905), youngest father (15 years).
 *       The mother's age at that birth (10 years) is below
 *       MIN_PLAUSIBLE_AGE, so the youngest-mother record skips
 *       her and names the next mother instead.
 *
 *   I18 PolygamistA has FAMS @F5@ + @F6@ — exercises the
 *       most-spouses record on the Marriage side.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class RecordsIntegrationTest extends AbstractIntegrationTestCase
{
    /**
     * Oldest-deceased picks Centenarian (110 years) over ShortLife (30 years) —
     * confirms descending-delta order.
     */
    #[Test]
    public function oldestDeceasedPicksTheLongestLifespan(): void
    {
        $tree   = $this->importFixtureTree('records.ged');
        $record = (new LifeSpanRepository($tree, $this->statisticsData($tree), new IsoCountryMap(), new DatedEvents($tree), new LivingIds($tree)))->oldestDeceasedRecord();

        self::assertNotNull($record);
        self::assertSame('I1', $record->individual->xref());
        self::assertSame(110, $record->ageYears);

        // Pin forwarding of a populated record to its own JSON serializer,
        // without a second tree import just to exercise the composite payload.
        $report = new TreeRecordsReport(
            $record,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
        );

        self::assertStringStartsWith('{"oldestDeceased":{"xref":"I1","ageYears":110},"oldestLiving":null,', WidgetJson::encode($report));
    }

    /**
     * Oldest-living leaves out an individual whose birth is older than the
     * maximum age of the tree, so a data-entry typo like a 1700 birth on a
     * record without a death cannot steal the slot. The oldest plausible living
     * individual (LB, born 1930) must win over the elder (LA, born 1700, deceased
     * by age) and over the younger living individual (LC, born 1995).
     */
    #[Test]
    public function oldestLivingSkipsImplausibleAgeAndPicksTheOldestPlausible(): void
    {
        $tree   = $this->importFixtureTree('oldest-living-record.ged');
        $record = (new LifeSpanRepository($tree, $this->statisticsData($tree), new IsoCountryMap(), new DatedEvents($tree), new LivingIds($tree)))->oldestLivingRecord();

        self::assertNotNull($record);
        self::assertSame('LB', $record->individual->xref(), 'the 1700 birth exceeds the alive-age cap and is skipped; LB is the oldest plausible living individual');
        self::assertGreaterThan(90, $record->ageYears, 'LB is plausibly old');
        self::assertLessThanOrEqual(120, $record->ageYears, 'and within the alive-age cap');
    }

    /**
     * A living person with a birth date in the future is a typing error and
     * has no age. The ranking and the record must leave that person out, also
     * when the tree has fewer dated living people than the list length.
     */
    #[Test]
    public function oldestLivingLeavesOutAFutureBirth(): void
    {
        $tree       = $this->importFixtureTree('oldest-living-future-birth.ged');
        $repository = new LifeSpanRepository($tree, $this->statisticsData($tree), new IsoCountryMap(), new DatedEvents($tree), new LivingIds($tree));

        $xrefs = array_map(static fn (RankingEntry $entry): string => $entry->xref, $repository->topOldestLiving(10));

        self::assertSame(['LB', 'LC'], $xrefs, 'the person born in the future is no oldest living individual');
    }

    /**
     * In `records.ged` F1 is the longest marriage (55 years) and F3 the shortest
     * (95 days). Each lookup gets its own repository, so neither reads the
     * marriages that the other has collected.
     */
    #[Test]
    public function marriageDurationRecordsPickTheLongestAndShortestSpans(): void
    {
        $tree = $this->importFixtureTree('records.ged');

        $longest = (new MarriageRepository($tree, new DatedEvents($tree), new VisibleMarriageRepository($tree)))->longestMarriageRecord();
        self::assertNotNull($longest);
        self::assertSame('F1', $longest->family->xref());
        self::assertSame(55, $longest->durationYears);

        $shortest = (new MarriageRepository($tree, new DatedEvents($tree), new VisibleMarriageRepository($tree)))->shortestMarriageRecord();
        self::assertNotNull($shortest);
        self::assertSame('F3', $shortest->family->xref());
        self::assertSame(95, $shortest->durationDays);
    }

    /**
     * F2 spans two centuries, which exceeds the plausible marriage duration, and
     * F1 is a valid sixty-year marriage. The implausible pair must be skipped
     * and the next candidate F1 must hold the record, instead of the whole
     * card going empty.
     */
    #[Test]
    public function longestMarriageFallsBackPastAnImplausibleSpan(): void
    {
        $tree   = $this->importFixtureTree('record-implausible-marriage-duration.ged');
        $record = (new MarriageRepository($tree, new DatedEvents($tree), new VisibleMarriageRepository($tree)))->longestMarriageRecord();

        self::assertNotNull($record);
        self::assertSame('F1', $record->family->xref());
        self::assertSame(60, $record->durationYears);
    }

    /**
     * Two families with the identical marriage span (D1 and D9, both 1900-1910)
     * tie on BOTH the longest (years) and shortest (days) record. The in-PHP
     * min/max pick must break the tie on the byte-order-smaller xref D1, not the
     * first-encountered (row-order/engine-dependent) family.
     */
    #[Test]
    public function marriageDurationRecordsBreakTieByLowestXref(): void
    {
        $tree = $this->importFixtureTree('record-tie-marriage-duration.ged');
        $repo = new MarriageRepository($tree, new DatedEvents($tree), new VisibleMarriageRepository($tree));

        $longest = $repo->longestMarriageRecord();
        self::assertNotNull($longest);
        self::assertSame('D1', $longest->family->xref(), 'equal-duration tie resolves to the smaller xref');

        $shortest = $repo->shortestMarriageRecord();
        self::assertNotNull($shortest);
        self::assertSame('D1', $shortest->family->xref(), 'equal-duration tie resolves to the smaller xref');
    }

    /**
     * F2 has six children and holds the largest-family record. Both parents
     * have the same individual total, so the smaller XREF I7 wins the tie.
     */
    #[Test]
    public function familySizeRecordsPickTheLargestFamilyAndTheLowestTiedParent(): void
    {
        $tree = $this->importFixtureTree('records.ged');

        $largest = (new FamilyRankingRepository($tree))->largestFamilyRecord();
        self::assertNotNull($largest);
        self::assertSame('F2', $largest->family->xref());
        self::assertSame(6, $largest->count);

        $mostChildren = (new FamilyRankingRepository($tree))->mostChildrenPerPersonRecord();
        self::assertNotNull($mostChildren);
        self::assertSame('I7', $mostChildren->individual->xref(), 'tie between I7 and I8 resolves to the smaller xref');
        self::assertSame(6, $mostChildren->count);
    }

    /**
     * Youngest father at first child — YoungParent (BIRT 1900) + EarlyChild
     * (BIRT 1915) → 15 years. Sits at the MIN_PLAUSIBLE_AGE boundary (12) so it
     * survives the filter. This record carries the digit-only XREF "915" so the
     * test doubles as a regression for #71: the numeric XREF must round-trip
     * through Registry::make() and back out of xref() as the string "915", not
     * a coerced integer.
     */
    #[Test]
    public function youngestFatherAtFirstChildPicksFifteenYearOldFather(): void
    {
        $tree   = $this->importFixtureTree('records.ged');
        $record = (new ParenthoodRepository($tree, new NonBirthLinks($tree)))->youngestParentAtFirstChildRecord('M');

        self::assertNotNull($record);
        self::assertSame('915', $record->individual->xref());
        self::assertSame(15, $record->ageYears);
    }

    /**
     * Youngest mother at first child. YoungParentWife (BIRT 1905) was 10 years
     * old at EarlyChild's birth (1915), which is below MIN_PLAUSIBLE_AGE (12) and
     * is dropped as a data-entry error. The record therefore names BigMom (I8,
     * BIRT 1905, first child 1925) at 20 years.
     */
    #[Test]
    public function youngestMotherAtFirstChildSkipsTheImplausiblyYoungMother(): void
    {
        $tree   = $this->importFixtureTree('records.ged');
        $record = (new ParenthoodRepository($tree, new NonBirthLinks($tree)))->youngestParentAtFirstChildRecord('F');

        self::assertNotNull($record);
        self::assertSame('I8', $record->individual->xref());
        self::assertSame(20, $record->ageYears);
    }

    /**
     * Oldest father at first child — I7 BigDad (BIRT 1900) + Child1 (BIRT 1925)
     * → 25 years. Beats YoungParent (915) at 15. Mirrors the youngest-father
     * test so both AgePairExtremum branches (Lowest / Highest) carry direct
     * coverage through the ParenthoodRepository pair iterator.
     */
    #[Test]
    public function oldestFatherAtFirstChildPicksTwentyFiveYearOldBigDad(): void
    {
        $tree   = $this->importFixtureTree('records.ged');
        $record = (new ParenthoodRepository($tree, new NonBirthLinks($tree)))->oldestParentAtFirstChildRecord('M');

        self::assertNotNull($record);
        self::assertSame('I7', $record->individual->xref());
        self::assertSame(25, $record->ageYears);
    }

    /**
     * Oldest mother at first child — I8 BigMom (BIRT 1905) + Child1 (BIRT 1925)
     * → 20 years. The only plausible mother in the fixture: I16 YoungParentWife
     * was 10 at EarlyChild's birth which sits below MIN_PLAUSIBLE_AGE (12) and
     * gets filtered out.
     */
    #[Test]
    public function oldestMotherAtFirstChildPicksTwentyYearOldBigMom(): void
    {
        $tree   = $this->importFixtureTree('records.ged');
        $record = (new ParenthoodRepository($tree, new NonBirthLinks($tree)))->oldestParentAtFirstChildRecord('F');

        self::assertNotNull($record);
        self::assertSame('I8', $record->individual->xref());
        self::assertSame(20, $record->ageYears);
    }

    /**
     * Most-spouses picks PolygamistA (I18) with two FAMS.
     */
    #[Test]
    public function mostSpousesPicksThePolygamist(): void
    {
        $tree   = $this->importFixtureTree('records.ged');
        $record = (new MarriageRepository($tree, new DatedEvents($tree), new VisibleMarriageRepository($tree)))->mostSpousesRecord();

        self::assertNotNull($record);
        self::assertSame('I18', $record->individual->xref());
        self::assertSame(2, $record->count);
    }

    /**
     * When two individuals tie on the marriage count (M1 and M3 each have two
     * FAMS), the single most-spouses holder must be the deterministic
     * byte-order-smaller xref M1 — not a row-order/engine-dependent pick. The
     * secondary `orderBy('l_from')` provides it; the xrefs are collation-
     * unambiguous so the assertion holds on both SQLite and MySQL.
     */
    #[Test]
    public function mostSpousesRecordBreaksTieByLowestXref(): void
    {
        $tree   = $this->importFixtureTree('record-tie-spouses-children.ged');
        $record = (new MarriageRepository($tree, new DatedEvents($tree), new VisibleMarriageRepository($tree)))->mostSpousesRecord();

        self::assertNotNull($record);
        self::assertSame('M1', $record->individual->xref());
        self::assertSame(2, $record->count);
    }

    /**
     * When two individuals tie on the aggregated child total (M1 and M3 each
     * have two families of two children = four), the single most-children
     * holder must be the deterministic byte-order-smaller xref M1.
     */
    #[Test]
    public function mostChildrenPerPersonRecordBreaksTieByLowestXref(): void
    {
        $tree   = $this->importFixtureTree('record-tie-spouses-children.ged');
        $record = (new FamilyRankingRepository($tree))->mostChildrenPerPersonRecord();

        self::assertNotNull($record);
        self::assertSame('M1', $record->individual->xref());
        self::assertSame(4, $record->count);
    }

    /**
     * Youngest husband at marriage — F1 I3 (BIRT 1900, MARR 1925 → 25 years)
     * wins over I5 (BIRT 1900, MARR 1930 → 30 years). Pins the youngest-spouse
     * picker through the resolver chain that just replaced the inline
     * Registry+instanceof block.
     */
    #[Test]
    public function youngestHusbandAtMarriagePicksTheTwentyFiveYearOld(): void
    {
        $tree   = $this->importFixtureTree('records.ged');
        $record = (new MarriageRepository($tree, new DatedEvents($tree), new VisibleMarriageRepository($tree)))->youngestSpouseAtMarriageRecord('M');

        self::assertNotNull($record);
        self::assertSame('I3', $record->individual->xref());
        self::assertSame(25, $record->ageYears);
    }

    /**
     * Oldest husband at marriage — F3 I5 (BIRT 1900, MARR 1930 → 30 years)
     * wins. Mirrors the youngest picker so both branches of the shared resolver
     * carry coverage.
     */
    #[Test]
    public function oldestHusbandAtMarriagePicksTheThirtyYearOld(): void
    {
        $tree   = $this->importFixtureTree('records.ged');
        $record = (new MarriageRepository($tree, new DatedEvents($tree), new VisibleMarriageRepository($tree)))->oldestSpouseAtMarriageRecord('M');

        self::assertNotNull($record);
        self::assertSame('I5', $record->individual->xref());
        self::assertSame(30, $record->ageYears);
    }

    /**
     * Youngest wife at marriage — F1 I4 (BIRT 1905, MARR 1925 → 20 years) wins.
     */
    #[Test]
    public function youngestWifeAtMarriagePicksTheTwentyYearOld(): void
    {
        $tree   = $this->importFixtureTree('records.ged');
        $record = (new MarriageRepository($tree, new DatedEvents($tree), new VisibleMarriageRepository($tree)))->youngestSpouseAtMarriageRecord('F');

        self::assertNotNull($record);
        self::assertSame('I4', $record->individual->xref());
        self::assertSame(20, $record->ageYears);
    }

    /**
     * Oldest wife at marriage — F3 I6 (BIRT 1905, MARR 1930 → 25 years) wins.
     */
    #[Test]
    public function oldestWifeAtMarriagePicksTheTwentyFiveYearOld(): void
    {
        $tree   = $this->importFixtureTree('records.ged');
        $record = (new MarriageRepository($tree, new DatedEvents($tree), new VisibleMarriageRepository($tree)))->oldestSpouseAtMarriageRecord('F');

        self::assertNotNull($record);
        self::assertSame('I6', $record->individual->xref());
        self::assertSame(25, $record->ageYears);
    }

    /**
     * Oldest-husband record deduplicates the two-row range encoding of a
     * marriage date. I2's `MARR BET 1920 AND 1960` is stored as two `dates`
     * rows; counting raw rows yields two ages for the one spouse — 20 (lower
     * bound) and 60 (upper bound) — and the spurious 60 would steal the
     * oldest-husband record. Collapsing the marriage to its lower-bound
     * representative per family gives I2 a single age of 20, so the precise
     * I1 (married 1930 at 30) is the genuine oldest.
     */
    #[Test]
    public function oldestHusbandRecordIgnoresRangedMarriageUpperBound(): void
    {
        $tree   = $this->importFixtureTree('spouse-record-ranged-marriage.ged');
        $record = (new MarriageRepository($tree, new DatedEvents($tree), new VisibleMarriageRepository($tree)))->oldestSpouseAtMarriageRecord('M');

        self::assertNotNull($record);
        self::assertSame('I1', $record->individual->xref(), 'The ranged marriage must not invent a 60-year-old husband');
        self::assertSame(30, $record->ageYears);
    }

    /**
     * Youngest-parent record deduplicates the two-row range encoding of the
     * parent's birth. I1's `BIRT BET 1900 AND 1910` is stored as two `dates`
     * rows; grouping the parent on the raw birth julian-day surfaced the parent
     * twice — once per bound — yielding two ages at the 1950 first child (50
     * and 40), and the spurious upper-bound 40 would have made I1 the youngest
     * parent. The precise control father I3 (born 1903, first child 1948 → 45)
     * is the genuine youngest once I1 collapses to its lower-bound age of 50,
     * so both the xref and the age flip relative to the pre-fix result.
     */
    #[Test]
    public function youngestParentRecordIgnoresRangedBirthUpperBound(): void
    {
        $tree   = $this->importFixtureTree('parent-record-ranged-birth.ged');
        $record = (new ParenthoodRepository($tree, new NonBirthLinks($tree)))->youngestParentAtFirstChildRecord('M');

        self::assertNotNull($record);
        self::assertSame('I3', $record->individual->xref(), 'The ranged birth must not invent a younger 40-year-old I1');
        self::assertSame(45, $record->ageYears);
    }

    /**
     * The statistics accessor of core ranks the oldest deceased individuals by
     * one key only, so rows with an equal key arrive in an order that the
     * database engine chooses. This double keeps the core ranking and puts every
     * group of rows with an equal key into the least convenient order,
     * descending by XREF, so a test fails whenever the repository leaves that
     * order to the engine.
     */
    private function statisticsDataWithTiesInReverseXrefOrder(Tree $tree): StatisticsData
    {
        return new readonly class($tree, new UserService()) extends StatisticsData {
            /**
             * @return Collection<int, object{individual: Individual, days: int}>
             */
            public function topTenOldestQuery(string $sex, int $limit): Collection
            {
                return parent::topTenOldestQuery($sex, $limit)
                    ->sort(static fn (object $a, object $b): int => [$b->days, $b->individual->xref()]
                        <=> [$a->days, $a->individual->xref()])
                    ->values();
            }
        };
    }

    /**
     * Living individuals share one birth date. The top list must name them in
     * XREF order, whatever order the database engine returned them in.
     */
    #[Test]
    public function topOldestLivingBreaksTiesByXref(): void
    {
        $tree       = $this->importFixtureTree('oldest-ties.ged');
        $repository = new LifeSpanRepository($tree, $this->statisticsData($tree), new IsoCountryMap(), new DatedEvents($tree), new LivingIds($tree));

        $xrefs = array_map(static fn (RankingEntry $entry): string => $entry->xref, $repository->topOldestLiving(2));

        self::assertSame(['T1', 'T2'], $xrefs, 'equal ages are ordered by XREF and the cut-off keeps the lowest XREFs');
    }

    /**
     * More living individuals share the earliest birth date than the cut-off
     * keeps. The same individual wins regardless of the database row order.
     */
    #[Test]
    public function topOldestLivingKeepsTheLowestXrefsAtTheCutOff(): void
    {
        $tree       = $this->importFixtureTree('oldest-ties-many.ged');
        $repository = new LifeSpanRepository($tree, $this->statisticsData($tree), new IsoCountryMap(), new DatedEvents($tree), new LivingIds($tree));

        $xrefs = array_map(static fn (RankingEntry $entry): string => $entry->xref, $repository->topOldestLiving(1));

        self::assertSame(['T1'], $xrefs);
    }

    /**
     * Digit-only XREFs use byte order during both candidate selection and
     * final ranking. Increasing the limit must not change who ranks first.
     */
    #[Test]
    public function topOldestLivingOrdersDigitOnlyXrefsAtAndAfterTheCutOff(): void
    {
        $tree       = $this->importFixtureTree('oldest-ties-numeric-xrefs.ged');
        $repository = new LifeSpanRepository($tree, $this->statisticsData($tree), new IsoCountryMap(), new DatedEvents($tree), new LivingIds($tree));

        self::assertSame(['10'], array_column($repository->topOldestLiving(1), 'xref'));
        self::assertSame(['10', '11', '12', '9'], array_column($repository->topOldestLiving(4), 'xref'));
        self::assertSame('10', $repository->oldestLivingRecord()?->individual->xref());
    }

    /**
     * Living individuals share the earliest birth date. The record holder is
     * the one with the lowest XREF.
     */
    #[Test]
    public function oldestLivingRecordBreaksTiesByXref(): void
    {
        $tree   = $this->importFixtureTree('oldest-ties.ged');
        $record = (new LifeSpanRepository($tree, $this->statisticsData($tree), new IsoCountryMap(), new DatedEvents($tree), new LivingIds($tree)))->oldestLivingRecord();

        self::assertNotNull($record);
        self::assertSame('T1', $record->individual->xref(), 'equal birth dates are resolved by XREF');
    }

    /**
     * Two lifespans have the same exact span in days, and the one with the higher XREF has one
     * more whole year, because its birth date lies earlier in the calendar year. The shown age
     * decides before the span and the XREF, so the record holder is the person with more whole
     * years.
     */
    #[Test]
    public function oldestDeceasedRecordPrefersMoreWholeYearsOverTheXrefOfAnEqualSpan(): void
    {
        $tree   = $this->importFixtureTree('oldest-deceased-years.ged');
        $record = (new LifeSpanRepository($tree, $this->statisticsData($tree), new IsoCountryMap(), new DatedEvents($tree), new LivingIds($tree)))->oldestDeceasedRecord();

        self::assertNotNull($record);
        self::assertSame('D2', $record->individual->xref(), 'the shown age decides before the XREF');
        self::assertSame(100, $record->ageYears);
    }

    /**
     * Two lifespans have the same whole years and the person with the higher XREF lived one day
     * longer. The exact span decides before the XREF, so the record holder is the person with the
     * longer span.
     */
    #[Test]
    public function oldestDeceasedRecordPrefersTheLongerSpanOverTheXrefOfEqualYears(): void
    {
        $tree   = $this->importFixtureTree('oldest-deceased-span.ged');
        $record = (new LifeSpanRepository($tree, $this->statisticsData($tree), new IsoCountryMap(), new DatedEvents($tree), new LivingIds($tree)))->oldestDeceasedRecord();

        self::assertNotNull($record);
        self::assertSame('D2', $record->individual->xref(), 'the exact span decides before the XREF');
        self::assertSame(49, $record->ageYears);
    }

    /**
     * Deceased individuals have the same birth and death date. The record
     * holder is the one with the lowest XREF.
     */
    #[Test]
    public function oldestDeceasedRecordBreaksTiesByXref(): void
    {
        $tree   = $this->importFixtureTree('oldest-ties.ged');
        $record = (new LifeSpanRepository($tree, $this->statisticsDataWithTiesInReverseXrefOrder($tree), new IsoCountryMap(), new DatedEvents($tree), new LivingIds($tree)))->oldestDeceasedRecord();

        self::assertNotNull($record);
        self::assertSame('D1', $record->individual->xref(), 'equal lifespans are resolved by XREF');
    }
}
