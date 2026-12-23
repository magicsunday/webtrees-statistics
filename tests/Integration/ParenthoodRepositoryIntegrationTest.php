<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Integration;

use MagicSunday\Webtrees\Statistic\Repository\ParenthoodRepository;
use MagicSunday\Webtrees\Statistic\Support\Database\NonBirthLinks;
use MagicSunday\Webtrees\Statistic\Support\Locale\DecadeName;
use MagicSunday\Webtrees\Statistic\Test\Support\Narrowing\PayloadNarrowing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

use function array_key_exists;
use function array_sum;
use function count;
use function implode;

/**
 * End-to-end test of {@see ParenthoodRepository} against curated fixtures:
 *
 * `age-at-first-child.ged` (histogram + sub-threshold sanity):
 *   F1: Anton (BIRT 1880) + Berta (BIRT 1885) → Carl (BIRT 1903)
 *       - father age 23 → bucket 20–24
 *       - mother age 18 → bucket 15–19
 *   F2: Emil (BIRT 1860) + Frieda (BIRT 1870) → Greta (BIRT 1907)
 *       - father age 47 → bucket 45–49
 *       - mother age 37 → bucket 35–39
 *   F3: Hans + Ilse, no children → excluded from both distributions
 *
 * `age-at-first-child-by-decade.ged` (per-decade aggregate happy path):
 *   - 5 families with children born 1900–1905 (cohort meets the floor)
 *   - 5 families with children born 1911–1915 (cohort meets the floor)
 *   - 2 families with children born 1923–1925 (cohort dropped)
 *
 * `age-at-first-child-pedigree.ged` (only birth links count):
 *   - adopted and foster children beside birth children
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class ParenthoodRepositoryIntegrationTest extends AbstractIntegrationTestCase
{
    /**
     * Fathers' distribution picks up Anton (23 years → 20–24 bucket) and Emil
     * (47 years → 45–49 bucket). The childless family contributes nothing.
     */
    #[Test]
    public function fathersDistributionMatchesFixture(): void
    {
        $tree   = $this->importFixtureTree('age-at-first-child.ged');
        $result = (new ParenthoodRepository($tree, new NonBirthLinks($tree)))->ageAtFirstChildDistribution('M');

        PayloadNarrowing::assertValueAt(1, $result, '20–24');
        PayloadNarrowing::assertValueAt(1, $result, '45–49');
        self::assertSame(0, $result['15–19'] ?? 0, 'No father in the 15–19 bucket');
        self::assertSame(0, $result['35–39'] ?? 0, 'No father in the 35–39 bucket');
    }

    /**
     * Mothers' distribution picks up Berta (18 years → 15–19 bucket) and Frieda
     * (37 years → 35–39 bucket). The childless family contributes nothing.
     */
    #[Test]
    public function mothersDistributionMatchesFixture(): void
    {
        $tree   = $this->importFixtureTree('age-at-first-child.ged');
        $result = (new ParenthoodRepository($tree, new NonBirthLinks($tree)))->ageAtFirstChildDistribution('F');

        PayloadNarrowing::assertValueAt(1, $result, '15–19');
        PayloadNarrowing::assertValueAt(1, $result, '35–39');
        self::assertSame(0, $result['20–24'] ?? 0, 'No mother in the 20–24 bucket');
        self::assertSame(0, $result['45–49'] ?? 0, 'No mother in the 45–49 bucket');
    }

    /**
     * The family with no children must NOT contribute to either sex's
     * distribution — there is no age to compute without a dated child. Total
     * count across all buckets sums to exactly the families that had a dated
     * child.
     */
    #[Test]
    public function childlessFamiliesAreExcluded(): void
    {
        $tree    = $this->importFixtureTree('age-at-first-child.ged');
        $fathers = (new ParenthoodRepository($tree, new NonBirthLinks($tree)))->ageAtFirstChildDistribution('M');
        $mothers = (new ParenthoodRepository($tree, new NonBirthLinks($tree)))->ageAtFirstChildDistribution('F');

        self::assertSame(2, array_sum($fathers), 'Two fathers contributed; the childless father is excluded');
        self::assertSame(2, array_sum($mothers), 'Two mothers contributed; the childless mother is excluded');
    }

    /**
     * The 2-family age-at-first-child fixture is below the per- decade cohort
     * floor (5) on every cohort, so the mean-by- decade aggregate must
     * short-circuit to an empty payload — no categories, no series. Locks the
     * sub-threshold drop so single-couple trees don't render a statistically
     * meaningless 1-point trend line.
     */
    #[Test]
    public function meanByDecadeIsEmptyWhenEveryCohortIsBelowThreshold(): void
    {
        $tree   = $this->importFixtureTree('age-at-first-child.ged');
        $result = (new ParenthoodRepository($tree, new NonBirthLinks($tree)))->ageAtFirstChildMeanByDecade();

        self::assertSame([], $result->categories);
        self::assertSame([], $result->series);
    }

    /**
     * The by-decade fixture carries qualifying families in the 1900s and the
     * 1910s and sub-threshold families in the 1920s. The 1920s lie past the
     * last decade that reaches the cohort floor, so the X-axis ends at the
     * 1910s and runs chronologically by decade-start year. Both series stay
     * in lockstep so the chart-lib LineChart can render them on a shared X
     * axis. The series names are asserted literally so a future label refactor
     * that swaps the order trips this test instead of the silent assertion
     * downstream.
     */
    #[Test]
    public function meanByDecadeEndsTheAxisAtTheLastDecadeThatMeetsTheCohortFloor(): void
    {
        $tree   = $this->importFixtureTree('age-at-first-child-by-decade.ged');
        $result = (new ParenthoodRepository($tree, new NonBirthLinks($tree)))->ageAtFirstChildMeanByDecade();

        self::assertSame(['1900s', '1910s'], $result->categories, '1900s precedes 1910s, 1920s dropped');
        self::assertCount(2, $result->series, 'Exactly one series per parent sex');

        $fathers = $result->series[0];
        $mothers = $result->series[1];

        self::assertSame('Fathers', $fathers->name, 'First series is the fathers line');
        self::assertSame('Mothers', $mothers->name, 'Second series is the mothers line');

        self::assertCount(count($result->categories), $fathers->values, 'Fathers series has one value per category');
        self::assertCount(count($result->categories), $mothers->values, 'Mothers series has one value per category');
        self::assertCount(count($result->categories), $fathers->tooltips, 'Fathers tooltips parallel the values');
        self::assertCount(count($result->categories), $mothers->tooltips, 'Mothers tooltips parallel the values');

        // Lock the happy-path tooltip body so a regression to the empty
        // string or the wrong msgid surfaces here instead of silently
        // shipping a blank hover.
        self::assertStringContainsString('years', $fathers->tooltips[0]);
        self::assertStringContainsString('n = 5', $fathers->tooltips[0]);
    }

    /**
     * Children-by-birth-decade bucketing: the fixture's first cohort (children
     * born 1900–1905) anchors families whose fathers were born in the
     * 1870s/1880s and mothers in the 1880s. The parental-decade is irrelevant.
     * The 1900s bucket therefore holds the five 1900-birth-year families and
     * lands the fathers' mean at 26.6 years ((23+25+24+29+32)/5) and the
     * mothers' at 20.8 ((21+20+21+22+20)/5). The 1910s bucket is pinned too so
     * a cursor-tracking bug between decades cannot pass with only the first
     * index green. Locks the "decade = child's BIRT" contract the issue
     * specifies and guards against an accidental "decade = parent's BIRT"
     * regression.
     */
    #[Test]
    public function meanByDecadeBucketsByChildBirthYearNotParentBirthYear(): void
    {
        $tree   = $this->importFixtureTree('age-at-first-child-by-decade.ged');
        $result = (new ParenthoodRepository($tree, new NonBirthLinks($tree)))->ageAtFirstChildMeanByDecade();

        // Re-assert series order so this test is self-contained — the
        // sibling test could be deleted without silently rebinding
        // values[0] / values[1] to the wrong sex.
        $fathers = PayloadNarrowing::firstSeries($result);
        $mothers = PayloadNarrowing::seriesAt($result, 1);
        self::assertSame('Fathers', $fathers->name);
        self::assertSame('Mothers', $mothers->name);

        // Index 0 = 1900s (child-birth decade).
        $fathers1900s = $fathers->values[0] ?? self::fail('Expected a value at offset 0');
        $mothers1900s = $mothers->values[0] ?? self::fail('Expected a value at offset 0');
        self::assertEqualsWithDelta(26.6, $fathers1900s, 0.05, 'Fathers mean for the 1900s cohort');
        self::assertEqualsWithDelta(20.8, $mothers1900s, 0.05, 'Mothers mean for the 1900s cohort');

        // Index 1 = 1910s. F6-F10: fathers 1880/1882/1881/1885/1883
        // → children 1915/1912/1913/1911/1914, ages 35/30/32/26/31 →
        // mean 30.8. Mothers 1890/1885/1888/1890/1889 → ages
        // 25/27/25/21/25 → mean 24.6.
        $fathers1910s = $fathers->values[1] ?? self::fail('Expected a value at offset 1');
        $mothers1910s = $mothers->values[1] ?? self::fail('Expected a value at offset 1');
        self::assertEqualsWithDelta(30.8, $fathers1910s, 0.05, 'Fathers mean for the 1910s cohort');
        self::assertEqualsWithDelta(24.6, $mothers1910s, 0.05, 'Mothers mean for the 1910s cohort');
    }

    /**
     * Parental-age-at-first-child folds BCE child births into a negative decade
     * instead of dropping them — the SQL admitted them (`d_year <> 0`) but the
     * PHP `childYear <= 0` guard used to re-drop the whole parent row.
     * parenthood-bce.ged seeds five fathers born ~75 B.C. whose first child is
     * born in the 50s B.C. (decade −50) at age 25, clearing the per-sex cohort
     * floor (5). The mother series stays a gap (no mothers recorded). The decade
     * renders as "50s BCE" through DecadeName.
     */
    #[Test]
    public function ageAtFirstChildMeanByDecadeBucketsBceBirthsIntoNegativeDecades(): void
    {
        $tree   = $this->importFixtureTree('parenthood-bce.ged');
        $result = (new ParenthoodRepository($tree, new NonBirthLinks($tree)))->ageAtFirstChildMeanByDecade();

        self::assertSame([DecadeName::for(-50)], $result->categories);

        $fathers = PayloadNarrowing::firstSeries($result);
        $mothers = PayloadNarrowing::seriesAt($result, 1);

        self::assertSame('Fathers', $fathers->name);
        $fathersMean = $fathers->values[0] ?? self::fail('Expected a value at offset 0');
        self::assertEqualsWithDelta(25.0, $fathersMean, 0.05, 'Five BCE fathers, age 25');
        $mothersMean = array_key_exists(0, $mothers->values) ? $mothers->values[0] : self::fail('Expected a value at offset 0');
        self::assertNull($mothersMean, 'No mothers recorded — gap, not age 0');
    }

    /**
     * Cache-sharing safety check: the same per-instance pair cache now serves
     * both the bucket-histogram consumer ({@see
     * ParenthoodRepository::ageAtFirstChildDistribution()}) and the per-decade
     * aggregate ({@see ParenthoodRepository::ageAtFirstChildMeanByDecade()}).
     * Call them in sequence on the same repository instance and verify the
     * second consumer sees the full payload — a regression where the cached row
     * shape diverged or the cache key collided across consumers would surface
     * here.
     */
    #[Test]
    public function meanByDecadeReadsCorrectlyAfterDistributionPopulatesTheCache(): void
    {
        $tree = $this->importFixtureTree('age-at-first-child-by-decade.ged');
        $repo = new ParenthoodRepository($tree, new NonBirthLinks($tree));

        // Warm the pair cache via the histogram consumer first.
        $fathersHistogram = $repo->ageAtFirstChildDistribution('M');
        $mothersHistogram = $repo->ageAtFirstChildDistribution('F');
        self::assertSame(12, array_sum($fathersHistogram), 'All 12 fathers contribute to the histogram');
        self::assertSame(12, array_sum($mothersHistogram), 'All 12 mothers contribute to the histogram');

        // Same instance, second consumer — must see the by-decade payload intact.
        $result = $repo->ageAtFirstChildMeanByDecade();
        self::assertSame(['1900s', '1910s'], $result->categories, 'Cache hit still yields the full per-decade payload');
    }

    /**
     * Per-sex-independent cohort drop: the asymmetric fixture carries five
     * families in the 1930s where both spouses have a recorded birth date and
     * five families in the 1940s where only the husband has a birth date (the
     * wife row is filtered upstream by the BIRT-julian-day predicate). The
     * 1940s decade must therefore survive the cohort floor — the fathers cohort
     * sits at 5 — while the mothers cohort sits at 0 and gets suppressed with
     * the "no data" tooltip plus a null (gap) value on the mothers line, never a
     * misleading age 0. Locks the contract that one sex below the floor does NOT
     * drag the whole decade with it.
     */
    #[Test]
    public function meanByDecadeSuppressesOnlySexBelowCohortFloor(): void
    {
        $tree   = $this->importFixtureTree('age-at-first-child-asymmetric.ged');
        $result = (new ParenthoodRepository($tree, new NonBirthLinks($tree)))->ageAtFirstChildMeanByDecade();

        self::assertSame(['1930s', '1940s'], $result->categories, 'Both decades survive — neither is below the floor for BOTH sexes');

        $fathers = PayloadNarrowing::firstSeries($result);
        $mothers = PayloadNarrowing::seriesAt($result, 1);
        self::assertSame('Fathers', $fathers->name);
        self::assertSame('Mothers', $mothers->name);

        // 1930s: symmetric cohort, both means real.
        $fathers1930s = $fathers->values[0] ?? self::fail('Expected a value at offset 0');
        $mothers1930s = $mothers->values[0] ?? self::fail('Expected a value at offset 0');
        self::assertGreaterThan(0, $fathers1930s, 'Fathers line carries a real 1930s mean');
        self::assertGreaterThan(0, $mothers1930s, 'Mothers line carries a real 1930s mean');

        // 1940s: asymmetric — fathers pass the floor (5 with dated BIRT),
        // mothers fail (none have a recorded birth date).
        $fathers1940s = $fathers->values[1] ?? self::fail('Expected a value at offset 1');
        self::assertGreaterThan(0, $fathers1940s, 'Fathers line still renders a 1940s mean');
        $mothers1940s = array_key_exists(1, $mothers->values) ? $mothers->values[1] : self::fail('Expected a value at offset 1');
        self::assertNull($mothers1940s, 'Mothers line is suppressed to a null (gap) on the 1940s tick, not age 0');
        $mothersTooltip1940s = $mothers->tooltips[1] ?? self::fail('Expected a tooltip at offset 1');
        self::assertStringContainsString('no data', $mothersTooltip1940s, 'Mothers 1940s tooltip carries the suppression caption');
    }

    /**
     * Coherence across calendars (issue #135 audit): when a parent's children
     * are dated in DIFFERENT calendars, the earliest child must set the decade
     * with its OWN year. parenthood-mixed-calendar.ged gives five fathers (born
     * 1800) each an earlier Hebrew child (`1 TSH 5585` = 1824, the 1820s) and a
     * later Gregorian child (`1 JAN 1830`, the 1830s). The earliest child is the
     * Hebrew one, so the cohort is the 1820s. The former independent-MIN
     * aggregation picked the calendar from one child (`MIN(d_type)` =
     * `@#DGREGORIAN@`) and the year from another, bucketing the cohort into the
     * 1830s instead.
     */
    #[Test]
    public function meanByDecadeResolvesTheEarliestChildAcrossCalendarsCoherently(): void
    {
        $tree   = $this->importFixtureTree('parenthood-mixed-calendar.ged');
        $result = (new ParenthoodRepository($tree, new NonBirthLinks($tree)))->ageAtFirstChildMeanByDecade();

        self::assertSame(
            [DecadeName::for(1820)],
            $result->categories,
            'The earliest (Hebrew 1824) child sets the 1820s decade, not the later Gregorian 1830 child',
        );
        $fathers = PayloadNarrowing::firstSeries($result);
        $mothers = PayloadNarrowing::seriesAt($result, 1);

        self::assertSame('Fathers', $fathers->name);
        $fathersMean = $fathers->values[0] ?? self::fail('Expected a value at offset 0');
        self::assertEqualsWithDelta(24.0, $fathersMean, 0.05, 'Five fathers, age 24 at their earliest child');
        $mothersMean = array_key_exists(0, $mothers->values) ? $mothers->values[0] : self::fail('Expected a value at offset 0');
        self::assertNull($mothersMean, 'No mothers recorded — gap, not age 0');
    }

    /**
     * A thin decade and a decade without any parent are gaps when they lie
     * between two decades in which either sex reaches the cohort floor.
     */
    #[Test]
    public function ageAtFirstChildMeanByDecadeKeepsAThinDecadeAsAGap(): void
    {
        $records = [];
        $person  = 0;
        $cohorts = [[1895, 'M', 'HUSB', 4], [1895, 'F', 'WIFE', 4], [1905, 'M', 'HUSB', 5], [1915, 'M', 'HUSB', 4], [1915, 'F', 'WIFE', 4], [1935, 'F', 'WIFE', 5], [1945, 'F', 'WIFE', 4], [1945, 'M', 'HUSB', 4]];

        foreach ($cohorts as [$year, $sex, $parentRole, $count]) {
            for ($index = 0; $index < $count; ++$index, ++$person) {
                $born      = $year - 30;
                $records[] = "0 @P{$person}@ INDI\n1 SEX {$sex}\n1 BIRT\n2 DATE 1 JAN {$born}\n1 FAMS @F{$person}@\n";
                $records[] = "0 @C{$person}@ INDI\n1 BIRT\n2 DATE 1 JUL {$year}\n1 FAMC @F{$person}@\n";
                $records[] = "0 @F{$person}@ FAM\n1 {$parentRole} @P{$person}@\n1 CHIL @C{$person}@\n";
            }
        }

        $tree   = $this->importGedcomTree('first-child-gap', "0 HEAD\n1 CHAR UTF-8\n" . implode('', $records) . "0 TRLR\n");
        $result = (new ParenthoodRepository($tree, new NonBirthLinks($tree)))->ageAtFirstChildMeanByDecade();

        self::assertSame(['1900s', '1910s', '1920s', '1930s'], $result->categories);
        self::assertSame([30.0, null, null, null], PayloadNarrowing::seriesAt($result, 0)->values);
        self::assertSame([null, null, null, 30.0], PayloadNarrowing::seriesAt($result, 1)->values);
    }

    /**
     * An explicitly non-birth link cannot move the age of first parenthood or
     * make a parent count. The same child remains eligible in its birth family.
     */
    #[Test]
    public function earliestChildIsChosenOnlyFromBirthLinks(): void
    {
        $tree       = $this->importFixtureTree('age-at-first-child-pedigree.ged');
        $repository = new ParenthoodRepository($tree, new NonBirthLinks($tree));
        $fathers    = $repository->ageAtFirstChildDistribution('M');
        $mothers    = $repository->ageAtFirstChildDistribution('F');

        // In F1 the older child is adopted, the birth in 1990 sets both ages.
        PayloadNarrowing::assertValueAt(1, $fathers, '40–44');
        PayloadNarrowing::assertValueAt(1, $mothers, '40–44');
        self::assertSame(0, $fathers['25–29'] ?? 0);
        self::assertSame(0, $mothers['25–29'] ?? 0);

        // The adopted child is a birth child in F3 (no PEDI), F2 is foster-only.
        PayloadNarrowing::assertValueAt(1, $fathers, '35–39');
        self::assertSame(2, array_sum($fathers));
        self::assertSame(1, array_sum($mothers));
    }

    /**
     * A first child whose birth is recorded in both calendars counts for the decade
     * of the Gregorian date, whichever date stands first.
     *
     * @param bool $julianFirst Whether the Julian date stands first
     */
    #[Test]
    #[DataProvider('calendarOrderProvider')]
    public function meanByDecadeReadsTheGregorianDateOfTheFirstChild(bool $julianFirst): void
    {
        $records = [];

        for ($index = 0; $index < 5; ++$index) {
            $records[] = "0 @P{$index}@ INDI\n1 SEX M\n1 BIRT\n2 DATE 1 JAN 1880\n1 FAMS @F{$index}@\n";
            $records[] = "0 @C{$index}@ INDI\n" . self::eventInBothCalendars('BIRT', 1910, $julianFirst) . "1 FAMC @F{$index}@\n";
            $records[] = "0 @F{$index}@ FAM\n1 HUSB @P{$index}@\n1 CHIL @C{$index}@\n";
        }

        $tree   = $this->importGedcomTree('first-child-both-calendars', "0 HEAD\n1 CHAR UTF-8\n" . implode('', $records) . "0 TRLR\n");
        $result = (new ParenthoodRepository($tree, new NonBirthLinks($tree)))->ageAtFirstChildMeanByDecade();

        self::assertSame([DecadeName::for(1910)], $result->categories);
    }

    /**
     * An older sibling recorded in the Hebrew calendar replaces the younger one with
     * its year and its calendar. The month Tishri of the Hebrew year 5661 lies in the
     * autumn of 1900.
     */
    #[Test]
    public function meanByDecadeConvertsAnOlderSiblingOfAnotherCalendar(): void
    {
        $records = [];

        for ($index = 0; $index < 5; ++$index) {
            $records[] = "0 @P{$index}@ INDI\n1 SEX M\n1 BIRT\n2 DATE 1 JAN 1870\n1 FAMS @F{$index}@\n";
            $records[] = "0 @C{$index}A@ INDI\n1 BIRT\n2 DATE 1 JAN 1912\n1 FAMC @F{$index}@\n";
            $records[] = "0 @C{$index}B@ INDI\n1 BIRT\n2 DATE @#DHEBREW@ 10 TSH 5661\n1 FAMC @F{$index}@\n";
            $records[] = "0 @F{$index}@ FAM\n1 HUSB @P{$index}@\n1 CHIL @C{$index}A@\n1 CHIL @C{$index}B@\n";
        }

        $tree   = $this->importGedcomTree('first-child-hebrew', "0 HEAD\n1 CHAR UTF-8\n" . implode('', $records) . "0 TRLR\n");
        $result = (new ParenthoodRepository($tree, new NonBirthLinks($tree)))->ageAtFirstChildMeanByDecade();

        self::assertSame([DecadeName::for(1900)], $result->categories);
    }
}
