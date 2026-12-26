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
use ErrorException;
use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Factories\IndividualFactory;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use MagicSunday\Webtrees\Statistic\Model\LineChart\LineChartSeries;
use MagicSunday\Webtrees\Statistic\Model\Ranking\RankingEntry;
use MagicSunday\Webtrees\Statistic\Repository\LifeSpanRepository;
use MagicSunday\Webtrees\Statistic\Support\Locale\CenturyName;
use MagicSunday\Webtrees\Statistic\Test\Support\Narrowing\PayloadNarrowing;
use PHPUnit\Framework\Attributes\Test;

use function array_column;
use function array_fill;
use function array_keys;
use function array_map;
use function array_sum;
use function count;
use function getdate;
use function implode;
use function intdiv;
use function range;
use function restore_error_handler;
use function set_error_handler;
use function sort;
use function sprintf;

/**
 * End-to-end test of {@see LifeSpanRepository} against a fixture that hits each
 * behaviour the LifeSpan tab depends on:
 *
 * * Anna (1850-1925) — 75y → 70-79 bucket
 * * Berta (1900-1995) — 95y → 90-99 bucket
 * * Carl (1700-1820) — 120y → 100+ overflow
 * * Doris (1920-1923) — 3y → 0-9 bucket
 * * Emil (1880-1933) — 53y → 50-59 bucket
 * * Franz (1950, living, no death) — excluded from age-at-death
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class LifeSpanRepositoryIntegrationTest extends AbstractIntegrationTestCase
{
    /**
     * Age-at-death distribution puts each test individual in the expected
     * 10-year bucket, with the 100+ overflow catching the Carl outlier. Franz
     * (living) is silently excluded.
     */
    #[Test]
    public function ageAtDeathDistributionBucketsEverySurvivor(): void
    {
        $tree   = $this->importFixtureTree('life-span.ged');
        $result = self::lifeSpanRepository($tree)->ageAtDeathDistribution();

        // Every 10-year band exists in the output, even when empty.
        self::assertCount(11, $result);
        self::assertArrayHasKey('0–9', $result);
        self::assertArrayHasKey('100+', $result);

        self::assertSame(1, $result['0–9'], 'Doris (3y) sits in 0-9');
        PayloadNarrowing::assertValueAt(1, $result, '50–59', 'Emil (53y) sits in 50-59');
        PayloadNarrowing::assertValueAt(1, $result, '70–79', 'Anna (75y) sits in 70-79');
        PayloadNarrowing::assertValueAt(1, $result, '90–99', 'Berta (95y) sits in 90-99');
        self::assertSame(1, $result['100+'], 'Carl (120y) hits the overflow');

        // Five deceased individuals contributed; living Franz did not.
        self::assertSame(5, array_sum($result));
    }

    /**
     * The age-at-death histogram counts each deceased individual once even when
     * a birth or death is a range date, and it bins on the upper-bound (maximum
     * possible) lifespan. I1 (`BIRT 1850`, `DEAT BET 1920 AND 1924`) has two
     * death rows both in the 70–79 band — a raw per-row count would tally I1
     * twice. I3 (`BIRT 1850`, `DEAT BET 1918 AND 1922`) straddles a band edge:
     * its lower bound is age 68 (60–69), its upper bound age 72 (70–79); the
     * `MAX(death julian-day)` choice must land it once in 70–79, never split
     * into 60–69. So the 70–79 band holds three people (I1, precise I2, I3) and
     * 60–69 stays empty.
     */
    #[Test]
    public function ageAtDeathDistributionCountsRangedLifespansOnce(): void
    {
        $tree   = $this->importFixtureTree('age-at-death-dedup.ged');
        $result = self::lifeSpanRepository($tree)->ageAtDeathDistribution();

        PayloadNarrowing::assertValueAt(3, $result, '70–79', 'I1, I2 and the band-straddling I3 each count once');
        PayloadNarrowing::assertValueAt(0, $result, '60–69', 'The straddler bins on its upper bound, never splitting into 60–69');
        self::assertSame(3, array_sum($result), 'Three deceased individuals, not five dates rows');
    }

    /**
     * topOldestDeceased returns Carl first (120y) then Berta (95y), Anna (75y),
     * Emil (53y) and Doris (3y). Franz is alive and is not part of the ranking.
     */
    #[Test]
    public function topOldestDeceasedRanksByAgeDesc(): void
    {
        $tree   = $this->importFixtureTree('life-span.ged');
        $result = self::lifeSpanRepository($tree)->topOldestDeceased(10);

        self::assertSame(
            [['I3', 120], ['I2', 95], ['I1', 75], ['I5', 53], ['I4', 3]],
            array_map(static fn (RankingEntry $entry): array => [$entry->xref, $entry->value], $result),
        );
    }

    /**
     * Another module may add markup of its own to the formatted name, for
     * example a badge with an unescaped ampersand and a text. The rankings of
     * the oldest individuals show the plain name without that badge.
     */
    #[Test]
    public function theOldestRankingsIgnoreMarkupThatAnotherModuleAddsToTheName(): void
    {
        Registry::individualFactory(new class extends IndividualFactory {
            public function new(string $xref, string $gedcom, ?string $pending, Tree $tree): Individual
            {
                return new class($xref, $gedcom, $pending, $tree) extends Individual {
                    public function getAllNames(): array
                    {
                        return array_map(
                            static fn (array $name): array => [
                                ...$name,
                                'full' => '<a href="?a=1& b=2">Badge</a>' . ($name['full'] ?? ''),
                            ],
                            parent::getAllNames(),
                        );
                    }
                };
            }
        });

        $tree       = $this->importFixtureTree('life-span.ged');
        $repository = self::lifeSpanRepository($tree);

        self::assertStringContainsString('Badge', $this->individual($tree, 'I3')->fullName());

        // In webtrees a parser warning about the badge would stop the whole
        // tab, so a warning fails the test here.
        set_error_handler(
            static fn (int $severity, string $message, string $file, int $line): never => throw new ErrorException($message, 0, $severity, $file, $line),
        );

        try {
            $deceased = $repository->topOldestDeceased(1);
            $living   = $repository->topOldestLiving(1);
        } finally {
            restore_error_handler();
        }

        self::assertSame(['Carl Test'], array_map(static fn (RankingEntry $entry): string => $entry->label, $deceased));
        self::assertSame(['Franz Test'], array_map(static fn (RankingEntry $entry): string => $entry->label, $living));
    }

    /**
     * A deceased individual whose record a visitor cannot see is left out of
     * the oldest-deceased ranking for the visitor, while the administrator
     * gets it at the top.
     */
    #[Test]
    public function topOldestDeceasedOmitsARecordAVisitorCannotSee(): void
    {
        $tree = $this->importFixtureTree('life-span-privacy.ged');
        $this->hideLivingPeople($tree);

        $asAdministrator = self::lifeSpanRepository($tree)->topOldestDeceased(10);

        self::assertSame(['DHID', 'DPUB'], array_map(static fn (RankingEntry $entry): string => $entry->xref, $asAdministrator));

        Auth::logout();

        $asVisitor = self::lifeSpanRepository($tree)->topOldestDeceased(10);

        self::assertSame(['DPUB'], array_map(static fn (RankingEntry $entry): string => $entry->xref, $asVisitor));
    }

    /**
     * A living individual a visitor cannot see is left out of the oldest-living
     * ranking for the visitor. The individual born long enough ago to be deceased
     * is not in the ranking for anyone.
     */
    #[Test]
    public function topOldestLivingOmitsALivingPersonAVisitorCannotSee(): void
    {
        $tree = $this->importFixtureTree('life-span-privacy.ged');
        $this->hideLivingPeople($tree);

        $asAdministrator = self::lifeSpanRepository($tree)->topOldestLiving(10);

        self::assertSame(['LNEW'], array_map(static fn (RankingEntry $entry): string => $entry->xref, $asAdministrator));

        Auth::logout();

        $asVisitor = self::lifeSpanRepository($tree)->topOldestLiving(10);

        self::assertSame([], array_map(static fn (RankingEntry $entry): string => $entry->xref, $asVisitor));
    }

    /**
     * The oldest-living candidate cut-off runs before the access filter.
     * The confidential people are older than the public ones, so a member who asks for two
     * entries only gets them when more than two candidates are kept.
     */
    #[Test]
    public function topOldestLivingFetchesPastTheRowsTheViewerMayNotSee(): void
    {
        $tree = $this->importGedcomTree('oldest-living-hidden-first', $this->hiddenFirstGedcom());

        $asAdministrator = self::lifeSpanRepository($tree)->topOldestLiving(2);

        self::assertSame(['C1', 'C2'], array_map(static fn (RankingEntry $entry): string => $entry->xref, $asAdministrator));

        $this->loginAsMember($tree);

        $asMember = self::lifeSpanRepository($tree)->topOldestLiving(2);

        self::assertSame(['P1', 'P2'], array_map(static fn (RankingEntry $entry): string => $entry->xref, $asMember));
    }

    /**
     * Four confidential people who are older than two public ones, all of them
     * living by the shared definition. The birth years are relative to today, so
     * the fixture does not age.
     */
    private function hiddenFirstGedcom(): string
    {
        $year  = (int) (new DateTimeImmutable('now'))->format('Y');
        $lines = ['0 HEAD', '1 CHAR UTF-8', '1 GEDC', '2 VERS 5.5.1', '2 FORM LINEAGE-LINKED'];

        foreach (['C1' => 110, 'C2' => 109, 'C3' => 108, 'C4' => 107, 'P1' => 100, 'P2' => 99] as $xref => $age) {
            $lines[] = '0 @' . $xref . '@ INDI';
            $lines[] = '1 NAME Person ' . $xref . ' /Living/';
            $lines[] = '1 SEX F';

            if ($xref[0] === 'C') {
                $lines[] = '1 RESN confidential';
            }

            $lines[] = '1 BIRT';
            $lines[] = '2 DATE 1 JAN ' . ($year - $age);
        }

        $lines[] = '0 TRLR';

        return implode("\n", $lines);
    }

    /**
     * A living person who is not yet one year old has no whole year to show, so the record slot
     * stays empty instead of naming a record holder of zero years.
     */
    #[Test]
    public function oldestLivingRecordIgnoresAPersonWithoutAWholeYear(): void
    {
        $birthYear = (new DateTimeImmutable('now'))->format('Y');
        $tree      = $this->importGedcomTree(
            'oldest-living-newborn',
            "0 HEAD\n1 CHAR UTF-8\n0 @N1@ INDI\n1 NAME Newborn /Living/\n1 SEX F\n1 BIRT\n2 DATE 1 JAN " . $birthYear . "\n0 TRLR\n",
        );

        self::assertNull(self::lifeSpanRepository($tree)->oldestLivingRecord());
    }

    /**
     * topOldestLiving returns living individuals (no DEAT date) with their
     * current age. The fixture has one such — Franz (1950, still living). Other
     * rows have DEAT and must not appear.
     */
    #[Test]
    public function topOldestLivingReturnsOnlyLivingIndividuals(): void
    {
        $tree   = $this->importFixtureTree('life-span.ged');
        $result = self::lifeSpanRepository($tree)->topOldestLiving(10);

        // Exactly one living individual in the fixture (Franz).
        self::assertCount(1, $result);
        // Franz carries the digit-only XREF "906" (see fixture) — the
        // entry must round-trip it intact alongside the age.
        self::assertSame('906', $result[0]->xref);
        // Franz born 1950 → his current age in test-run year is
        // > 60 in any plausible environment. Use a generous floor
        // so the test stays stable as years pass.
        self::assertGreaterThan(60, $result[0]->value);
    }

    /**
     * livingByAgeBand groups Franz (1950, living) into the 66+ bucket. Every
     * other fixture individual is deceased and contributes nothing.
     */
    #[Test]
    public function livingByAgeBandGroupsByLifeStage(): void
    {
        $tree   = $this->importFixtureTree('life-span.ged');
        $result = self::lifeSpanRepository($tree)->livingByAgeBand();

        $totals = [];

        foreach ($result as $entry) {
            $totals[$entry['label']] = $entry['value'];
        }

        // Four bands always returned, even when most are empty.
        self::assertCount(4, $result);
        self::assertSame(1, $totals['66+'] ?? null, 'Franz is the only living individual');
    }

    /**
     * A living individual with an imprecise `BET 1940 AND 1950` birth is stored
     * as two `dates` rows — a 1940 lower-bound and a 1950 upper-bound. Without a
     * per-individual collapse the BIRT join matches both rows, so the one person
     * is tallied twice into the same 66+ band. The fixture pairs that ranged
     * birth with a precise-birth control so the band must hold exactly two
     * living individuals, not three: the dedup must fold the two stored bounds
     * to one representative without also collapsing the two distinct people.
     * Both births sit in the open-ended 66+ band, so the assertion stays stable
     * as the test-run year advances.
     */
    #[Test]
    public function livingByAgeBandCollapsesRangedBirthPerIndividual(): void
    {
        $tree   = $this->importFixtureTree('living-age-band-dedup.ged');
        $result = self::lifeSpanRepository($tree)->livingByAgeBand();

        $totals = [];

        foreach ($result as $entry) {
            $totals[$entry['label']] = $entry['value'];
        }

        // Two distinct living individuals, both 66+ — the ranged birth counts
        // once, not twice, and the precise control is not folded into it.
        self::assertSame(2, $totals['66+'] ?? null, 'Ranged I1 counts once, precise I2 once — never the pre-fix three');
        self::assertSame(2, array_sum($totals), 'Exactly two living individuals');
    }

    /**
     * Each band holds its own upper bound, so the last age of a band and the
     * first age of the next one land in different bands and the open-ended
     * label starts one year after the bound of the band before it. Births on
     * the first of January keep the whole-year age equal to the offset for
     * the entire run year.
     */
    #[Test]
    public function livingByAgeBandPlacesTheBandBoundariesIntoTheirOwnBands(): void
    {
        $year  = (int) (new DateTimeImmutable('today'))->format('Y');
        $ages  = [17, 18, 35, 36, 65, 66];
        $lines = ['0 HEAD', '1 CHAR UTF-8', '1 GEDC', '2 VERS 5.5.1', '2 FORM LINEAGE-LINKED'];

        foreach ($ages as $index => $age) {
            $lines[] = '0 @A' . $index . '@ INDI';
            $lines[] = '1 NAME Person /A' . $index . '/';
            $lines[] = '1 BIRT';
            $lines[] = '2 DATE 1 JAN ' . ($year - $age);
        }

        $lines[] = '0 TRLR';

        $tree   = $this->importGedcomTree('living-band-bounds-' . $year, implode("\n", $lines));
        $result = self::lifeSpanRepository($tree)->livingByAgeBand();

        $totals = [];

        foreach ($result as $entry) {
            $totals[$entry['label']] = $entry['value'];
        }

        self::assertSame(
            ['0–17' => 1, '18–35' => 2, '36–65' => 2, '66+' => 1],
            $totals,
        );
    }

    /**
     * birthsByDecade aggregates every BIRT date across the tree into a decade
     * bucket, fills inner zero-decades so gaps stay visible, and trims leading
     * / trailing zeroes via HistogramTrim. The fixture's six dated births are
     * spread across 1700, 1850, 1880, 1900, 1920, 1950 decade starts, so the
     * visible window is 1700..1950 with one tick per active decade and zero for
     * all empty in-between decades. Decade keys are integer starts; the view
     * layer formats them via `I18N::translate('%ss', $decade)`.
     */
    #[Test]
    public function birthsByDecadeFillsInnerGapsAndTrimsBoundaries(): void
    {
        $tree   = $this->importFixtureTree('life-span.ged');
        $result = self::lifeSpanRepository($tree)->birthsByDecade();

        // First and last keys frame the visible range.
        $keys = array_keys($result);
        PayloadNarrowing::assertValueAt(1700, $keys, 0);
        PayloadNarrowing::assertValueAt(1950, $keys, count($keys) - 1);

        // Every active decade carries exactly one birth.
        PayloadNarrowing::assertValueAt(1, $result, 1700);
        PayloadNarrowing::assertValueAt(1, $result, 1850);
        PayloadNarrowing::assertValueAt(1, $result, 1880);
        PayloadNarrowing::assertValueAt(1, $result, 1900);
        PayloadNarrowing::assertValueAt(1, $result, 1920);
        PayloadNarrowing::assertValueAt(1, $result, 1950);

        // Inner empty decade is rendered as a 0 bucket, not dropped.
        PayloadNarrowing::assertValueAt(0, $result, 1710);
        PayloadNarrowing::assertValueAt(0, $result, 1870);
        PayloadNarrowing::assertValueAt(0, $result, 1930);

        // Dense decade window between first and last active decade —
        // assert the exact key sequence instead of a count so that
        // adding a fixture row that widens or narrows the envelope
        // fails the assertion at the boundary rather than at an
        // opaque bucket-count mismatch.
        self::assertSame(range(1700, 1950, 10), array_keys($result));
    }

    /**
     * cumulativeBirthsByDecade layers a running sum on top of the
     * birthsByDecade() payload. The life-span.ged fixture has one birth each at
     * decade starts 1700, 1850, 1880, 1900, 1920, 1950, with zero-filled inner
     * decades. The cumulative series therefore steps up monotonically: 1 at
     * 1700, holds at 1 across the long 1710..1840 gap, then 2 at 1850, 3 at
     * 1880, 4 at 1900, 5 at 1920, and 6 at 1950. Visible window and decade keys
     * match birthsByDecade() exactly.
     */
    #[Test]
    public function cumulativeBirthsByDecadeStepsUpMonotonically(): void
    {
        $tree   = $this->importFixtureTree('life-span.ged');
        $result = self::lifeSpanRepository($tree)->cumulativeBirthsByDecade();

        // Same visible window as birthsByDecade().
        self::assertSame(range(1700, 1950, 10), array_keys($result));

        // Cumulative steps at each active decade.
        PayloadNarrowing::assertValueAt(1, $result, 1700);
        PayloadNarrowing::assertValueAt(2, $result, 1850);
        PayloadNarrowing::assertValueAt(3, $result, 1880);
        PayloadNarrowing::assertValueAt(4, $result, 1900);
        PayloadNarrowing::assertValueAt(5, $result, 1920);
        PayloadNarrowing::assertValueAt(6, $result, 1950);

        // Inner zero-decades hold the running total — no decrease,
        // no reset across the long 1710..1840 silent stretch.
        PayloadNarrowing::assertValueAt(1, $result, 1710);
        PayloadNarrowing::assertValueAt(1, $result, 1840);
        PayloadNarrowing::assertValueAt(2, $result, 1870);
        PayloadNarrowing::assertValueAt(5, $result, 1930);

        // Strictly non-decreasing across the whole window.
        $previous = 0;

        foreach ($result as $decade => $value) {
            self::assertGreaterThanOrEqual($previous, $value, sprintf('Decade %d decreased', $decade));
            $previous = $value;
        }
    }

    /**
     * Single-birth tree collapses to a one-entry cumulative series: one decade
     * key, one running-total of 1. Locks the lower-bound behaviour of the
     * aggregator so a future "drop singleton series" tweak fails the test
     * instead of silently regressing the minimum-data display.
     */
    #[Test]
    public function cumulativeBirthsByDecadeForSingleBirthHasOneStep(): void
    {
        $tree   = $this->importFixtureTree('empty-marriages.ged');
        $result = self::lifeSpanRepository($tree)->cumulativeBirthsByDecade();

        self::assertSame([1900 => 1], $result);
    }

    /**
     * A `BET 1909 AND 1911` birth is written as two `dates` rows — a 1909
     * lower-bound and a 1911 upper-bound — straddling the 1900s/1910s decade
     * boundary. The raw aggregation would tally the individual once in the
     * 1900s (lower bound) and once in the 1910s (upper bound), inventing a
     * phantom 1910s decade and inflating the total to three. Collapsing to one
     * representative (lower-bound) row per individual keeps the two fixture
     * births in the single 1900s bucket: both DecadeStraddle and Precise land
     * in the 1900s, so the series is exactly `[1900 => 2]` with no 1910s key.
     */
    #[Test]
    public function birthsByDecadeCollapsesRangedBirthToOneDecade(): void
    {
        $tree   = $this->importFixtureTree('births-by-decade-dedup.ged');
        $result = self::lifeSpanRepository($tree)->birthsByDecade();

        // Both births fall in the 1900s; the ranged birth never spills into a
        // phantom 1910s bucket, so the whole series is this single entry.
        self::assertSame([1900 => 2], $result);
    }

    /**
     * The cumulative series rides on top of the deduplicated per-decade tally,
     * so the same ranged birth that must not spill into the 1910s must not add
     * a phantom cumulative step there either: the running total tops out at two
     * in the 1900s with no trailing 1910s entry.
     */
    #[Test]
    public function cumulativeBirthsByDecadeInheritsRangedBirthDeduplication(): void
    {
        $tree   = $this->importFixtureTree('births-by-decade-dedup.ged');
        $result = self::lifeSpanRepository($tree)->cumulativeBirthsByDecade();

        self::assertSame([1900 => 2], $result);
    }

    /**
     * life-span.ged carries five deceased individuals — Anna 75y in 19th c.,
     * Berta 95y in 20th c., Carl 120y in 18th c., Doris 3y in 20th c., Emil 53y
     * in 19th c. The 18th-century cohort is a single individual and stays below
     * MIN_COHORT_SIZE; the 19th and 20th each have two and are also below the
     * threshold. The fixture is therefore expected to drop every cohort.
     */
    #[Test]
    public function deathAgeDistributionByCenturyDropsSubThresholdCohorts(): void
    {
        $tree = $this->importFixtureTree('life-span.ged');

        self::assertSame([], self::lifeSpanRepository($tree)->deathAgeDistributionByCentury());
    }

    /**
     * empty-marriages.ged has one dated BIRT but no DEAT, so no BirthDeathPair
     * survives the join. Locks the empty-result short-circuit for trees without
     * computable lifespans.
     */
    #[Test]
    public function deathAgeDistributionByCenturyIsEmptyWithoutDeathDates(): void
    {
        $tree = $this->importFixtureTree('empty-marriages.ged');

        self::assertSame([], self::lifeSpanRepository($tree)->deathAgeDistributionByCentury());
    }

    /**
     * Sub-threshold sample (life-span.ged only carries 5 dated deaths, the
     * threshold is 12) returns null because the winter / baseline ratio derived
     * from too few samples is too noisy to publish.
     */
    #[Test]
    public function deathWinterPeakScoreReturnsNullBelowMinimumSample(): void
    {
        $tree = $this->importFixtureTree('life-span.ged');

        self::assertNull(self::lifeSpanRepository($tree)->deathWinterPeakScore());
    }

    /**
     * Winter-peak fixture has 12 deaths with six in DEC/JAN/FEB and six spread
     * across the rest of the calendar. Score becomes (6 / 3) / (12 / 12) = 2.0
     * — the peak is exactly twice the baseline rate. Locks both the threshold
     * trip and the formula.
     */
    #[Test]
    public function deathWinterPeakScoreComputesRatioForWinterHeavyFixture(): void
    {
        $tree   = $this->importFixtureTree('winter-peak.ged');
        $result = self::lifeSpanRepository($tree)->deathWinterPeakScore();

        self::assertNotNull($result);
        self::assertSame(2.0, $result->score);
        self::assertSame(6, $result->seasonCount);
        self::assertSame(12, $result->total);
    }

    /**
     * Evenly-distributed fixture: one death per calendar month, twelve months.
     * Winter share equals the baseline so the score lands exactly at 1.0 — the
     * neutral middle the consumer reads as "no winter peak".
     */
    #[Test]
    public function deathWinterPeakScoreLandsAtOneForEvenDistribution(): void
    {
        $tree   = $this->importFixtureTree('winter-flat.ged');
        $result = self::lifeSpanRepository($tree)->deathWinterPeakScore();

        self::assertNotNull($result);
        self::assertSame(1.0, $result->score);
        self::assertSame(3, $result->seasonCount);
        self::assertSame(12, $result->total);
    }

    /**
     * Winter-trough fixture: one death in JAN, none in DEC/FEB, eleven spread
     * across the rest. Winter density falls well below the baseline so the
     * score sits under 1.0 — the widget surfaces this as "winter is
     * under-represented".
     */
    #[Test]
    public function deathWinterPeakScoreFallsBelowOneForWinterPoorDistribution(): void
    {
        $tree   = $this->importFixtureTree('winter-trough.ged');
        $result = self::lifeSpanRepository($tree)->deathWinterPeakScore();

        self::assertNotNull($result);
        self::assertLessThan(1.0, $result->score);
        self::assertSame(1, $result->seasonCount);
        self::assertSame(12, $result->total);
    }

    /**
     * Survival curve emits one series per qualifying birth century with
     * monotonically falling values from 100 % at age 0 down to the post-100
     * floor. The fixture carries:
     * * 19th + 20th century cohorts (30 individuals each, both qualify)
     * * 18th-century cohort with 5 individuals (well below floor)
     * * 17th-century cohort with 29 individuals — exactly one short
     *   of the {@see MIN_COHORT_SIZE_SURVIVAL} floor, locking the
     *   strict-less-than boundary against off-by-one regressions.
     *
     * Categories are always the 11 age anchors regardless of which cohorts pass
     * the floor.
     */
    #[Test]
    public function survivalFunctionByCenturyEmitsOneSeriesPerQualifyingCohort(): void
    {
        $tree   = $this->importFixtureTree('survival-curve-cohorts.ged');
        $result = self::lifeSpanRepository($tree)->survivalFunctionByCentury();

        self::assertSame(
            ['0', '10', '20', '30', '40', '50', '60', '70', '80', '90', '100'],
            $result->categories,
        );

        // Only the 19th and 20th cohorts qualify. The 17th (29 INDI)
        // and 18th (5 INDI) cohorts both sit below
        // MIN_COHORT_SIZE_SURVIVAL=30 and are dropped from the output.
        self::assertCount(2, $result->series, 'only the 19th + 20th cohorts clear MIN_COHORT_SIZE_SURVIVAL=30');

        $seriesNames = array_map(
            static fn (LineChartSeries $s): string => $s->name,
            $result->series,
        );

        // Lock the chronological sort order so the positional reads
        // below are guarded against a future re-sort of $cohorts.
        self::assertSame(['19th cent.', '20th cent.'], $seriesNames, 'qualifying cohorts ordered chronologically');
        self::assertNotContains('17th cent.', $seriesNames, '29-INDI 17th cohort sits one below the floor and must be dropped');
        self::assertNotContains('18th cent.', $seriesNames, '5-INDI 18th cohort is far below the floor and must be dropped');

        // 19th century cohort: 5 die at 5y, 5 at 25y, 10 at 65y, 10 at 80y.
        $nineteenth       = PayloadNarrowing::seriesAt($result, 0);
        $nineteenthValues = $nineteenth->values;
        PayloadNarrowing::assertValueAt(100.0, $nineteenthValues, 0, 'all 30 individuals are alive at age 0');
        $nineteenthAge10 = $nineteenthValues[1] ?? self::fail('Expected the 19th-century value at age 10');
        self::assertEqualsWithDelta(83.3, $nineteenthAge10, 0.1, 'age 10: 25 of 30 reached');
        $nineteenthAge30 = $nineteenthValues[3] ?? self::fail('Expected the 19th-century value at age 30');
        self::assertEqualsWithDelta(66.7, $nineteenthAge30, 0.1, 'age 30: 20 of 30 reached');
        $nineteenthAge70 = $nineteenthValues[7] ?? self::fail('Expected the 19th-century value at age 70');
        self::assertEqualsWithDelta(33.3, $nineteenthAge70, 0.1, 'age 70: 10 of 30 reached');
        $nineteenthAge80 = $nineteenthValues[8] ?? self::fail('Expected the 19th-century value at age 80');
        self::assertEqualsWithDelta(33.3, $nineteenthAge80, 0.1, 'age 80: 10 of 30 reached');
        PayloadNarrowing::assertValueAt(0.0, $nineteenthValues, 9, 'age 90: nobody from this cohort');

        // 20th century cohort: 5 die at 50y, 15 at 80y, 10 at 95y.
        $twentieth       = PayloadNarrowing::seriesAt($result, 1);
        $twentiethValues = $twentieth->values;
        PayloadNarrowing::assertValueAt(100.0, $twentiethValues, 0);
        PayloadNarrowing::assertValueAt(100.0, $twentiethValues, 5, 'age 50: those dying at 50 still count');
        $twentiethAge60 = $twentiethValues[6] ?? self::fail('Expected the 20th-century value at age 60');
        self::assertEqualsWithDelta(83.3, $twentiethAge60, 0.1, 'age 60: 25 of 30 reached');
        $twentiethAge80 = $twentiethValues[8] ?? self::fail('Expected the 20th-century value at age 80');
        self::assertEqualsWithDelta(83.3, $twentiethAge80, 0.1, 'age 80: 25 of 30 reached');
        $twentiethAge90 = $twentiethValues[9] ?? self::fail('Expected the 20th-century value at age 90');
        self::assertEqualsWithDelta(33.3, $twentiethAge90, 0.1, 'age 90: 10 of 30 reached');
        PayloadNarrowing::assertValueAt(0.0, $twentiethValues, 10, 'age 100: nobody reached the centenarian anchor');
    }

    /**
     * A tree with no recorded BIRT+DEAT pairs at all returns an empty payload
     * (no categories, no series) so the widget surfaces the
     * EmptyStatePlaceholder instead of an axis scaffold with zero lines.
     * empty-marriages.ged carries one BIRT without a DEAT — exactly the case
     * where every cohort stays empty.
     */
    #[Test]
    public function survivalFunctionByCenturyReturnsEmptyPayloadWithoutRecordedDeaths(): void
    {
        $tree   = $this->importFixtureTree('empty-marriages.ged');
        $result = self::lifeSpanRepository($tree)->survivalFunctionByCentury();

        self::assertSame([], $result->categories);
        self::assertSame([], $result->series);
    }

    /**
     * Webtrees writes TWO rows into the `dates` table for every BET..AND /
     * FROM..TO date — one for the lower bound, one for the upper. A JOIN that
     * fetches `dates AS birth` and `dates AS death` without grouping by
     * individual would therefore see the same person twice (with two different
     * JDs each side), inflating cohort counts and skewing every per- century
     * aggregation.
     *
     * The dedicated fixture `life-span-edge-cases.ged` carries:
     *
     * * I1-I30 — 30 19th-century full-date controls, all born in
     *   1850 (spread day/month) and dying exactly 50 years later;
     * * I31 — a BET..AND BIRT individual (`BET 1851 AND 1853`,
     *   full-date DEAT 15 JUN 1902) which webtrees writes as two
     *   BIRT rows;
     * * I32 — a FROM..TO DEAT individual (full-date BIRT 10 APR
     *   1855, `FROM 1903 TO 1905`) which webtrees writes as two
     *   DEAT rows.
     *
     * The cohort therefore contains 32 distinct individuals. A
     * non-deduplicating JOIN would yield 34 rows (30 controls + 2 for BET..AND
     * + 2 for FROM..TO), and 34 would surface here via `n`. The assertion locks
     * the post-aggregation count so a regression that drops the GROUP BY
     * surfaces immediately.
     */
    #[Test]
    public function deathAgeDistributionByCenturyDedupsBetweenAndFromToDoubleRows(): void
    {
        $tree   = $this->importFixtureTree('life-span-edge-cases.ged');
        $result = self::lifeSpanRepository($tree)->deathAgeDistributionByCentury();

        self::assertCount(1, $result, 'only the 19th-century cohort qualifies');
        self::assertSame(19, $result[0]['century']);
        self::assertSame(
            32,
            $result[0]['n'],
            '30 controls + 1 BET..AND BIRT + 1 FROM..TO DEAT = 32 unique individuals; without dedup the count climbs to 34',
        );
    }

    /**
     * A death before the first birthday is a valid lifespan of zero whole years
     * and belongs to the cohort, also when birth and death fall on the same day.
     * The fixture holds one male birth cohort born on 1 JAN 1900: five who died
     * on 1 JAN 1980, one infant who died on 1 JUL 1900 and one newborn who died
     * on the day of birth. A man without a death date and a man whose death
     * precedes the birth are not part of the cohort. The mean is (5 * 80) / 7
     * and the cohort size is seven.
     */
    #[Test]
    public function averageLifespanBySexAndCenturyCountsADeathBeforeTheFirstBirthday(): void
    {
        $tree   = $this->importFixtureTree('life-span-infant-deaths.ged');
        $result = self::lifeSpanRepository($tree)->averageLifespanBySexAndCentury();

        self::assertSame(['19th cent.'], $result->categories);

        $male = PayloadNarrowing::seriesAt($result, 0);

        self::assertSame([57.1], $male->values);
        self::assertSame(['57.1 years (n = 7)'], $male->tooltips);
    }

    /**
     * The box plot takes the same cohort: the two lifespans of zero whole years
     * are two of the seven values, not left out.
     */
    #[Test]
    public function deathAgeDistributionByCenturyCountsADeathBeforeTheFirstBirthday(): void
    {
        $tree   = $this->importFixtureTree('life-span-infant-deaths.ged');
        $result = self::lifeSpanRepository($tree)->deathAgeDistributionByCentury();

        self::assertCount(1, $result);
        self::assertSame(19, $result[0]['century']);
        self::assertSame(7, $result[0]['n']);

        $values = $result[0]['values'];
        sort($values);

        self::assertSame([0, 0, 80, 80, 80, 80, 80], $values);
    }

    /**
     * The age histogram keeps a death on the day of birth and a year-only
     * birth and death in the same year as lifespans of zero whole years. The
     * fixture holds one birth cohort of thirty: twenty-eight who died after
     * eighty years, a newborn who died on the day of birth and a woman with
     * only a birth year and a death year of 1900.
     */
    #[Test]
    public function ageAtDeathDistributionCountsZeroYearLifespans(): void
    {
        $tree   = $this->importFixtureTree('life-span-zero-year-deaths.ged');
        $result = self::lifeSpanRepository($tree)->ageAtDeathDistribution();

        PayloadNarrowing::assertValueAt(2, $result, '0–9', 'the newborn and the year-only pair both sit in the youngest band');
        PayloadNarrowing::assertValueAt(28, $result, '80–89', 'the other twenty-eight keep their band');
        self::assertSame(30, array_sum($result));
    }

    /**
     * The survival curve keeps the two zero-year lifespans in the cohort size,
     * so the share at age ten is twenty-eight of thirty and every series starts
     * at the full cohort.
     */
    #[Test]
    public function survivalFunctionByCenturyCountsZeroYearLifespansInTheCohort(): void
    {
        $tree   = $this->importFixtureTree('life-span-zero-year-deaths.ged');
        $result = self::lifeSpanRepository($tree)->survivalFunctionByCentury();

        self::assertCount(1, $result->series);

        $values = PayloadNarrowing::seriesAt($result, 0)->values;

        PayloadNarrowing::assertValueAt(100.0, $values, 0, 'all thirty are alive at age 0');
        self::assertEqualsWithDelta(93.3, $values[1] ?? self::fail('Expected the value at age 10'), 0.1, 'age 10: 28 of 30 reached');
        self::assertEqualsWithDelta(93.3, $values[8] ?? self::fail('Expected the value at age 80'), 0.1, 'age 80: 28 of 30 reached');
        PayloadNarrowing::assertValueAt(0.0, $values, 9, 'age 90: nobody reached it');
    }

    /**
     * The population pyramid puts the newborn (male) and the year-only pair
     * (female) into the youngest band of their birth century, next to the
     * fourteen men and fourteen women of the eighty-year band.
     */
    #[Test]
    public function deathsByCenturyAgeBandSexBinsZeroYearLifespansIntoTheYoungestBand(): void
    {
        $tree   = $this->importFixtureTree('life-span-zero-year-deaths.ged');
        $result = self::lifeSpanRepository($tree)->deathsByCenturyAgeBandSex();

        self::assertSame(['19th cent.'], $result->groups);

        $column = $result->data[0] ?? self::fail('Expected a 19th-century column');

        PayloadNarrowing::assertValueAt(['left' => 1, 'right' => 1], $column, 10, 'youngest band: the newborn and the year-only pair');
        PayloadNarrowing::assertValueAt(['left' => 14, 'right' => 14], $column, 2, '80–89 band');
        self::assertSame(30, $this->columnTotal($column));
    }

    /**
     * `averageLifespanBySexAndCentury` runs the same BirthDeath pairs through a
     * per-sex aggregation, so the same BET..AND / FROM..TO doubling pathology
     * would inflate either the male or female cohort count. The fixture splits
     * sexes alternately across the 30 controls (15 male + 15 female) and adds
     * one male BET..AND BIRT plus one female FROM..TO DEAT, so each sex cohort
     * must land at exactly 16. The tooltip carries the cohort size in its `n =
     * …` suffix — we assert it directly to surface a regression at the per-sex
     * layer.
     */
    #[Test]
    public function averageLifespanBySexAndCenturyDedupsBetweenAndFromToDoubleRows(): void
    {
        $tree   = $this->importFixtureTree('life-span-edge-cases.ged');
        $result = self::lifeSpanRepository($tree)->averageLifespanBySexAndCentury();

        self::assertCount(1, $result->categories, 'only the 19th-century cohort qualifies');
        self::assertSame('19th cent.', $result->categories[0]);

        $maleTooltip = PayloadNarrowing::seriesAt($result, 0)->tooltips[0]
            ?? self::fail('Expected a male-cohort tooltip');
        self::assertStringContainsString(
            'n = 16',
            $maleTooltip,
            '15 male controls + 1 BET..AND male = 16 unique men',
        );
        $femaleTooltip = PayloadNarrowing::seriesAt($result, 1)->tooltips[0]
            ?? self::fail('Expected a female-cohort tooltip');
        self::assertStringContainsString(
            'n = 16',
            $femaleTooltip,
            '15 female controls + 1 FROM..TO female = 16 unique women',
        );
    }

    /**
     * `survivalFunctionByCentury` is the third cohort method that rides on
     * `aggregatedPairColumns()`; without a dedup-specific test the GROUP BY on
     * this path could silently regress while the other two assertions stay
     * green. The 19th-century cohort post-aggregation has 32 individuals (= 30
     * controls + 1 BET..AND BIRT + 1 FROM..TO DEAT) and clears the
     * `MIN_COHORT_SIZE_SURVIVAL = 30` floor, so the series is emitted. The
     * tooltip text embeds the cohort denominator (`of %s individuals reached
     * this age`) and is the only public surface that exposes the cohort size —
     * we assert `of 32 individuals` to lock the dedup on this third call site.
     */
    #[Test]
    public function survivalFunctionByCenturyDedupsBetweenAndFromToDoubleRows(): void
    {
        $tree   = $this->importFixtureTree('life-span-edge-cases.ged');
        $result = self::lifeSpanRepository($tree)->survivalFunctionByCentury();

        self::assertCount(1, $result->series, 'only the 19th-century cohort clears MIN_COHORT_SIZE_SURVIVAL = 30');
        self::assertSame('19th cent.', $result->series[0]->name);

        $cohortTooltip = $result->series[0]->tooltips[0]
            ?? self::fail('Expected a cohort tooltip');
        self::assertStringContainsString(
            'of 32 individuals',
            $cohortTooltip,
            '30 controls + 1 BET..AND + 1 FROM..TO = 32 unique individuals; without dedup the cohort climbs to 34',
        );
    }

    /**
     * The population-pyramid payload bins each BIRT+DEAT individual into its
     * birth century, its 10-year age-at-death band and its sex. The bands axis
     * is the full oldest-first range; the centuries axis lists only populated
     * cohorts in chronological order. population-pyramid.ged places two 100+
     * deaths in the 17th century (one per sex), a 70–79 pair plus a 50–59 male
     * and a 0–9 female in the 19th, and a 0–9 male plus a 90–99 female in the
     * 20th.
     */
    #[Test]
    public function deathsByCenturyAgeBandSexBinsBySexBandAndCentury(): void
    {
        $tree   = $this->importFixtureTree('population-pyramid.ged');
        $result = self::lifeSpanRepository($tree)->deathsByCenturyAgeBandSex();

        // Centuries axis: only populated cohorts, chronological order.
        self::assertSame(['17th cent.', '19th cent.', '20th cent.'], $result->groups);

        // Bands axis: full 11-band range, oldest first so the pyramid base
        // (youngest) sits at the bottom.
        self::assertCount(11, $result->bands);
        self::assertSame('100+', $result->bands[0]);
        self::assertSame('0–9', $result->bands[10]);

        // 17th century: one male + one female centenarian.
        $seventeenth = $result->data[0] ?? self::fail('Expected a 17th-century column');
        PayloadNarrowing::assertValueAt(['left' => 1, 'right' => 1], $seventeenth, 0, '17th c. 100+ band');
        self::assertSame(2, $this->columnTotal($seventeenth), '17th c. carries exactly two deaths');

        // 19th century: 70–79 pair, 50–59 male, 0–9 female.
        $nineteenth = $result->data[1] ?? self::fail('Expected a 19th-century column');
        PayloadNarrowing::assertValueAt(['left' => 1, 'right' => 1], $nineteenth, 3, '19th c. 70–79 band');
        PayloadNarrowing::assertValueAt(['left' => 1, 'right' => 0], $nineteenth, 5, '19th c. 50–59 band (male only)');
        PayloadNarrowing::assertValueAt(['left' => 0, 'right' => 1], $nineteenth, 10, '19th c. 0–9 band (female only)');

        // 20th century: 0–9 male, 90–99 female.
        $twentieth = $result->data[2] ?? self::fail('Expected a 20th-century column');
        PayloadNarrowing::assertValueAt(['left' => 1, 'right' => 0], $twentieth, 10, '20th c. 0–9 band (male only)');
        PayloadNarrowing::assertValueAt(['left' => 0, 'right' => 1], $twentieth, 1, '20th c. 90–99 band (female only)');
    }

    /**
     * Individuals with an unknown / unrecorded sex and living individuals (no
     * DEAT) never enter the pyramid: only the eight M/F deceased of
     * population-pyramid.ged are counted, so the unknown-sex 19th-century death
     * and the living 20th-century male leave the totals at eight.
     */
    #[Test]
    public function deathsByCenturyAgeBandSexExcludesUnknownSexAndLiving(): void
    {
        $tree   = $this->importFixtureTree('population-pyramid.ged');
        $result = self::lifeSpanRepository($tree)->deathsByCenturyAgeBandSex();

        $total = 0;

        foreach ($result->data as $column) {
            $total += $this->columnTotal($column);
        }

        self::assertSame(8, $total, 'unknown-sex and living individuals are excluded');
    }

    /**
     * A tree without a single computable BIRT+DEAT pair yields empty axes so the
     * widget renders its empty state instead of an axis of zero-height bars.
     */
    #[Test]
    public function deathsByCenturyAgeBandSexReturnsEmptyAxesWithoutDeaths(): void
    {
        $tree   = $this->importFixtureTree('empty-marriages.ged');
        $result = self::lifeSpanRepository($tree)->deathsByCenturyAgeBandSex();

        self::assertSame([], $result->groups);
        self::assertSame([], $result->bands);
        self::assertSame([], $result->data);
    }

    /**
     * Locks the age-band cut points so a future change to the bucketing maths
     * can't silently shift a death into the wrong band. population-pyramid-bands.ged
     * places five male 20th-century deaths just past each boundary: 0.5y and
     * 9.5y both fall in 0–9, 10.5y in 10–19, 99.5y in 90–99, and 100.5y in the
     * 100+ overflow.
     */
    #[Test]
    public function deathsByCenturyAgeBandSexBucketsAtBandBoundaries(): void
    {
        $tree   = $this->importFixtureTree('population-pyramid-bands.ged');
        $result = self::lifeSpanRepository($tree)->deathsByCenturyAgeBandSex();

        self::assertSame(['20th cent.'], $result->groups);

        $column = $result->data[0] ?? self::fail('Expected a 20th-century column');
        // bands are oldest-first: [100+, 90–99, 80–89, 70–79, …, 10–19, 0–9].
        PayloadNarrowing::assertValueAt(['left' => 1, 'right' => 0], $column, 0, '100.5y → 100+ overflow');
        PayloadNarrowing::assertValueAt(['left' => 1, 'right' => 0], $column, 1, '99.5y → 90–99');
        PayloadNarrowing::assertValueAt(['left' => 1, 'right' => 0], $column, 9, '10.5y → 10–19');
        PayloadNarrowing::assertValueAt(['left' => 2, 'right' => 0], $column, 10, '0.5y and 9.5y → 0–9');

        // Bands 80–89 … 20–29 stay empty.
        foreach ([2, 3, 4, 5, 6, 7, 8] as $emptyBand) {
            PayloadNarrowing::assertValueAt(['left' => 0, 'right' => 0], $column, $emptyBand);
        }
    }

    /**
     * eventHeatmapByPeriodMonth('BIRT') bins every dated birth into its 25-year
     * period row and calendar-month column. The fixture's births land in the
     * 1900 period (two in January 1901, one in July 1905) and the 1925 period
     * (two in December, 1925 and 1928); the column axis is the twelve month
     * names abbreviated to three characters, January first.
     */
    #[Test]
    public function eventHeatmapByPeriodMonthBinsBirthsByPeriodAndMonth(): void
    {
        $tree   = $this->importFixtureTree('event-heatmap.ged');
        $result = self::lifeSpanRepository($tree)->eventHeatmapByPeriodMonth('BIRT');

        self::assertSame(['1900', '1925'], $result->rows);

        // Twelve abbreviated month columns, January first and December last.
        self::assertCount(12, $result->cols);
        self::assertSame('Jan', $result->cols[0]);
        self::assertSame('Dec', $result->cols[11]);

        // The full month names ride alongside for the tooltip.
        self::assertCount(12, $result->colTitles);
        self::assertSame('January', $result->colTitles[0]);
        self::assertSame('December', $result->colTitles[11]);

        // 1900 period: January (index 0) carries two births, July (index 6) one.
        $period1900 = $result->values[0] ?? self::fail('Expected the 1900 period row');
        PayloadNarrowing::assertValueAt(2, $period1900, 0, '1900 period January holds I1 + I2');
        PayloadNarrowing::assertValueAt(1, $period1900, 6, '1900 period July holds I3');

        // 1925 period: December (index 11) carries two births.
        $period1925 = $result->values[1] ?? self::fail('Expected the 1925 period row');
        PayloadNarrowing::assertValueAt(2, $period1925, 11, '1925 period December holds I4 + I5');

        // Five dated births land in the matrix; the year-only birth is excluded.
        self::assertSame(5, $this->matrixTotal($result->values));
    }

    /**
     * One birth recorded as Julian December and Gregorian January belongs in
     * January of the 1900 period, never in the 1875 period or both periods.
     */
    #[Test]
    public function eventHeatmapByPeriodMonthKeepsASameDayCrossCalendarBirthInOneBucket(): void
    {
        $tree   = $this->importFixtureTree('same-day-cross-calendar-birth.ged');
        $result = self::lifeSpanRepository($tree)->eventHeatmapByPeriodMonth('BIRT');

        self::assertSame(['1900'], $result->rows);

        $period = $result->values[0] ?? self::fail('Expected the 1900 period row');
        PayloadNarrowing::assertValueAt(1, $period, 0, 'January holds the same-day birth.');
        self::assertSame(1, $this->matrixTotal($result->values));
    }

    /**
     * A birth that names only a Hebrew year has no month and is left out of the
     * matrix, although the conversion of its julian day would give it one.
     */
    #[Test]
    public function eventHeatmapByPeriodMonthLeavesOutAMonthLessBirthOfAnotherCalendar(): void
    {
        $tree   = $this->importFixtureTree('month-less-hebrew-birth.ged');
        $result = self::lifeSpanRepository($tree)->eventHeatmapByPeriodMonth('BIRT');

        self::assertSame(1, $this->matrixTotal($result->values));
    }

    /**
     * A 25-year period with no recorded event between two that do carry one
     * survives as an all-zero row, so a gap in the records reads as a blank band
     * rather than collapsing the axis. The future fixture's births fall in the
     * 1900 and 1950 periods, leaving the 1925 period empty between them.
     */
    #[Test]
    public function eventHeatmapByPeriodMonthKeepsInnerGapAsZeroRow(): void
    {
        $tree   = $this->importFixtureTree('event-heatmap-future.ged');
        $result = self::lifeSpanRepository($tree)->eventHeatmapByPeriodMonth('BIRT');

        PayloadNarrowing::assertValueAt('1925', $result->rows, 1);
        PayloadNarrowing::assertValueAt(array_fill(0, 12, 0), $result->values, 1, '1925 period is an all-zero band');
    }

    /**
     * A date carrying only a year (no month) is dropped from the matrix: it
     * cannot be placed in a month column. The fixture's I6 has a year-only birth
     * (1922) and a year-only death (1975), so neither the births nor the deaths
     * heatmap counts it — the births matrix totals five, not six.
     */
    #[Test]
    public function eventHeatmapByPeriodMonthExcludesYearOnlyDates(): void
    {
        $tree       = $this->importFixtureTree('event-heatmap.ged');
        $repository = self::lifeSpanRepository($tree);

        // The year-only 1922 birth falls in the 1900 period; excluded, that row
        // carries only the three dated births (two January, one July).
        $births      = $repository->eventHeatmapByPeriodMonth('BIRT');
        $birthsFirst = $births->values[0] ?? self::fail('Expected the 1900 period birth row');
        self::assertSame(3, array_sum($birthsFirst), '1900 period holds only the three dated births');

        // The year-only 1975 death would have seeded the 1975 period; instead the
        // deaths matrix totals four dated events.
        $deaths = $repository->eventHeatmapByPeriodMonth('DEAT');
        self::assertSame(4, $this->matrixTotal($deaths->values), 'four dated deaths, year-only excluded');
    }

    /**
     * BCE births fold into negative period rows the axis labels with the era
     * marker. event-heatmap-bce.ged seeds four 1st-century-BCE births that the
     * 25-year base period groups into the 100-BCE band (two January births, I1
     * + I2 at 90 / 80 B.C., years 76–100 BCE) and the 75-BCE band (July I3 at 60
     * B.C., December I4 at 51 B.C., years 51–75 BCE). The span is tight, so the
     * period stays at the base width and the rows read "100 BCE" / "75 BCE",
     * oldest first. A regression that re-introduced the `d_year > 0` exclusion
     * would return an empty matrix.
     */
    #[Test]
    public function eventHeatmapByPeriodMonthIncludesBceDatesWithEraLabels(): void
    {
        $tree   = $this->importFixtureTree('event-heatmap-bce.ged');
        $result = self::lifeSpanRepository($tree)->eventHeatmapByPeriodMonth('BIRT');

        self::assertSame(['100 BCE', '75 BCE'], $result->rows);
        self::assertSame(25, $result->periodYears, 'a tight span keeps the base period');
        $bce100 = $result->values[0] ?? self::fail('Expected the 100-BCE period row');
        PayloadNarrowing::assertValueAt(2, $bce100, 0, '100-BCE period January holds I1 + I2');
        $bce75 = $result->values[1] ?? self::fail('Expected the 75-BCE period row');
        PayloadNarrowing::assertValueAt(1, $bce75, 6, '75-BCE period July holds I3');
        PayloadNarrowing::assertValueAt(1, $bce75, 11, '75-BCE period December holds I4');
        self::assertSame(4, $this->matrixTotal($result->values));
    }

    /**
     * A span too wide for the 25-year base period widens up the ladder so the
     * matrix stays legible. event-heatmap-wide.ged seeds six births a century
     * apart from 1500 to 2000 — 21 rows at the base width, over the 20-row cap —
     * so the period widens to 50 years (11 dense rows, 1500…2000 in 50-year
     * steps). Every birth is still counted; the widening merges, never drops.
     */
    #[Test]
    public function eventHeatmapByPeriodMonthWidensThePeriodForAWideSpan(): void
    {
        $tree   = $this->importFixtureTree('event-heatmap-wide.ged');
        $result = self::lifeSpanRepository($tree)->eventHeatmapByPeriodMonth('BIRT');

        self::assertCount(11, $result->rows, 'eleven 50-year rows, not twenty-one 25-year rows');
        self::assertSame('1500', $result->rows[0]);
        self::assertSame('1550', $result->rows[1], 'rows step by the widened 50-year period');
        self::assertSame('2000', $result->rows[10]);
        self::assertSame(6, $this->matrixTotal($result->values), 'all six births counted, none dropped');
        self::assertSame(50, $result->periodYears, 'the payload names the widened period');
    }

    /**
     * A tree straddling the Common-Era boundary keeps its BCE and CE events in
     * SEPARATE rows even near year 0: the period floor sends a near-zero BCE
     * year to a negative (era-marked) period, not the CE-side period 0.
     * event-heatmap-straddle.ged seeds one March birth in 10 B.C. and one June
     * birth in 10 C.E. — both within a period of year 0, where a toward-zero
     * fold would have merged them into a single unmarked "0" row. The floor
     * instead yields the "25 BCE" band (years 1–25 BCE) and the "0" band (years
     * 1–24 CE), each carrying its own birth.
     */
    #[Test]
    public function eventHeatmapByPeriodMonthKeepsBceAndCeApartAcrossYearZero(): void
    {
        $tree   = $this->importFixtureTree('event-heatmap-straddle.ged');
        $result = self::lifeSpanRepository($tree)->eventHeatmapByPeriodMonth('BIRT');

        self::assertSame(['25 BCE', '0'], $result->rows);
        $bce25 = $result->values[0] ?? self::fail('Expected the 25-BCE period row');
        PayloadNarrowing::assertValueAt(1, $bce25, 2, '25-BCE band holds the March 10 B.C. birth');
        $ceZero = $result->values[1] ?? self::fail('Expected the CE "0" period row');
        PayloadNarrowing::assertValueAt(1, $ceZero, 5, 'the CE "0" band holds the June 10 C.E. birth');
        self::assertSame(2, $this->matrixTotal($result->values));
    }

    /**
     * A future-dated year is excluded: webtrees stores both bounds of a
     * `BET … AND …` range as separate `dates` rows, so a `BET MAR 1900 AND MAR
     * 9999` birth would otherwise seed the dense period-fill out past the year
     * 9000 and balloon the matrix into hundreds of empty rows. The fixture's I1
     * has exactly that range; the in-range lower bound (1900 period) is kept
     * while the far-future upper bound is dropped, so the matrix ends at the
     * realistic 1950 period (I2) rather than reaching into the future.
     */
    #[Test]
    public function eventHeatmapByPeriodMonthExcludesFarFutureRangeBound(): void
    {
        $tree   = $this->importFixtureTree('event-heatmap-future.ged');
        $result = self::lifeSpanRepository($tree)->eventHeatmapByPeriodMonth('BIRT');

        // The matrix stays bounded: the 1900 through 1950 periods, not the 9000s.
        PayloadNarrowing::assertValueAt('1900', $result->rows, 0);
        PayloadNarrowing::assertValueAt('1950', $result->rows, count($result->rows) - 1);
        self::assertSame(range(1900, 1950, 25), array_map(
            static fn (string $label): int => (int) $label,
            $result->rows,
        ));

        // Only the in-range lower bound (1900 March) and the 1950 anchor count;
        // the far-future upper bound is excluded.
        self::assertSame(2, $this->matrixTotal($result->values));
    }

    /**
     * A range date whose two bounds fall in different period rows AND different
     * month columns counts the individual once in its lower-bound cell, never
     * split across both. I1 (`BET DEC 1899 AND JAN 1900`) lands once in the 1875
     * period's December column (lower bound Dec 1899); a raw per-row count would
     * also seed the 1900 period's January column from the upper-bound row. I2
     * (precise `15 MAR 1900`) anchors the 1900 period. So the matrix totals two,
     * the 1900-period January cell stays empty, and no record is double-counted.
     */
    #[Test]
    public function eventHeatmapByPeriodMonthCountsCrossPeriodRangeOnce(): void
    {
        $tree   = $this->importFixtureTree('heatmap-period-month-dedup.ged');
        $result = self::lifeSpanRepository($tree)->eventHeatmapByPeriodMonth('BIRT');

        self::assertSame(['1875', '1900'], $result->rows);
        $period1875 = $result->values[0] ?? self::fail('Expected the 1875 period row');
        PayloadNarrowing::assertValueAt(1, $period1875, 11, 'I1 lands once in the 1875 period December');
        $period1900 = $result->values[1] ?? self::fail('Expected the 1900 period row');
        PayloadNarrowing::assertValueAt(1, $period1900, 2, 'I2 anchors the 1900 period March');
        PayloadNarrowing::assertValueAt(0, $period1900, 0, 'No January leak from I1 upper bound into the 1900 period');
        self::assertSame(2, $this->matrixTotal($result->values), 'Two individuals, not three dates rows');
    }

    /**
     * eventHeatmapByPeriodMonth('DEAT') bins dated deaths the same way over the
     * DEAT axis. The fixture's deaths fall in the 1950 period (two in March,
     * 1970 and 1972) and the 1975 period (one December 1980, one January 1990).
     */
    #[Test]
    public function eventHeatmapByPeriodMonthBinsDeathsByPeriodAndMonth(): void
    {
        $tree   = $this->importFixtureTree('event-heatmap.ged');
        $result = self::lifeSpanRepository($tree)->eventHeatmapByPeriodMonth('DEAT');

        self::assertSame(['1950', '1975'], $result->rows);

        $period1950 = $result->values[0] ?? self::fail('Expected the 1950 period row');
        PayloadNarrowing::assertValueAt(2, $period1950, 2, '1950 period March holds I1 + I2');
        $period1975 = $result->values[1] ?? self::fail('Expected the 1975 period row');
        PayloadNarrowing::assertValueAt(1, $period1975, 11, '1975 period December holds I3');
        PayloadNarrowing::assertValueAt(1, $period1975, 0, '1975 period January holds I4');

        self::assertSame(4, $this->matrixTotal($result->values));
    }

    /**
     * A tree without a single dated event of the requested fact returns empty
     * axes so the partial can render its placeholder instead of an empty grid.
     * The fixture records no deaths, so the DEAT heatmap collapses to empty.
     */
    #[Test]
    public function eventHeatmapByPeriodMonthReturnsEmptyAxesWithoutEvents(): void
    {
        $tree   = $this->importFixtureTree('empty-marriages.ged');
        $result = self::lifeSpanRepository($tree)->eventHeatmapByPeriodMonth('DEAT');

        self::assertSame([], $result->rows);
        self::assertSame([], $result->cols);
        self::assertSame([], $result->colTitles);
        self::assertSame([], $result->values);
    }

    /**
     * Every per-birth-century LifeSpan metric folds BCE (negative) birth years
     * into negative centuries instead of dropping them. life-span-bce.ged seeds
     * 36 individuals (18 male, 18 female) all born AND deceased in the 1st
     * century BCE, with lifespans varied enough to clear both the ordinary
     * cohort floor (5) and the survival-curve floor (30). A regression that
     * re-introduces the `birth_year <= 0` guard in the shared cohort decoder
     * would drop the whole population and collapse every one of these four
     * surfaces back to its empty state.
     */
    #[Test]
    public function perCenturyMetricsBucketBceBirthsIntoNegativeCenturies(): void
    {
        $tree       = $this->importFixtureTree('life-span-bce.ged');
        $repository = self::lifeSpanRepository($tree);
        $bceCentury = -1;
        $bceLabel   = CenturyName::compactLabel($bceCentury);

        // Box-plot distribution: a single negative-century cohort of all 36.
        $distribution = $repository->deathAgeDistributionByCentury();
        self::assertCount(1, $distribution, 'Only the 1st-century-BCE cohort exists');
        self::assertSame($bceCentury, $distribution[0]['century']);
        self::assertSame(36, $distribution[0]['n']);

        // Sex/century means: one BCE category, both sexes above the floor.
        $means = $repository->averageLifespanBySexAndCentury();
        self::assertSame([$bceLabel], $means->categories);
        $maleTooltip = PayloadNarrowing::seriesAt($means, 0)->tooltips[0]
            ?? self::fail('Expected a male-cohort tooltip');
        self::assertStringContainsString('n = 18', $maleTooltip);
        $femaleTooltip = PayloadNarrowing::seriesAt($means, 1)->tooltips[0]
            ?? self::fail('Expected a female-cohort tooltip');
        self::assertStringContainsString('n = 18', $femaleTooltip);

        // Survival curve: the BCE cohort (n=36) clears the 30-sample floor.
        $survival = $repository->survivalFunctionByCentury();
        self::assertCount(1, $survival->series);
        self::assertSame($bceLabel, $survival->series[0]->name);
        $survivalValues = $survival->series[0]->values;
        PayloadNarrowing::assertValueAt(100.0, $survivalValues, 0, 'Everyone is alive at the age-0 anchor');
        // Discriminator: the cohort's lifespans (30–74 years) mean nobody
        // reached the age-100 threshold, so the curve's last point is a real
        // 0.0 computed from BCE ages — not just the trivial age-0 anchor.
        PayloadNarrowing::assertValueAt(0.0, $survivalValues, 10, 'No BCE individual reached age 100');

        // Population pyramid: a single BCE column holding all 36 deaths.
        $pyramid = $repository->deathsByCenturyAgeBandSex();
        self::assertSame([$bceLabel], $pyramid->groups);
        $bceColumn = $pyramid->data[0] ?? self::fail('Expected the BCE pyramid column');
        self::assertSame(36, $this->columnTotal($bceColumn));

        // Shared-decoder side effect: the tree-wide age-at-death histogram has
        // no century axis, but it routes through the same cohort decoder, so
        // relaxing the guard also lets all 36 BCE-born deceased into their age
        // bands (previously dropped as "non-positive birth year").
        self::assertSame(36, array_sum($repository->ageAtDeathDistribution()));
    }

    /**
     * On a tree straddling the Common-Era boundary the per-century fold orders
     * the negative (BCE) century AHEAD of the positive (CE) one and inserts no
     * degenerate century-0 cohort between them. life-span-bce-ce.ged seeds 6
     * deceased born in the 1st century BCE and 6 in the 1st century CE. The
     * box-plot keys carry the signed century directly (so we pin the integer
     * order `-1, 1`); the pyramid groups carry the rendered labels (so we pin
     * "1st cent. BCE" sorting before "1st cent.", era marker composed last).
     */
    #[Test]
    public function perCenturyMetricsOrderBceCohortsAheadOfCe(): void
    {
        $tree       = $this->importFixtureTree('life-span-bce-ce.ged');
        $repository = self::lifeSpanRepository($tree);

        $distribution = $repository->deathAgeDistributionByCentury();
        self::assertSame([-1, 1], array_map(
            static fn (array $entry): int => $entry['century'],
            $distribution,
        ));
        $bceEntry = $distribution[0] ?? self::fail('Expected the BCE century cohort');
        self::assertSame(6, $bceEntry['n']);
        $ceEntry = $distribution[1] ?? self::fail('Expected the CE century cohort');
        self::assertSame(6, $ceEntry['n']);

        self::assertSame(
            [CenturyName::compactLabel(-1), CenturyName::compactLabel(1)],
            $repository->deathsByCenturyAgeBandSex()->groups,
        );
    }

    /**
     * Births-by-decade buckets BCE births into negative decade keys (the view
     * renders them through DecadeName as "90s BCE" …). life-span-bce.ged seeds
     * 36 births across the 1st century BCE (years 61–90 B.C.), so every decade
     * key is negative, the dense range runs −90…−60 with no gaps, and the count
     * is preserved. The cumulative variant ends at the full population. A
     * regression re-excluding BCE would empty both.
     */
    #[Test]
    public function birthsByDecadeBucketsBceBirthsIntoNegativeDecades(): void
    {
        $tree       = $this->importFixtureTree('life-span-bce.ged');
        $repository = self::lifeSpanRepository($tree);

        $byDecade = $repository->birthsByDecade();
        self::assertSame([-90, -80, -70, -60], array_keys($byDecade), 'Dense BCE decade range, oldest first');
        self::assertSame(36, array_sum($byDecade), 'Every dated BCE birth counted once');

        $cumulative = $repository->cumulativeBirthsByDecade();
        self::assertSame(array_keys($byDecade), array_keys($cumulative), 'Cumulative shares the per-decade keys');
        PayloadNarrowing::assertValueAt(36, $cumulative, -60, 'Running total reaches the full population at the latest decade');
    }

    /**
     * Sum every count across a period × month value matrix.
     *
     * @param list<list<int>> $values
     */
    private function matrixTotal(array $values): int
    {
        $total = 0;

        foreach ($values as $row) {
            $total += array_sum($row);
        }

        return $total;
    }

    /**
     * Sum the left + right counts across every band of one group column.
     *
     * @param list<array{left: int, right: int}> $column
     */
    private function columnTotal(array $column): int
    {
        $total = 0;

        foreach ($column as $cell) {
            $total += $cell['left'] + $cell['right'];
        }

        return $total;
    }

    /**
     * The axis runs from the first to the last century in which either sex
     * reaches the floor. A thin century and a century without any death between
     * them are gaps, thin centuries outside them are not shown, and a sex
     * without enough deaths has no value.
     */
    #[Test]
    public function averageLifespanBySexAndCenturyShowsGapsAndNoZero(): void
    {
        $records = [];
        $person  = 0;
        $cohorts = [[1250, 'F', 4], [1250, 'M', 4], [1350, 'M', 1], [1450, 'M', 5], [1650, 'M', 4], [1650, 'F', 4], [1750, 'F', 5], [1850, 'M', 4], [1850, 'F', 4]];

        foreach ($cohorts as [$year, $sex, $count]) {
            for ($index = 0; $index < $count; ++$index, ++$person) {
                $death     = $year + 40;
                $records[] = "0 @I{$person}@ INDI\n1 SEX {$sex}\n1 BIRT\n2 DATE 1 JAN {$year}\n1 DEAT\n2 DATE 1 JUL {$death}\n";
            }
        }

        $tree   = $this->importGedcomTree('lifespan-gap', "0 HEAD\n1 CHAR UTF-8\n" . implode('', $records) . "0 TRLR\n");
        $result = self::lifeSpanRepository($tree)->averageLifespanBySexAndCentury();

        self::assertSame(['15th cent.', '16th cent.', '17th cent.', '18th cent.'], $result->categories);

        $male   = PayloadNarrowing::seriesAt($result, 0);
        $female = PayloadNarrowing::seriesAt($result, 1);

        self::assertSame([40.0, null, null, null], $male->values);
        self::assertSame([null, null, null, 40.0], $female->values);
        self::assertSame('no data (n < 5)', $male->tooltips[1] ?? null);
        self::assertSame('no data (n < 5)', $female->tooltips[2] ?? null);
    }

    /**
     * People without a recorded death stay out of the average lifespan and of the
     * survival curve, although they belong to the same birth century.
     */
    #[Test]
    public function lifespanByCenturyUsesRecordedDeathsRatherThanTheWholeBirthCohort(): void
    {
        $records = [];
        $person  = 0;

        foreach ([[1850, 1925, 30], [1980, 2000, 30], [1980, null, 50]] as [$birth, $death, $count]) {
            for ($index = 0; $index < $count; ++$index, ++$person) {
                $record = "0 @I{$person}@ INDI\n1 SEX M\n1 BIRT\n2 DATE 1 JAN {$birth}\n";

                if ($death !== null) {
                    $record .= "1 DEAT\n2 DATE 1 JAN {$death}\n";
                }

                $records[] = $record;
            }
        }

        $tree       = $this->importGedcomTree('lifespan-recorded-deaths', "0 HEAD\n1 CHAR UTF-8\n" . implode('', $records) . "0 TRLR\n");
        $repository = self::lifeSpanRepository($tree);
        $survival   = $repository->survivalFunctionByCentury();
        $mean       = $repository->averageLifespanBySexAndCentury();

        $older  = PayloadNarrowing::seriesAt($survival, 0);
        $recent = PayloadNarrowing::seriesAt($survival, 1);
        $male   = PayloadNarrowing::seriesAt($mean, 0);

        self::assertSame('19th cent.', $older->name);
        self::assertSame('20th cent.', $recent->name);
        PayloadNarrowing::assertValueAt(100.0, $older->values, 5, 'All recorded deaths in the older cohort reached age 50.');
        PayloadNarrowing::assertValueAt(0.0, $recent->values, 5, 'Only the 30 recorded deaths enter the recent denominator.');
        self::assertSame(['19th cent.', '20th cent.'], $mean->categories);
        self::assertSame([75.0, 20.0], $male->values);
    }

    /**
     * The cards that compare birth centuries leave out the century that is still
     * running, whose recorded deaths are early ones only, although its cohort
     * reaches every floor. The year before its first one belongs to the century
     * before it, and a birth in a later century is a typing error. The histogram
     * across all centuries keeps everybody.
     */
    #[Test]
    public function theCenturyCardsLeaveOutTheRunningCentury(): void
    {
        $firstYear = (intdiv(getdate()['year'] - 1, 100) * 100) + 1;
        $records   = '';
        $person    = 0;

        foreach ([$firstYear - 1, $firstYear, $firstYear + 100] as $year) {
            for ($index = 0; $index < 30; ++$index, ++$person) {
                $sex = ($index % 2) === 0 ? 'M' : 'F';
                $records .= "0 @I{$person}@ INDI\n1 SEX {$sex}\n1 BIRT\n2 DATE 1 JAN {$year}\n1 DEAT\n2 DATE 1 JAN {$year}\n";
            }
        }

        $tree       = $this->importGedcomTree('running-century', "0 HEAD\n1 CHAR UTF-8\n" . $records . "0 TRLR\n");
        $repository = self::lifeSpanRepository($tree);
        $closed     = intdiv($firstYear - 1, 100);
        $label      = CenturyName::compactLabel($closed);

        self::assertSame([$closed], array_column($repository->deathAgeDistributionByCentury(), 'century'));
        self::assertSame([$label], $repository->averageLifespanBySexAndCentury()->categories);
        self::assertSame([$label], array_column($repository->survivalFunctionByCentury()->series, 'name'));
        self::assertSame([$label], $repository->deathsByCenturyAgeBandSex()->groups);
        self::assertSame(90, array_sum($repository->ageAtDeathDistribution()));
    }

    /**
     * The five cards that tally the birth and death pairs read them once
     * between them. Every card after the first costs no query, and each card
     * gives on a shared repository what it gives on a repository of its own.
     */
    #[Test]
    public function theCardsOfTheBirthAndDeathPairsReadThemOnlyOnce(): void
    {
        $tree       = $this->importFixtureTree('life-span.ged');
        $repository = self::lifeSpanRepository($tree);

        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();

        $distribution = $repository->ageAtDeathDistribution();
        $afterFirst   = count(DB::connection()->getQueryLog());
        $byCentury    = $repository->deathAgeDistributionByCentury();
        $survival     = $repository->survivalFunctionByCentury();
        $mean         = $repository->averageLifespanBySexAndCentury();
        $pyramid      = $repository->deathsByCenturyAgeBandSex();
        $afterAll     = count(DB::connection()->getQueryLog());

        DB::connection()->disableQueryLog();

        self::assertGreaterThan(0, $afterFirst);
        self::assertSame($afterFirst, $afterAll);
        self::assertSame(self::lifeSpanRepository($tree)->ageAtDeathDistribution(), $distribution);
        self::assertSame(self::lifeSpanRepository($tree)->deathAgeDistributionByCentury(), $byCentury);
        self::assertEquals(self::lifeSpanRepository($tree)->survivalFunctionByCentury(), $survival);
        self::assertEquals(self::lifeSpanRepository($tree)->averageLifespanBySexAndCentury(), $mean);
        self::assertEquals(self::lifeSpanRepository($tree)->deathsByCenturyAgeBandSex(), $pyramid);
    }

    /**
     * The two cards that split the lifespans by sex count only individuals
     * recorded as male or female, so a tree without a recorded sex leaves both
     * empty although its birth and death pairs are complete.
     */
    #[Test]
    public function theSexCardsLeaveOutIndividualsWithoutARecordedSex(): void
    {
        $tree       = $this->importFixtureTree('life-span-unknown-sex.ged');
        $repository = self::lifeSpanRepository($tree);
        $mean       = $repository->averageLifespanBySexAndCentury();
        $pyramid    = $repository->deathsByCenturyAgeBandSex();

        self::assertSame([], $mean->categories);
        self::assertSame([], $mean->series);
        self::assertSame([], $pyramid->groups);
        self::assertSame([], $pyramid->data);
    }

    /**
     * A birth dated 19 DEC 1900 in the Julian and 1 JAN 1901 in the Gregorian
     * calendar names one day, so the cohort is the one of the Gregorian year.
     */
    #[Test]
    public function averageLifespanReadsADualCalendarBirthFromTheGregorianDate(): void
    {
        $people = '';

        for ($number = 1; $number <= 5; ++$number) {
            $people .= '0 @I' . $number . "@ INDI\n1 NAME A /T/\n1 SEX M\n"
                . self::eventInBothCalendars('BIRT', 1901, true)
                . "1 DEAT\n2 DATE 1 JAN 1951\n";
        }

        $tree = $this->importGedcomTree('dual-calendar-birth', "0 HEAD\n1 CHAR UTF-8\n" . $people . "0 TRLR\n");

        $payload = self::lifeSpanRepository($tree)->averageLifespanBySexAndCentury();

        self::assertSame([CenturyName::compactLabel(20)], $payload->categories);
    }
}
