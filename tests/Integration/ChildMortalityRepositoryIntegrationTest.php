<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Integration;

use DateTimeImmutable;
use DomainException;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Tree;
use MagicSunday\Webtrees\Statistic\Model\Metric\ChildMortalitySummary;
use MagicSunday\Webtrees\Statistic\Repository\ChildMortalityRepository;
use MagicSunday\Webtrees\Statistic\Support\Database\LivingIds;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

use function array_column;
use function count;
use function getdate;
use function intdiv;
use function mb_strtoupper;
use function sprintf;
use function str_contains;

/**
 * End-to-end test of {@see ChildMortalityRepository} backed by
 * `child-mortality.ged`:
 *
 *   I1–I3 — 19th century, died < 5 years old
 *   I4–I5 — 19th century, survived past 5
 *   I6–I10 — 20th century, survived past 5
 *   I11 — 16th century, died < 5 (single child — below cohort
 *          threshold, must be dropped from the per-century view)
 *   I12 — birth only, older than the maximum age (excluded)
 *   I13 — death only, no birth (excluded)
 *
 * Expected:
 *   - tree-wide: 11 valid pairs, 4 died (I1+I2+I3 in 19th, I11 in 16th) → 36.4 %
 *   - per-century: 19th 60.0 %, 20th 0.0 %, 16th omitted
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class ChildMortalityRepositoryIntegrationTest extends AbstractIntegrationTestCase
{
    /**
     * The tree-wide summary counts every individual that the rule of
     * {@see ChildMortalityRepository} admits and computes the under-5 percentage
     * across all of them, ignoring per-century cohort suppression.
     */
    #[Test]
    public function summaryAggregatesAcrossAllValidPairs(): void
    {
        $tree   = $this->importFixtureTree('child-mortality.ged');
        $result = self::repository($tree)->summary();

        self::assertNotNull($result);
        self::assertSame(11, $result->total);
        self::assertSame(4, $result->died);
        self::assertSame(36.4, $result->rate);
    }

    /**
     * Per-century breakdown drops cohorts below the minimum threshold (5
     * children) so the line does not spike on a single unlucky family. The
     * 16th-century single death (Klara) must not appear; the 19th and 20th
     * centuries must.
     */
    #[Test]
    public function perCenturyBreakdownSuppressesTinyCohorts(): void
    {
        $tree   = $this->importFixtureTree('child-mortality.ged');
        $result = self::repository($tree)->byBirthCentury();

        $centuries = array_column($result, 'century');
        self::assertNotContains(16, $centuries, '16th-century cohort has 1 child — below threshold, must be dropped');
        self::assertContains(19, $centuries);
        self::assertContains(20, $centuries);
    }

    /**
     * Per-century rates carry the actual numerator + denominator so the view
     * can phrase the tooltip prose ("3 of 5 children died before age 5").
     * Verify the numbers match the fixture inventory.
     */
    #[Test]
    public function perCenturyRatesCarryNumeratorAndDenominator(): void
    {
        $tree   = $this->importFixtureTree('child-mortality.ged');
        $result = self::repository($tree)->byBirthCentury();

        $byCentury = [];

        foreach ($result as $entry) {
            $byCentury[$entry['century']] = $entry;
        }

        $century19 = $byCentury[19] ?? self::fail('Expected a 19th-century breakdown entry');
        self::assertSame(5, $century19['total']);
        self::assertSame(3, $century19['died']);
        self::assertSame(60.0, $century19['rate']);

        $century20 = $byCentury[20] ?? self::fail('Expected a 20th-century breakdown entry');
        self::assertSame(5, $century20['total']);
        self::assertSame(0, $century20['died']);
        self::assertSame(0.0, $century20['rate']);
    }

    /**
     * A date without a day, qualified or not, is stored with `d_day = 0` and the
     * first and the last julian day of its year or month. The under-5 threshold
     * is a day, so a birth without a day is left out. A year-only BIRT 1872 with
     * a DEAT 10 JUN 1875 would otherwise be misread as a death at the age of
     * three. A death without a day stays in the query, because its first and its
     * last possible day can still decide the outcome. A range is stored as two
     * rows and must not count the individual twice.
     *
     * The dedicated fixture `child-mortality-edge-cases.ged` carries:
     *
     * * I1-I5: 19th-century full-date control — three under-5
     *   (1850→1852, 1855→1858, 1860→1863) and two long-lived
     *   (1865→1892, 1870→1955) → 5 pairs, 3 died, 60 %;
     * * I6, I7 and I9: 19th-century births without a day → left out;
     * * I8: born in April 1885, died ABT 1888, so before the fifth
     *   birthday on every day of that year → an early death;
     * * I10: born on 15 JAN 1875, died FROM 1880 TO 1881, a range that starts
     *   some days before the fifth birthday → left out;
     * * I11-I15: 20th-century full-date control — 5 long-lived
     *   individuals, none under 5 → 0 % rate;
     * * I16: 16th-century full-date singleton — under-5 death, but
     *   below the `MIN_COHORT_SIZE = 5` floor → dropped from the
     *   per-century breakdown, still in the tree-wide summary.
     *
     * Tree-wide summary: 6 + 5 + 1 = 12 individuals, 4 + 0 + 1 = 5 died, 41.7 %.
     * Without the filter the births without a day would add phantom ages counted
     * from the first of January.
     */
    #[Test]
    public function summaryLeavesOutBirthsWithoutADayAndUndecidedDeaths(): void
    {
        $tree   = $this->importFixtureTree('child-mortality-edge-cases.ged');
        $result = self::repository($tree)->summary();

        self::assertNotNull($result);
        self::assertSame(12, $result->total, '6 (19th) + 5 (20th control) + 1 (16th singleton)');
        self::assertSame(5, $result->died, '4 (19th under-5) + 0 (20th survived) + 1 (16th under-5)');
        self::assertSame(41.7, $result->rate);
    }

    /**
     * A person counts when all days of the death lie on the same side of the fifth
     * birthday, unless the whole date lies before the birth. Before and after leave
     * one side of the date open. The birth is 1 MAR 1850, so the fifth birthday is
     * 1 MAR 1855.
     *
     * @param list<string>         $deaths   The `DATE` values of the death facts
     * @param array{int, int}|null $expected The people counted and the early deaths, null when nobody counts
     */
    #[Test]
    #[DataProvider('deathDates')]
    public function aDeathCountsWhenItsSideOfTheFifthBirthdayIsCertain(array $deaths, ?array $expected): void
    {
        $record = "0 @I1@ INDI\n1 BIRT\n2 DATE 1 MAR 1850\n";

        foreach ($deaths as $death) {
            $record .= "1 DEAT\n2 DATE {$death}\n";
        }

        $tree    = $this->importGedcomTree('child-mortality-death', "0 HEAD\n1 CHAR UTF-8\n" . $record . "0 TRLR\n");
        $summary = self::repository($tree)->summary();

        self::assertSame(
            $expected,
            $summary instanceof ChildMortalitySummary ? [$summary->total, $summary->died] : null,
        );
    }

    /**
     * @return array<string, array{list<string>, array{int, int}|null}>
     */
    public static function deathDates(): array
    {
        return [
            'year long after the birthday'                => [['1910'], [1, 0]],
            'year before the birthday'                    => [['1852'], [1, 1]],
            'year of the birthday'                        => [['1855'], null],
            'month that starts on the birthday'           => [['MAR 1855'], [1, 0]],
            'month that ends the day before the birthday' => [['FEB 1855'], [1, 1]],
            'year of the birth, which starts before it'   => [['1850'], [1, 1]],
            'month before the birth'                      => [['FEB 1850'], null],
            'range that starts before the birth'          => [['BET 1840 AND 1852'], [1, 1]],
            'range that ends on the day of the birth'     => [['BET 1840 AND 1 MAR 1850'], [1, 1]],
            'range that ends before the birth'            => [['BET 1840 AND 1849'], null],
            'range across the birthday'                   => [['BET 1851 AND 1910'], null],
            'range of days across the birthday'           => [['BET 5 MAY 1851 AND 5 MAY 1870'], null],
            'range that ends on the birthday'             => [['BET 1851 AND 1 MAR 1855'], null],
            'range before the birthday'                   => [['BET 5 MAY 1851 AND 5 JUN 1851'], [1, 1]],
            'range after the birthday'                    => [['FROM 1860 TO 1870'], [1, 0]],
            'before a year after the birthday'            => [['BEF 1910'], null],
            'before the year of the birthday'             => [['BEF 1855'], [1, 1]],
            'before the day of the birth'                 => [['BEF 1 MAR 1850'], null],
            'before the day after the birth'              => [['BEF 2 MAR 1850'], [1, 1]],
            'after a day before the birthday'             => [['AFT 5 MAY 1851'], null],
            'after the day before the birthday'           => [['AFT 28 FEB 1855'], [1, 0]],
            'after the year of the birthday'              => [['AFT 1855'], [1, 0]],
            'up to the day before the birthday'           => [['TO 28 FEB 1855'], [1, 1]],
            'up to the birthday'                          => [['TO 1 MAR 1855'], null],
            'up to the year of the birthday'              => [['TO 1855'], null],
            'from the birthday on'                        => [['FROM 1 MAR 1855'], [1, 0]],
            'from the day before the birthday on'         => [['FROM 28 FEB 1855'], null],
            'from the year of the birthday on'            => [['FROM 1855'], null],
            'about a year after the birthday'             => [['ABT 1910'], [1, 0]],
            'open date beside a certain one'              => [['1852', 'BEF 1910'], null],
            'open date beside one on the same side'       => [['1910', 'AFT 1855'], [1, 0]],
            'open date beside a date without a day index' => [['AFT 1855', '(unknown)'], [1, 0]],
            'open date after a certain one'               => [['1910', 'BEF 1852'], null],
            'period before the birthday'                  => [['FROM 1851 TO 1852'], [1, 1]],
            'period written backward'                     => [['FROM 1910 TO 1852'], null],
            'dates on the same side of the birthday'      => [['1910', '3 MAY 1911'], [1, 0]],
            'dates on both sides of the birthday'         => [['1852', '1910'], null],
        ];
    }

    /**
     * An open date of another event says nothing about the death.
     */
    #[Test]
    public function anOpenDateOfAnotherEventDecidesNothing(): void
    {
        $tree = $this->importGedcomTree(
            'child-mortality-other-event',
            "0 HEAD\n1 CHAR UTF-8\n"
                . "0 @I1@ INDI\n1 BIRT\n2 DATE 1 MAR 1850\n1 OCCU Smith\n2 DATE AFT 1880\n1 DEAT Y\n"
                . "0 @I2@ INDI\n1 BIRT\n2 DATE 1 MAR 1850\n1 OCCU Smith\n2 DATE BEF 1880\n1 DEAT\n2 DATE 1852\n"
                . "0 TRLR\n",
        );
        $summary = self::repository($tree)->summary();

        self::assertSame([1, 1], [$summary?->total, $summary?->died]);
    }

    /**
     * A birth that names a month without a day stays out, although the side of the
     * fifth birthday is certain for the death.
     */
    #[Test]
    public function aBirthWithoutADayStaysOut(): void
    {
        $tree = $this->importGedcomTree(
            'child-mortality-birth-month',
            "0 HEAD\n1 CHAR UTF-8\n0 @I1@ INDI\n1 BIRT\n2 DATE MAR 1850\n1 DEAT\n2 DATE 1910\n0 TRLR\n",
        );

        self::assertNotInstanceOf(ChildMortalitySummary::class, self::repository($tree)->summary());
    }

    /**
     * A birth given as a range counts with the bound that names a day, although
     * the other bound starts earlier.
     */
    #[Test]
    public function aBirthRangeCountsWithTheBoundThatNamesADay(): void
    {
        $tree = $this->importGedcomTree(
            'child-mortality-birth-range',
            "0 HEAD\n1 CHAR UTF-8\n0 @I1@ INDI\n1 BIRT\n2 DATE BET FEB 1850 AND 1 MAR 1850\n"
                . "1 DEAT\n2 DATE 28 FEB 1855\n0 TRLR\n",
        );

        self::assertSame(1, self::repository($tree)->summary()?->died);
    }

    /**
     * Nobody born in the last five years counts, neither the living child nor the
     * one that died, and both count from the day of the fifth birthday on.
     */
    #[Test]
    public function birthsOfTheLastFiveYearsStayOut(): void
    {
        foreach ([1826 => [2, 1], 1825 => null] as $ageInDays => $expected) {
            $birth   = "1 BIRT\n2 DATE " . self::gedcomDate(-$ageInDays) . "\n";
            $summary = self::repository($this->importGedcomTree(
                'child-mortality-recent-' . $ageInDays,
                "0 HEAD\n1 CHAR UTF-8\n0 @I1@ INDI\n" . $birth
                    . "0 @I2@ INDI\n" . $birth . "1 DEAT\n2 DATE " . self::gedcomDate(1 - $ageInDays) . "\n0 TRLR\n",
            ))->summary();

            self::assertSame(
                $expected,
                $summary instanceof ChildMortalitySummary ? [$summary->total, $summary->died] : null,
            );
        }
    }

    /**
     * A day-precise `BET 5 JAN 1900 AND 20 JAN 1900` birth is stored as two rows
     * that both name a day, so the full-date filter keeps both. The query joins
     * only the row with the earliest day, so the child counts once. The fixture
     * pairs that child (died at three) with a precise survivor, so the summary
     * must read two individuals, one death, 50 %.
     */
    #[Test]
    public function summaryCollapsesDayPreciseRangedBirthPerIndividual(): void
    {
        $tree   = $this->importFixtureTree('child-mortality-day-range-dedup.ged');
        $result = self::repository($tree)->summary();

        self::assertNotNull($result);
        self::assertSame(2, $result->total, 'Two individuals — the ranged birth counts once');
        self::assertSame(1, $result->died, 'One under-five death, not two');
        self::assertSame(50.0, $result->rate);
    }

    /**
     * The per-century breakdown leaves people out before the cohort-size gate, so
     * the 19th century holds the five controls and the one death whose year lies
     * before the fifth birthday. The 16th century stays below the
     * `MIN_COHORT_SIZE = 5` floor and is dropped from the breakdown.
     */
    #[Test]
    public function perCenturyBreakdownLeavesPeopleOutBeforeTheCohortGate(): void
    {
        $tree   = $this->importFixtureTree('child-mortality-edge-cases.ged');
        $result = self::repository($tree)->byBirthCentury();

        $byCentury = [];

        foreach ($result as $entry) {
            $byCentury[$entry['century']] = $entry;
        }

        self::assertArrayNotHasKey(16, $byCentury, '16th-century singleton stays below MIN_COHORT_SIZE');

        $century19 = $byCentury[19] ?? self::fail('Expected a 19th-century breakdown entry');
        self::assertSame(6, $century19['total'], 'The controls and the death in a year before the fifth birthday');
        self::assertSame(4, $century19['died']);
        self::assertSame(66.7, $century19['rate']);

        $century20 = $byCentury[20] ?? self::fail('Expected a 20th-century breakdown entry');
        self::assertSame(5, $century20['total']);
        self::assertSame(0, $century20['died']);
        self::assertSame(0.0, $century20['rate']);
    }

    /**
     * Five children are born in the century, but two of them die in the year of
     * the fifth birthday. The three that count are too few for the breakdown.
     */
    #[Test]
    public function aCenturyThatFallsBelowTheFloorByUndecidedDeathsStaysOut(): void
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach (['1852', '1852', '1910', '1855', '1855'] as $index => $death) {
            $gedcom .= "0 @I{$index}@ INDI\n1 BIRT\n2 DATE 1 MAR 1850\n1 DEAT\n2 DATE {$death}\n";
        }

        $repository = self::repository($this->importGedcomTree('child-mortality-floor', $gedcom . "0 TRLR\n"));

        self::assertSame(3, $repository->summary()?->total);
        self::assertSame([], $repository->byBirthCentury());
    }

    /**
     * Boundary of the under-5 day threshold. The 1826th day after the birth stands
     * for the fifth birthday, as the info text says. A child who lived 1825 days
     * (1 Jan 1850 → 31 Dec 1854) counts as under-5. A child who lived 1826 days
     * (1 Jan 1860 → 31 Dec 1864) counts as a survivor, although the calendar
     * birthday is the next day. A threshold of 1825 days would miss the first one.
     */
    #[Test]
    public function countsTheLastDayBeforeTheFifthBirthdayAsUnderFive(): void
    {
        $tree   = $this->importFixtureTree('child-mortality-boundary.ged');
        $result = self::repository($tree)->summary();

        self::assertNotNull($result);
        self::assertSame(2, $result->total);
        self::assertSame(1, $result->died, 'The 1825-day child is under five, the 1826-day child counts as five');
        self::assertSame(50.0, $result->rate);
    }

    /**
     * The reported-bug class for the cohort cards (issue #135): a child whose
     * birth is written in the French Republican calendar (An XII = 1803) must
     * land in the 19th-century cohort instead of being excluded as the module
     * did before. child-mortality-non-gregorian.ged seeds five An-XII births —
     * three dead before five, two survivors with Gregorian death dates — so the
     * cohort proves both the Gregorian-century conversion AND that the
     * under-five julian-day span is correct across a French birth and a
     * Gregorian death. Under the old Gregorian/Julian-only filter the whole
     * cohort was dropped, so `$byCentury[19]` would not exist at all.
     */
    #[Test]
    public function byBirthCenturyConvertsNonGregorianBirthsToTheirGregorianCentury(): void
    {
        $tree   = $this->importFixtureTree('child-mortality-non-gregorian.ged');
        $result = self::repository($tree)->byBirthCentury();

        $byCentury = [];

        foreach ($result as $entry) {
            $byCentury[$entry['century']] = $entry;
        }

        self::assertArrayHasKey(19, $byCentury, 'French Republican An XII births form a 19th-century cohort.');
        self::assertArrayNotHasKey(1, $byCentury, 'The native An-XII year (12) is not read as the 1st century.');
        self::assertSame(5, $byCentury[19]['total']);
        self::assertSame(3, $byCentury[19]['died']);
        self::assertSame(60.0, $byCentury[19]['rate']);
    }

    /**
     * Coherence across calendars on the BirthDeathPairs seam (issue #135 audit):
     * an individual carrying TWO BIRT facts in different calendars at DISTINCT
     * julian days must be bucketed by its representative (lower-julian-day)
     * birth. child-mortality-multi-calendar.ged gives five individuals each an
     * earlier Hebrew birth (`1 TSH 5560` = 1799, 18th century) and a later
     * Gregorian birth (`1 JAN 1801`, 19th century). The representative is the
     * Hebrew one, so the cohort is the 18th century — the former independent-MIN
     * read `MIN(d_type) = @#DGREGORIAN@` with `MIN(d_year) = 1801` and
     * mis-bucketed them into the 19th. This pins the `BirthDeathPairsQuery`
     * representative-birth join-back; removing it would turn the cohort 19th.
     */
    #[Test]
    public function byBirthCenturyBucketsAMultiCalendarBirthByItsRepresentativeRow(): void
    {
        $tree   = $this->importFixtureTree('child-mortality-multi-calendar.ged');
        $result = self::repository($tree)->byBirthCentury();

        $byCentury = [];

        foreach ($result as $entry) {
            $byCentury[$entry['century']] = $entry;
        }

        self::assertArrayHasKey(18, $byCentury, 'The earlier Hebrew (1799) birth is the representative, so the cohort is the 18th century.');
        self::assertArrayNotHasKey(19, $byCentury, 'The later Gregorian (1801) birth must not drive the cohort.');
        self::assertSame(5, $byCentury[18]['total']);
        self::assertSame(3, $byCentury[18]['died']);
        self::assertSame(60.0, $byCentury[18]['rate']);
    }

    /**
     * A stored date can name a calendar that the host rejects. It decides nothing
     * then, and the other people still count.
     */
    #[Test]
    public function aDateThatTheHostCannotReadDoesNotStopTheCount(): void
    {
        $tree = $this->importGedcomTree(
            'child-mortality-unknown-calendar',
            "0 HEAD\n1 CHAR UTF-8\n"
                . "0 @I1@ INDI\n1 NAME A /Unreadable/\n1 BIRT\n2 DATE 1 MAR 1850\n"
                . "1 DEAT\n2 DATE AFT @#DJULIANJULIAN@ 1850\n2 DATE UNKNOWN\n"
                . "0 @I2@ INDI\n1 NAME B /Counted/\n1 BIRT\n2 DATE 1 MAR 1850\n1 DEAT\n2 DATE AFT 1910\n"
                . "0 TRLR\n",
        );

        try {
            $summary = self::repository($tree)->summary();
        } catch (DomainException $exception) {
            self::fail($exception->getMessage());
        }

        self::assertNotNull($summary);
        self::assertSame(1, $summary->total);
        self::assertSame(0, $summary->died);
    }

    /**
     * The summary and the per-century breakdown share every read, so the second
     * card after the first costs no query and both cards give on a shared
     * repository what they give on a repository of their own.
     */
    #[Test]
    public function theTwoCardsReadThePeopleOnlyOnce(): void
    {
        $tree       = $this->importFixtureTree('child-mortality.ged');
        $repository = self::repository($tree);

        // A tree without a setting of its own looks the settings up on every read.
        $tree->setPreference('MAX_ALIVE_AGE', '100');

        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();

        $summary      = $repository->summary();
        $afterSummary = count(DB::connection()->getQueryLog());

        $centuries      = $repository->byBirthCentury();
        $afterCenturies = count(DB::connection()->getQueryLog());

        DB::connection()->disableQueryLog();

        // The living individuals, the birth and death pairs, the open deaths.
        self::assertSame(3, $afterSummary);
        self::assertSame($afterSummary, $afterCenturies);
        self::assertEquals(self::repository($tree)->summary(), $summary);
        self::assertSame(self::repository($tree)->byBirthCentury(), $centuries);
    }

    /**
     * A birth dated 19 DEC 1900 in the Julian and 1 JAN 1901 in the Gregorian
     * calendar names one day, so the cohort is the one of the Gregorian year.
     */
    #[Test]
    public function byBirthCenturyReadsADualCalendarBirthFromTheGregorianDate(): void
    {
        $people = '';

        for ($number = 1; $number <= 5; ++$number) {
            $people .= '0 @I' . $number . "@ INDI\n1 NAME A /T/\n1 SEX M\n"
                . self::eventInBothCalendars('BIRT', 1901, true)
                . "1 DEAT\n2 DATE 2 JAN 1901\n";
        }

        $tree = $this->importGedcomTree('dual-calendar-birth', "0 HEAD\n1 CHAR UTF-8\n" . $people . "0 TRLR\n");

        $centuries = array_column(self::repository($tree)->byBirthCentury(), 'century');

        self::assertSame([20], $centuries);
    }

    /**
     * A century needs five children. One with four is left out.
     */
    #[Test]
    public function byBirthCenturyLeavesOutACenturyOneChildBelowTheFloor(): void
    {
        $people = '';

        foreach ([1750 => 4, 1850 => 5] as $year => $children) {
            for ($number = 1; $number <= $children; ++$number) {
                $people .= "0 @I{$year}{$number}@ INDI\n1 BIRT\n2 DATE 1 MAR {$year}\n1 DEAT\n2 DATE 2 MAR {$year}\n";
            }
        }

        $tree = $this->importGedcomTree('child-mortality-floor', "0 HEAD\n1 CHAR UTF-8\n" . $people . "0 TRLR\n");

        self::assertSame(
            [19],
            array_column(self::repository($tree)->byBirthCentury(), 'century'),
        );
    }

    /**
     * Living people aged five or more have survived, so they enter the count of
     * their century. Without them the running century would consist of its early
     * deaths alone, here one of one, and fall below the cohort floor. A living
     * child under five and a person with an undated death stay out and do not end
     * the count of the people read after them.
     */
    #[Test]
    public function livingPeopleAgedFiveOrMoreCountAsSurvivorsOfTheirCentury(): void
    {
        $year   = getdate()['year'] - 6;
        $people = "0 @I1@ INDI\n1 BIRT\n2 DATE 1 MAR {$year}\n1 DEAT\n2 DATE 2 MAR {$year}\n";

        // One XREF is made of digits only, which PHP stores as an integer key.
        foreach (['I2', 'I3', 'I4', '905'] as $xref) {
            $people .= "0 @{$xref}@ INDI\n1 BIRT\n2 DATE 1 MAR {$year}\n";
        }

        $people .= "0 @C1@ INDI\n1 BIRT\n2 DATE " . self::gedcomDate(-400) . "\n"
            . "0 @D1@ INDI\n1 BIRT\n2 DATE 1 MAR {$year}\n1 DEAT Y\n";

        $tree       = $this->importGedcomTree('child-mortality-living', "0 HEAD\n1 CHAR UTF-8\n" . $people . "0 TRLR\n");
        $repository = self::repository($tree);
        $summary    = $repository->summary();
        $century    = intdiv($year - 1, 100) + 1;

        self::assertNotNull($summary);
        self::assertSame([5, 1, 20.0], [$summary->total, $summary->died, $summary->rate]);
        self::assertSame(
            [['century' => $century, 'total' => 5, 'died' => 1, 'rate' => 20.0]],
            $repository->byBirthCentury(),
        );
    }

    /**
     * Whoever does not count stays out: a person with a death or a burial without
     * a date, a person without a recorded death whose birth is older than the
     * maximum age of the tree, and a living person whose birth names no day or
     * lies in the future.
     */
    #[Test]
    public function peopleWhoDoNotCountStayOut(): void
    {
        $year    = getdate()['year'];
        $future  = self::gedcomDate(3000);
        $adult   = $year - 40;
        $ancient = $year - 200;

        $tree = $this->importGedcomTree(
            'child-mortality-unknown',
            "0 HEAD\n1 CHAR UTF-8\n"
                . "0 @I1@ INDI\n1 BIRT\n2 DATE 1 MAR {$adult}\n1 DEAT Y\n"
                . "0 @I2@ INDI\n1 BIRT\n2 DATE 1 MAR {$adult}\n1 BURI\n"
                . "0 @I3@ INDI\n1 BIRT\n2 DATE 1 MAR {$ancient}\n"
                . "0 @I4@ INDI\n1 BIRT\n2 DATE {$adult}\n"
                . "0 @I5@ INDI\n1 BIRT\n2 DATE {$future}\n"
                . "0 TRLR\n",
        );

        self::assertNull(self::repository($tree)->summary());
    }

    /**
     * A death before the birth is a recording error. It is neither an early
     * death nor a survival.
     */
    #[Test]
    public function aDeathBeforeTheBirthStaysOut(): void
    {
        $tree = $this->importGedcomTree(
            'child-mortality-reversed',
            "0 HEAD\n1 CHAR UTF-8\n"
                . "0 @I1@ INDI\n1 BIRT\n2 DATE 2 MAR 1850\n1 DEAT\n2 DATE 1 MAR 1850\n"
                . "0 @I2@ INDI\n1 BIRT\n2 DATE 1 MAR 1850\n1 DEAT\n2 DATE 1 MAR 1850\n"
                . "0 TRLR\n",
        );

        self::assertSame(1, self::repository($tree)->summary()?->total);
    }

    /**
     * A day-precise birth range and a birth given in two calendars are stored
     * as two rows. Each living person still counts once, and a range counts with
     * its earliest day. The first range starts more than five years back and ends
     * less than five years back, the second one ends more than five years back.
     */
    #[Test]
    public function aLivingPersonWithTwoBirthRowsCountsOnce(): void
    {
        $year = getdate()['year'] - 40;
        $tree = $this->importGedcomTree(
            'child-mortality-living-range',
            "0 HEAD\n1 CHAR UTF-8\n"
                . "0 @I1@ INDI\n1 BIRT\n2 DATE BET " . self::gedcomDate(-1830) . ' AND ' . self::gedcomDate(-1820) . "\n"
                . "0 @I2@ INDI\n1 BIRT\n2 DATE BET " . self::gedcomDate(-1840) . ' AND ' . self::gedcomDate(-1830) . "\n"
                . "0 @I3@ INDI\n" . self::eventInBothCalendars('BIRT', $year, true)
                . "0 TRLR\n",
        );

        self::assertSame(3, self::repository($tree)->summary()?->total);
    }

    /**
     * The card names the century with the highest rate, whether it comes before
     * or after the other one. Neither the number of births nor the number of early
     * deaths decides, so the highest rate can belong to the smaller or to the larger
     * century.
     *
     * @param array<int, array{int, int}> $cohorts The births and the early deaths, by birth year
     * @param string                      $century The century that the card names
     * @param string                      $share   The early deaths of that century among its births
     */
    #[Test]
    #[TestWith([[1750 => [5, 2], 1850 => [10, 3]], '18th cent.', '2 of 5'], 'the earlier century')]
    #[TestWith([[1750 => [10, 3], 1850 => [5, 2]], '19th cent.', '2 of 5'], 'the later century')]
    #[TestWith([[1750 => [5, 1], 1850 => [20, 8]], '19th cent.', '8 of 20'], 'the larger century')]
    public function thePeakCardNamesTheCenturyWithTheHighestRate(
        array $cohorts,
        string $century,
        string $share,
    ): void {
        $people = '';

        foreach ($cohorts as $year => [$births, $earlyDeaths]) {
            for ($number = 1; $number <= $births; ++$number) {
                $deathYear = $year + ($number <= $earlyDeaths ? 1 : 50);
                $people .= "0 @I{$year}{$number}@ INDI\n1 BIRT\n2 DATE 1 MAR {$year}\n1 DEAT\n2 DATE 1 MAR {$deathYear}\n";
            }
        }

        $tree = $this->importGedcomTree('child-mortality-highest', "0 HEAD\n1 CHAR UTF-8\n" . $people . "0 TRLR\n");

        $tab = $this->renderStatisticTab($tree, 'life-span');

        self::assertStringContainsString('Child mortality ' . $century, $tab);
        self::assertStringContainsString($share . ' children died before age 5: the darkest cohort in the tree.', $tab);
    }

    /**
     * A tree whose children all survived has no peak century. The card must not
     * call a century without a single child death the darkest one, and such a
     * century does not hide a later one with a child death.
     *
     * @param bool $hasDeath Whether one more child died early
     */
    #[Test]
    #[TestWith([false], 'nobody died early')]
    #[TestWith([true], 'one child died early')]
    public function thePeakCardNamesACenturyOnlyWithAChildDeath(bool $hasDeath): void
    {
        $year   = getdate()['year'] - 40;
        $people = '';

        for ($number = 1; $number <= 5; ++$number) {
            $people .= "0 @I{$number}@ INDI\n1 BIRT\n2 DATE 1 MAR {$year}\n"
                . "0 @E{$number}@ INDI\n1 BIRT\n2 DATE 1 MAR 1750\n1 DEAT\n2 DATE 1 MAR 1800\n";
        }

        if ($hasDeath) {
            $people .= "0 @I6@ INDI\n1 BIRT\n2 DATE 1 MAR {$year}\n1 DEAT\n2 DATE 2 MAR {$year}\n";
        }

        $tree = $this->importGedcomTree('child-mortality-peak', "0 HEAD\n1 CHAR UTF-8\n" . $people . "0 TRLR\n");

        self::assertSame(
            $hasDeath,
            str_contains($this->renderStatisticTab($tree, 'life-span'), 'the darkest cohort in the tree'),
        );
    }

    /**
     * The repository with a reader of the living individuals of its own.
     *
     * @param Tree $tree The tree the statistics are computed for
     */
    private static function repository(Tree $tree): ChildMortalityRepository
    {
        return new ChildMortalityRepository($tree, new LivingIds($tree));
    }

    /**
     * The exact Gregorian GEDCOM date of a day counted from today.
     *
     * @param int $offset The number of days after today, negative for the past
     */
    private static function gedcomDate(int $offset): string
    {
        return mb_strtoupper((new DateTimeImmutable(sprintf('%+d days', $offset)))->format('j M Y'), 'UTF-8');
    }
}
