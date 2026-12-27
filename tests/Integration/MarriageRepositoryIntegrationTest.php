<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Integration;

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Tree;
use Generator;
use MagicSunday\Webtrees\Statistic\Enum\MarriageEndReason;
use MagicSunday\Webtrees\Statistic\Model\Marriage\MarriageDurationExtreme;
use MagicSunday\Webtrees\Statistic\Repository\MarriageRepository;
use MagicSunday\Webtrees\Statistic\Repository\VisibleMarriageRepository;
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;
use MagicSunday\Webtrees\Statistic\Test\Support\Narrowing\PayloadNarrowing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

use function array_column;
use function array_intersect;
use function array_map;
use function array_slice;
use function array_sum;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function max;
use function range;
use function str_contains;

use const SORT_REGULAR;

/**
 * End-to-end test of {@see MarriageRepository} against a curated fixture
 * covering the four edge cases that matter:
 *
 *   F1: Anton (1850) × Berta (1853), married 1875 — both eventually
 *       deceased (1925 / 1920), so the duration ends at 1920.
 *   F2: Carl (1880) × Doris (1895), married 1925, Carl dies 1950,
 *       Doris is still living — duration ends at 1950.
 *   F3: Emil (1920) × Frieda (1915), married 1955 — both living, so
 *       the marriage has no terminating event and contributes
 *       nothing to the duration histogram.
 *
 * The remarriage-interval case uses a dedicated `remarriage-interval.ged`
 * fixture: three widowers who married again at month-band-distinct intervals
 * (Anton ~4 months, David ~8 months, Otto ~18 months) plus three
 * non-qualifying people — a divorcee, a never-remarried widow, and a man who
 * remarried while his first wife was still alive.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class MarriageRepositoryIntegrationTest extends AbstractIntegrationTestCase
{
    /**
     * The repository under test with its own readers.
     *
     * @param Tree $tree The tree the statistics are computed for
     *
     * @return MarriageRepository The repository
     */
    private function repository(Tree $tree): MarriageRepository
    {
        return new MarriageRepository($tree, new VisibleMarriageRepository($tree));
    }

    /**
     * Total husband-older + wife-older count across the two-sided age-gap
     * distribution.
     *
     * @param array<string, array{left: int, right: int}> $dist
     */
    private function ageGapTotal(array $dist): int
    {
        return array_sum(array_column($dist, 'left')) + array_sum(array_column($dist, 'right'));
    }

    /**
     * Age-at-marriage histogram surfaces each husband in the expected 5-year
     * bucket. Anton married at 25, Carl at 45, Emil at 35 — three distinct
     * buckets.
     */
    #[Test]
    public function ageAtMarriageDistributionBucketsHusbands(): void
    {
        $tree   = $this->importFixtureTree('marriage.ged');
        $result = $this->repository($tree)->ageAtMarriageDistribution('M');

        self::assertSame(1, $result['25–29'] ?? null, 'Anton (25) sits in 25-29');
        self::assertSame(1, $result['45–49'] ?? null, 'Carl (45) sits in 45-49');
        self::assertSame(1, $result['35–39'] ?? null, 'Emil (35) sits in 35-39');
        self::assertSame(3, array_sum($result));
    }

    /**
     * The age-at-marriage histogram counts each husband once and takes the last day
     * of an imprecise wedding and the first day of an imprecise birth.
     *  - F1 `MARR BET 1900 AND 1904`, born 1874: age 30 (30–34). The first day of the
     *    wedding would give 26 (25–29).
     *  - F2 `MARR 1 JAN 1910`, born 1885: age 25 (25–29).
     *  - F3 `MARR BET 1898 AND 1903`, born 1875: age 28 (25–29). The first day of the
     *    wedding would give 23 (20–24).
     *  - F4 `BIRT BET 1875 AND 1879`, `MARR 1 JAN 1905`: age 30 (30–34). The last
     *    day of the birth would give 25 (25–29).
     * F1 and F4 land in 30–34, F2 and F3 in 25–29, and 20–24 stays empty.
     */
    #[Test]
    public function ageAtMarriageDistributionCountsRangedMarriagesOnce(): void
    {
        $tree   = $this->importFixtureTree('age-at-marriage-dedup.ged');
        $result = $this->repository($tree)->ageAtMarriageDistribution('M');

        PayloadNarrowing::assertValueAt(2, $result, '25–29', 'Precise F2 and upper-bound F3 each count once');
        PayloadNarrowing::assertValueAt(2, $result, '30–34', 'F1 (ranged MARR) and F4 (ranged BIRT) bin on their extreme bound, once each');
        PayloadNarrowing::assertValueAt(0, $result, '20–24', 'No husband is split onto a lower range bound');
        self::assertSame(4, array_sum($result), 'Four husbands, each counted once');
    }

    /**
     * The duration path reads the members of the candidate families of a block
     * together before it creates the families. A read that binds more ids than
     * the largest family of this fixture, including the tree binding, cannot be
     * a single-family member lookup.
     */
    #[Test]
    public function durationDistributionReadsTheMembersOfABlockTogether(): void
    {
        $tree = $this->importFixtureTree('marriage-duration-extremes.ged');

        $familyCounts = TreeScope::table($tree, 'link')
            ->whereIn('l_type', ['HUSB', 'WIFE', 'CHIL'])
            ->groupBy('l_from')
            ->selectRaw('COUNT(*) AS member_count')
            ->get();

        $mostMembers = 0;

        foreach ($familyCounts as $family) {
            $mostMembers = max($mostMembers, RowCast::int($family, 'member_count'));
        }

        self::assertGreaterThan(0, $mostMembers, 'the fixture has family members');

        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $this->repository($tree)->durationDistribution();
            $queries = $connection->getQueryLog();
        } finally {
            $connection->disableQueryLog();
        }

        $largestRead = 0;

        foreach ($queries as $query) {
            if (str_contains((string) $query['query'], 'individuals')) {
                $largestRead = max($largestRead, count($query['bindings']));
            }
        }

        self::assertGreaterThan($mostMembers + 1, $largestRead, 'one read binds more members than any single family in the fixture');
    }

    /**
     * Duration histogram skips F3 (no end event yet) and buckets the other two
     * marriages into their decade bands. F1 1875→1920 = 45y, F2 1925→1950 =
     * 25y.
     */
    #[Test]
    public function durationDistributionExcludesOpenMarriages(): void
    {
        $tree   = $this->importFixtureTree('marriage.ged');
        $result = $this->repository($tree)->durationDistribution();

        self::assertSame(1, $result['40–49'] ?? null, 'F1 ran 45 years');
        self::assertSame(1, $result['20–29'] ?? null, 'F2 ran 25 years');
        self::assertSame(2, array_sum($result), 'F3 contributes nothing');
    }

    /**
     * A marriage with a divorce without a date has an unknown end, so it is left
     * out of the duration. In `divorce-undated.ged` F1 (`1 DIV Y`) and F2 (a
     * `1 DIV` with a place only) end at an unknown day, while both spouses
     * carry a dated death. F3 ends by the husband's death after 35 years and
     * F4, whose `1 DIVF` is no divorce, after 38 years.
     */
    #[Test]
    public function durationDistributionLeavesOutAMarriageWithAnUndatedDivorce(): void
    {
        $tree   = $this->importFixtureTree('divorce-undated.ged');
        $result = $this->repository($tree)->durationDistribution();

        self::assertSame(2, $result['30–39'] ?? null, 'F3 ran 35 years and F4 38 years');
        self::assertSame(2, array_sum($result), 'F1 and F2 end at an unknown day and contribute nothing');
    }

    /**
     * A divorce the viewer may not see does not end a marriage at an unknown day.
     * In `divorce-undated-restricted.ged` the undated divorces of F1 and F2 carry
     * `RESN confidential`. The administrator sees them, so both marriages are
     * left out. A visitor sees no divorce, so both end at the dated death of the
     * husband after 49 and 45 years.
     */
    #[Test]
    public function durationDistributionKeepsAMarriageWhoseUndatedDivorceIsHidden(): void
    {
        $tree = $this->importFixtureTree('divorce-undated-restricted.ged');

        self::assertSame(0, $this->repository($tree)->durationDistribution()['40–49'] ?? 0, 'the administrator sees both undated divorces');

        Auth::logout();

        self::assertSame(2, $this->repository($tree)->durationDistribution()['40–49'] ?? null, 'the visitor sees F1 and F2 end at a death');
    }

    /**
     * A dated divorce the viewer may not see does not end the marriage for that
     * viewer. In `divorce-undated-restricted.ged` F4 is divorced on 20 MAY 1910
     * with `RESN confidential`. The administrator sees the marriage end by that
     * divorce after 13 years. A visitor sees it end at the death of the husband
     * after 38 years, so the divorce shows neither as the end nor through the
     * duration.
     */
    #[Test]
    public function getMarriageDurationExtremesEndsAMarriageAtADeathWhenItsDivorceIsHidden(): void
    {
        $tree = $this->importFixtureTree('divorce-undated-restricted.ged');

        self::assertSame(
            ['F4', 13, MarriageEndReason::Divorce],
            $this->extremeTriples($this->repository($tree)->getMarriageDurationExtremes()['shortest'], 'years')[0] ?? null,
            'the administrator sees the divorce of F4 end the marriage',
        );

        Auth::logout();

        self::assertSame(
            [
                ['F3', 35, MarriageEndReason::Death],
                ['F4', 38, MarriageEndReason::Death],
                ['F2', 45, MarriageEndReason::Death],
            ],
            $this->extremeTriples($this->repository($tree)->getMarriageDurationExtremes()['shortest'], 'years'),
            'the visitor sees F4 end at the death of the husband',
        );
    }

    /**
     * The marriage extremes read the same durations, so a marriage with an
     * undated divorce never ranks as the longest or the shortest one.
     */
    #[Test]
    public function getMarriageDurationExtremesLeavesOutAMarriageWithAnUndatedDivorce(): void
    {
        $tree   = $this->importFixtureTree('divorce-undated.ged');
        $result = $this->repository($tree)->getMarriageDurationExtremes();

        self::assertSame(
            [
                ['F3', 35, MarriageEndReason::Death],
                ['F4', 38, MarriageEndReason::Death],
            ],
            $this->extremeTriples($result['shortest'], 'years'),
        );
        self::assertSame([], $result['longest'], 'Both remaining marriages already fill the shortest list');
    }

    /**
     * Couple age-gap histogram folds into shared magnitude bands, the side
     * decided by who is the older partner. In the fixture F1 (husband older
     * ~3y) and F2 (husband older ~15y) feed the left column, F3 (wife older
     * ~5y) the right.
     */
    #[Test]
    public function ageGapDistributionSplitsCouplesByOlderPartner(): void
    {
        $tree   = $this->importFixtureTree('marriage.ged');
        $result = $this->repository($tree)->ageGapDistribution();

        $husbandOlder = array_sum(array_column($result, 'left'));
        $wifeOlder    = array_sum(array_column($result, 'right'));

        self::assertSame(2, $husbandOlder, 'F1 + F2 — husband the older partner');
        self::assertSame(1, $wifeOlder, 'F3 — wife the older partner');

        // The husband-older ~3y couple sits on the left of the nearest band.
        $bandLow = $result['0–4'] ?? self::fail('Age-gap band 0–4 missing');
        self::assertSame(1, $bandLow['left'], 'F1 husband older ~3y');
        // The wife-older ~5y couple sits on the right of the 5–9 band.
        $bandMid = $result['5–9'] ?? self::fail('Age-gap band 5–9 missing');
        self::assertSame(1, $bandMid['right'], 'F3 wife older ~5y');
    }

    /**
     * Widowhood histogram only counts FAMs where BOTH spouses have a recorded
     * DEAT. In the fixture, only F1 qualifies: Anton died 1925, Berta died 1920
     * — a 5-year widowhood for Anton. F2 has an undated wife DEAT (Doris), F3
     * has neither spouse dated, so neither contributes. The single qualifying
     * pair lands in the 5–9 band.
     */
    #[Test]
    public function widowhoodYearsDistributionCountsOnlyFamsWithBothDeats(): void
    {
        $tree   = $this->importFixtureTree('marriage.ged');
        $result = $this->repository($tree)->widowhoodYearsDistribution();

        self::assertSame(1, $result['5–9'] ?? null, 'F1: Anton outlived Berta by 5 years');
        self::assertSame(1, array_sum($result), 'F2 + F3 contribute nothing (missing DEAT)');
    }

    /**
     * Remarriage interval after widowhood, in month bands. In the dedicated
     * fixture Anton remarries about four months after Berta's death (<6), David
     * about eight months after Emma's (6–11), and Otto about eighteen months
     * after Paula's (12–23). Three cases contribute nothing: a
     * divorce-then-remarriage (Georg, whose first wife never dies), a widow who
     * never remarried (Josef, a single marriage), and Ludwig, who remarried in
     * 1965 while his first wife was still alive (she dies in 1970, AFTER the
     * remarriage) — exercising the "previous spouse died after the next
     * marriage" guard.
     */
    #[Test]
    public function remarriageIntervalAfterWidowhoodBucketsByMonths(): void
    {
        $tree   = $this->importFixtureTree('remarriage-interval.ged');
        $result = $this->repository($tree)->remarriageIntervalDistribution();

        self::assertSame(1, $result['<6'] ?? null, 'Anton remarried ~4 months after Berta died');
        self::assertSame(1, $result['6–11'] ?? null, 'David remarried ~8 months after Emma died');
        self::assertSame(1, $result['12–23'] ?? null, 'Otto remarried ~18 months after Paula died');
        self::assertSame(
            3,
            array_sum($result),
            'Divorce-remarriage, never-remarried widow, and remarriage-before-death add nothing',
        );
    }

    /**
     * The histogram always returns the full 11-band scaffold (0–4, 5–9, ...,
     * 45–49, 50+) so the BarChart consumer renders a continuous axis even on a
     * tree with zero qualifying couples. The empty-marriages fixture carries
     * one INDI with a BIRT but no FAM, so no row qualifies.
     */
    #[Test]
    public function widowhoodYearsDistributionExposesAllBandsEvenWhenEmpty(): void
    {
        $tree   = $this->importFixtureTree('empty-marriages.ged');
        $result = $this->repository($tree)->widowhoodYearsDistribution();

        self::assertCount(11, $result, 'Always returns 11 bands (0-4 through 50+)');
        self::assertSame(0, array_sum($result));
        self::assertArrayHasKey('0–4', $result);
        self::assertArrayHasKey('50+', $result);
    }

    /**
     * `weddingsByMonth` returns the GEDCOM month-keyed counts directly: JUN ×2
     * (F1 + F3), SEP ×1 (F2).
     */
    #[Test]
    public function weddingsByMonthCountsByGedcomMonthCode(): void
    {
        $tree   = $this->importFixtureTree('marriage.ged');
        $result = $this->repository($tree)->weddingsByMonth();

        self::assertSame(2, $result['JUN'] ?? null);
        self::assertSame(1, $result['SEP'] ?? null);
    }

    /**
     * Every recorded marriage is counted, also the later marriages of a person
     * who married more than once. F3 joins two people who both married before
     * (F1 and F2), so a first-marriage-only count drops it and the month totals
     * stop matching the century totals.
     */
    #[Test]
    public function weddingsByMonthCountsEveryMarriageOfAPersonWhoMarriedTwice(): void
    {
        $tree       = $this->importFixtureTree('marriage-remarriage.ged');
        $repository = $this->repository($tree);

        self::assertSame(
            ['MAR' => 1, 'JUN' => 1, 'SEP' => 1],
            $repository->weddingsByMonth(),
        );
        self::assertSame(
            array_sum($repository->weddingsByCentury()),
            array_sum($repository->weddingsByMonth()),
        );
    }

    /**
     * `weddingsByCentury` returns the per-century count of the century tally.
     * The fixture has three marriages: F1 1875 (19th),
     * F2 1925 (20th), F3 1955 (20th). The previous implementation iterated the
     * result with `$k => $v` where $v was a `[label, count]` tuple, and the
     * `(int) $v` cast on an array silently collapsed every count to 1 — so a
     * tree with 300 weddings reported "7 recorded marriages" (the number of
     * distinct centuries, not the actual total).
     */
    #[Test]
    public function weddingsByCenturyPreservesActualCounts(): void
    {
        $tree   = $this->importFixtureTree('marriage.ged');
        $result = $this->repository($tree)->weddingsByCentury();

        self::assertSame(3, array_sum($result));
        self::assertContains(2, array_values($result), 'one century should carry the two 20th-century marriages');
    }

    /**
     * Every histogram method must survive a tree with zero marriages (no
     * families at all) and return its empty / all- zero shape — neither
     * throwing on `max()` of an empty array nor leaving partial buckets behind.
     * The acceptance criteria for issue #4 spell this out explicitly.
     *
     * The repo-owned histograms (ageAtMarriage, duration, ageGap) keep their
     * bucket scaffolding so the renderer reads the same keys on an empty tree
     * as on a populated one. The tallies (weddingsByCentury / weddingsByMonth)
     * list only the buckets that occur and so return `[]` on an empty tree,
     * which is why they are asserted only on `array_sum === 0`.
     */
    #[Test]
    public function histogramsRenderEmptyOnZeroMarriages(): void
    {
        $tree = $this->importFixtureTree('empty-marriages.ged');
        $repo = $this->repository($tree);

        self::assertSame(0, array_sum($repo->ageAtMarriageDistribution('M')));
        self::assertSame(0, array_sum($repo->ageAtMarriageDistribution('F')));
        self::assertSame(0, array_sum($repo->durationDistribution()));
        self::assertSame(0, $this->ageGapTotal($repo->ageGapDistribution()));
        self::assertSame(0, array_sum($repo->weddingsByCentury()));
        self::assertSame(0, array_sum($repo->weddingsByMonth()));
    }

    /**
     * The "sparse" companion to the zero-marriages test. The fixture has two
     * FAMs:
     *
     *  F1 — HUSB + WIFE present, NO MARR tag, NO BIRT dates → must
     *       not contribute to durationDistribution (no marriage to
     *       measure) nor ageAtMarriageDistribution (no MARR to age
     *       against) nor ageGapDistribution (no spouse BIRT dates).
     *
     *  F2 — has MARR but only the husband has BIRT → ageGapDistribution
     *       must drop the row (wife BIRT missing), ageAtMarriageDistribution
     *       must drop the wife (no BIRT), but the husband is still
     *       counted.
     *
     * The skip branches in each repo method are otherwise dead-code paths the
     * existing fixtures never exercise.
     */
    #[Test]
    public function histogramsSkipFamsWithoutMarrOrBirth(): void
    {
        $tree = $this->importFixtureTree('sparse-marriages.ged');
        $repo = $this->repository($tree);

        // F1 has no MARR → F1 contributes nothing.
        // F2 has MARR + husband BIRT 1880 + wife no BIRT.
        // Husband Bert was born 1880, married 1905 → 25 years old.
        $husbands = $repo->ageAtMarriageDistribution('M');
        self::assertSame(1, $husbands['25–29'] ?? null);
        self::assertSame(1, array_sum($husbands), 'only Bert qualifies — Anna+Berta lack BIRT');

        // No wife has a BIRT → wives histogram is empty.
        self::assertSame(0, array_sum($repo->ageAtMarriageDistribution('F')));

        // F1 has no MARR; F2 has MARR but no DIV / DEAT → no
        // terminating event → duration histogram empty.
        self::assertSame(0, array_sum($repo->durationDistribution()));

        // F1 has no spouse BIRT; F2 only has the husband's BIRT
        // → no fully-dated couple → age-gap histogram empty.
        self::assertSame(0, $this->ageGapTotal($repo->ageGapDistribution()));

        // F2's MARR 1905 lands in the 20th century.
        self::assertSame(1, array_sum($repo->weddingsByCentury()));
        // F2's MARR is in JUN.
        self::assertSame(1, $repo->weddingsByMonth()['JUN'] ?? null);
    }

    /**
     * A couple with a ranged birth counts once, with the lower bound of the range.
     *
     * Fixture `marriage-edge-cases.ged` carries four families:
     *
     * * F1 — both spouses full-date BIRT (~3 year gap),
     * * F2 — both spouses full-date BIRT (~5 year gap),
     * * F3 — husband `BET 1870 AND 1873` BIRT, wife full-date BIRT
     *        (~2 year gap from the lower bound of the range),
     * * F4 — both spouses full-date BIRT (~1 year gap; the FROM..TO
     *        DEAT on the husband is irrelevant to this histogram).
     */
    #[Test]
    public function ageGapDistributionDedupsRangedBirthRows(): void
    {
        $tree   = $this->importFixtureTree('marriage-edge-cases.ged');
        $result = $this->repository($tree)->ageGapDistribution();

        self::assertSame(
            4,
            $this->ageGapTotal($result),
            'every family counts once, F3 with its ranged birth as well',
        );

        // With the lower bound of the ranged birth of F3 every husband is the
        // older partner. The upper bound would move F3 to the wife-older side.
        self::assertSame(4, array_sum(array_column($result, 'left')), 'F1..F4 all husband-older');
        self::assertSame(0, array_sum(array_column($result, 'right')), 'no family flips to wife-older');
    }

    /**
     * A couple with a ranged death counts once, with the upper bound of the range.
     * The husband of F4 died `FROM 1945 TO 1947`, his wife has a full-date DEAT.
     */
    #[Test]
    public function widowhoodYearsDistributionDedupsRangedDeathRows(): void
    {
        $tree   = $this->importFixtureTree('marriage-edge-cases.ged');
        $result = $this->repository($tree)->widowhoodYearsDistribution();

        self::assertSame(
            4,
            array_sum($result),
            'every family counts once, F4 with its ranged death as well',
        );

        // F1 husb=1920 / wife=1915 → widowhood ~4y → "0–4".
        // F3 husb=1935 / wife=1942 → widowhood ~6y → "5–9".
        // The death of the husband of F4 counts with its last day, 31.12.1947,
        // which gives "5–9". The first day of the range would give "10–14".
        self::assertSame(1, $result['0–4'] ?? 0, 'F1 widowhood ~4 years');
        self::assertSame(2, $result['5–9'] ?? 0, 'F3 widowhood ~6 years, F4 ~7 years');
        self::assertSame(1, $result['10–14'] ?? 0, 'F2 widowhood ~10 years');
    }

    /**
     * A ranged date has two rows in the date index, so a family with one can
     * come up more than once in a query. It counts once in the histogram. In
     * marriage-edge-cases.ged the husband of F4 died FROM 1945 TO 1947.
     *
     * The histogram totals 4 (one per FAM). All four families
     * terminate via DEAT (no DIV in the fixture) so the MARR → earliest-DEAT
     * span is:
     *
     * * F1 (1880 → wife 1915) ≈ 35y → `30–39`,
     * * F2 (1885 → husband 1930) ≈ 44y → `40–49`,
     * * F3 (1895 → husband 1935) ≈ 39y → `30–39`,
     * * F4 (1905 → lower bound of the husband DEAT = 1945-01-01)
     *   ≈ 39y → `30–39`.
     *
     * The bucket-specific assertion locks the lower bound of F4's ranged
     * husband DEAT as the end of the marriage. Reading the upper bound would
     * slide the duration to ≈ 41y and push F4 into the `40–49` bucket, peeling
     * the `30–39` count from 3 to 2.
     */
    #[Test]
    public function durationDistributionDedupsRangedTerminusRows(): void
    {
        $tree   = $this->importFixtureTree('marriage-edge-cases.ged');
        $result = $this->repository($tree)->durationDistribution();

        self::assertSame(
            4,
            array_sum($result),
            'Each family counts once, including F4 with a ranged death',
        );
        self::assertSame(3, $result['30–39'] ?? 0, 'F1, F3 and F4 land in 30–39 when F4 uses the lower bound of the death range');
        self::assertSame(1, $result['40–49'] ?? 0, 'Only F2 lands in 40–49, the upper bound for F4 would add a second entry');
    }

    /**
     * Map the extremes to `[xref, magnitude, reason]` triples so order, reason
     * and the duration can be asserted without depending on the resolved label.
     * The shortest list reports days, the longest list whole years.
     *
     * @param list<MarriageDurationExtreme> $extremes
     * @param 'days'|'years'                $magnitude
     *
     * @return list<array{string, int, MarriageEndReason|null}>
     */
    private function extremeTriples(array $extremes, string $magnitude): array
    {
        return array_map(
            static fn (MarriageDurationExtreme $e): array => [
                $e->familyXref,
                $magnitude === 'days' ? $e->durationDays : $e->durationYears,
                $e->endReason,
            ],
            $extremes,
        );
    }

    /**
     * The fixture has five short marriages (F10 15d death — a divorce is
     * recorded but the husband died first, so the earlier death wins; F1 31d
     * divorce, F2 59d death, F3 182d divorce, F4 365d death), two equal-duration
     * marriages (F11 and F12, both 300d death — to exercise the tiebreak), four
     * long ones (F5 60y death, F6 55y death, F7 50y divorce, F8 40y death) and
     * one implausible 101-year span (F9). With the default top-3, the shortest
     * list is F10/F1/F2 ascending by days, the longest list is F5/F6/F7
     * descending by years (F9 is rejected by the 90-year plausibility cap). The
     * end reason is the earliest terminating event. A divorce wins when it is not
     * later than either spouse death (F1/F3/F7). F10 carries a DIV but the earlier
     * spouse death makes it a death.
     */
    #[Test]
    public function getMarriageDurationExtremesRanksShortestAndLongestWithEndReason(): void
    {
        $tree   = $this->importFixtureTree('marriage-duration-extremes.ged');
        $result = $this->repository($tree)->getMarriageDurationExtremes();

        self::assertSame(
            [
                ['F10', 15, MarriageEndReason::Death],
                ['F1', 31, MarriageEndReason::Divorce],
                ['F2', 59, MarriageEndReason::Death],
            ],
            $this->extremeTriples($result['shortest'], 'days'),
        );

        self::assertSame(
            [
                ['F5', 60, MarriageEndReason::Death],
                ['F6', 55, MarriageEndReason::Death],
                ['F7', 50, MarriageEndReason::Divorce],
            ],
            $this->extremeTriples($result['longest'], 'years'),
        );

        $shortestFirst = $result['shortest'][0] ?? self::fail('The shortest list has no first entry');
        self::assertNotSame('', $shortestFirst->label, 'The couple label must resolve, not be empty');
    }

    /**
     * The top-N is configurable per list.
     */
    #[Test]
    public function getMarriageDurationExtremesCapsEachListToTheLimit(): void
    {
        $tree   = $this->importFixtureTree('marriage-duration-extremes.ged');
        $result = $this->repository($tree)->getMarriageDurationExtremes(2);

        self::assertSame([['F10', 15, MarriageEndReason::Death], ['F1', 31, MarriageEndReason::Divorce]], $this->extremeTriples($result['shortest'], 'days'));
        self::assertSame([['F5', 60, MarriageEndReason::Death], ['F6', 55, MarriageEndReason::Death]], $this->extremeTriples($result['longest'], 'years'));
    }

    /**
     * No couple may appear in both columns. When the requested top-N exceeds the
     * number of datable marriages, every marriage ranks as a shortest one and
     * the longest list stays empty rather than repeating those same couples.
     */
    #[Test]
    public function getMarriageDurationExtremesNeverRepeatsACoupleAcrossBothLists(): void
    {
        $tree   = $this->importFixtureTree('marriage-duration-extremes.ged');
        $result = $this->repository($tree)->getMarriageDurationExtremes(100);

        $shortestXrefs = array_map(static fn (MarriageDurationExtreme $e): string => $e->familyXref, $result['shortest']);
        $longestXrefs  = array_map(static fn (MarriageDurationExtreme $e): string => $e->familyXref, $result['longest']);

        self::assertSame([], array_values(array_intersect($shortestXrefs, $longestXrefs)), 'No couple may appear in both lists');
        self::assertCount(11, $result['shortest'], 'All eleven datable marriages rank as shortest (F9 is over the plausibility cap)');
        self::assertSame([], $result['longest'], 'Nothing is left for the longest list once all couples are shown as shortest');
    }

    /**
     * Marriages of identical duration keep a reproducible order at the list
     * cutoff: the family XREF breaks the tie, so the ranking never depends on
     * database row order. F11 and F12 are both exactly 300 days; F11 sorts
     * ahead of F12 by XREF.
     */
    #[Test]
    public function getMarriageDurationExtremesBreaksEqualDurationTiesByXref(): void
    {
        $tree   = $this->importFixtureTree('marriage-duration-extremes.ged');
        $result = $this->repository($tree)->getMarriageDurationExtremes(6);

        self::assertSame(
            [
                ['F10', 15, MarriageEndReason::Death],
                ['F1', 31, MarriageEndReason::Divorce],
                ['F2', 59, MarriageEndReason::Death],
                ['F3', 182, MarriageEndReason::Divorce],
                ['F11', 300, MarriageEndReason::Death],
                ['F12', 300, MarriageEndReason::Death],
            ],
            $this->extremeTriples($result['shortest'], 'days'),
        );
    }

    /**
     * A tree with no datable marriages yields two empty lists, not an error or a
     * malformed shape — the contract the facade and view depend on.
     */
    #[Test]
    public function getMarriageDurationExtremesReturnsEmptyListsWithoutData(): void
    {
        $tree   = $this->importFixtureTree('empty-marriages.ged');
        $result = $this->repository($tree)->getMarriageDurationExtremes();

        self::assertSame(['shortest' => [], 'longest' => []], $result);
    }

    /**
     * A non-positive top-N yields two empty lists rather than dumping the whole
     * ranked set — guards the facade contract against a negative argument, where
     * a negative array_slice length would otherwise return all-but-N rows.
     */
    #[Test]
    public function getMarriageDurationExtremesReturnsEmptyListsForNonPositiveTopN(): void
    {
        $tree       = $this->importFixtureTree('marriage-duration-extremes.ged');
        $repository = $this->repository($tree);

        self::assertSame(['shortest' => [], 'longest' => []], $repository->getMarriageDurationExtremes(0));
        self::assertSame(['shortest' => [], 'longest' => []], $repository->getMarriageDurationExtremes(-1));
    }

    /**
     * A divorce date recorded before the marriage date does not end the
     * marriage and must not drop it: the marriage runs to the next terminating
     * event after the wedding (here the husband's death two years on) and is
     * labelled a death, not silently excluded.
     */
    #[Test]
    public function getMarriageDurationExtremesIgnoresADivorceDatedBeforeTheMarriage(): void
    {
        $tree   = $this->importFixtureTree('marriage-divorce-before-marriage.ged');
        $result = $this->repository($tree)->getMarriageDurationExtremes();

        self::assertCount(1, $result['shortest'], 'The marriage is kept, not dropped by the pre-marriage divorce');

        $marriage = $result['shortest'][0];

        self::assertSame('F1', $marriage->familyXref);
        self::assertSame(730, $marriage->durationDays, 'Measured to the husband death, not the earlier divorce');
        self::assertSame(MarriageEndReason::Death, $marriage->endReason);
    }

    /**
     * A family the viewer may not see leaves the marriage durations. In
     * `marriage-extremes-privacy.ged` F2 is `1 RESN confidential` and divorced
     * 15 days after the wedding. The administrator sees F2 end by that divorce.
     * A visitor sees only F1, an ordinary marriage that ends at a death after
     * 31 days.
     */
    #[Test]
    public function getMarriageDurationExtremesLeavesOutAHiddenFamily(): void
    {
        $tree = $this->importFixtureTree('marriage-extremes-privacy.ged');
        $this->hideLivingPeople($tree);

        self::assertSame(
            [
                ['F2', 15, MarriageEndReason::Divorce],
                ['F1', 31, MarriageEndReason::Death],
            ],
            $this->extremeTriples($this->repository($tree)->getMarriageDurationExtremes()['shortest'], 'days'),
            'the administrator sees both families',
        );

        Auth::logout();

        $shortest = $this->repository($tree)->getMarriageDurationExtremes()['shortest'];

        self::assertSame(
            [['F1', 31, MarriageEndReason::Death]],
            $this->extremeTriples($shortest, 'days'),
            'the hidden family F2 leaves the list for the visitor',
        );
        $listed = $shortest[0] ?? self::fail('The visitor list has no first entry');

        self::assertSame('Anton Public + Berta Public', $listed->label, 'A listed marriage carries the plain names of the couple');
    }

    /**
     * The start and the end of a marriage come from the facts the viewer may see.
     * In `marriage-end-visible-facts.ged` every couple has a wedding dated
     * 1 JAN 1900 except F4 (1960) and F12 (1910).
     *  - F1 has a visible undated divorce, a confidential one in 1910 and a
     *    visible dated divorce in 1920. An undated visible divorce does not
     *    exclude the marriage when another visible divorce is dated after the
     *    wedding.
     *  - F2 has a visible undated divorce and a confidential one in 1905.
     *  - F3 ends at the confidential death of the husband in 1930, the wife died
     *    in 1940.
     *  - F4 has a living husband, so a visitor may not see the family.
     *  - F5 has a confidential marriage fact, both spouses died in 1950.
     *  - F6 links its husband, who died in 1920, through a confidential line,
     *    the wife died in 1940.
     *  - F7 lists a wedding in 1910 before the one in 1900, both spouses died
     *    in 1950, so the earliest wedding and not the first one listed counts.
     *  - F8 is linked from its husband, who died in 1920, through a confidential
     *    family line, the wife died in 1940.
     *  - F9 married in 1900 behind a confidential fact, divorced in 1905, married
     *    again in 1910 and divorced in 1920, so a divorce before the visible
     *    wedding does not hide the later one.
     *  - F10 married in 1900 behind a confidential fact and again in 1910, its
     *    husband lists an undated death and then deaths in 1915, 1905 and 1920,
     *    the wife died in 1950, so the first death listed with a date counts, as
     *    on the webtrees pages.
     *  - F11 has a confidential divorce in 1910 and no recorded death, its
     *    spouses were born in 1870, so the family stays visible to a visitor but
     *    has no visible end.
     *  - F12 married in 1910, its husband lists a death in 1905 before one in
     *    1920 and the wife died in 1950, so the first death listed falls before
     *    the wedding and the marriage ends at the death of the wife.
     */
    #[Test]
    public function getMarriageDurationExtremesShowsTheAdministratorEveryFact(): void
    {
        $tree = $this->importFixtureTree('marriage-end-visible-facts.ged');
        $this->hideLivingPeople($tree);

        self::assertSame(
            [
                ['F2', 5, MarriageEndReason::Divorce],
                ['F9', 5, MarriageEndReason::Divorce],
                ['F1', 10, MarriageEndReason::Divorce],
                ['F11', 10, MarriageEndReason::Divorce],
                ['F10', 15, MarriageEndReason::Death],
                ['F6', 20, MarriageEndReason::Death],
                ['F8', 20, MarriageEndReason::Death],
                ['F3', 30, MarriageEndReason::Death],
                ['F12', 40, MarriageEndReason::Death],
                ['F5', 50, MarriageEndReason::Death],
                ['F7', 50, MarriageEndReason::Death],
                ['F4', 60, MarriageEndReason::Death],
            ],
            $this->extremeTriples($this->repository($tree)->getMarriageDurationExtremes(15)['shortest'], 'years'),
            'the administrator sees every fact',
        );
    }

    /**
     * A visitor reads the same fixture as the administrator above through the
     * facts webtrees shows to a visitor. F1 ends at the visible divorce and F3,
     * F6 and F8 end at the visible death of the wife. F2 has no usable end,
     * F4 is hidden, F5 has no visible wedding date and F11 has no visible end.
     */
    #[Test]
    public function getMarriageDurationExtremesShowsAVisitorOnlyTheVisibleFacts(): void
    {
        $tree = $this->importFixtureTree('marriage-end-visible-facts.ged');
        $this->hideLivingPeople($tree);

        Auth::logout();

        $shortest = $this->repository($tree)->getMarriageDurationExtremes(15)['shortest'];

        self::assertSame(
            [
                ['F10', 5, MarriageEndReason::Death],
                ['F9', 10, MarriageEndReason::Divorce],
                ['F1', 20, MarriageEndReason::Divorce],
                ['F3', 40, MarriageEndReason::Death],
                ['F6', 40, MarriageEndReason::Death],
                ['F8', 40, MarriageEndReason::Death],
                ['F12', 40, MarriageEndReason::Death],
                ['F7', 50, MarriageEndReason::Death],
            ],
            $this->extremeTriples($shortest, 'years'),
            'the visitor sees only the visible facts',
        );

        foreach ($shortest as $extreme) {
            self::assertStringNotContainsString('Emil', $extreme->label, 'The living husband of F4 does not show');
        }
    }

    /**
     * The family of a living couple is hidden from a visitor. An administrator
     * can see the same family and its dated divorce.
     */
    #[Test]
    public function getMarriageDurationExtremesLeavesOutAHiddenLivingCouple(): void
    {
        $tree = $this->importFixtureTree('marriage-extremes-privacy-living.ged');
        $this->hideLivingPeople($tree);

        self::assertSame(
            [['F1', 15, MarriageEndReason::Divorce]],
            $this->extremeTriples($this->repository($tree)->getMarriageDurationExtremes()['shortest'], 'days'),
        );

        Auth::logout();

        self::assertSame([], $this->repository($tree)->getMarriageDurationExtremes()['shortest']);
    }

    /**
     * A change that waits for approval moves the wedding from 1900 to 1910 and
     * the divorce from 1920 to 1940. The editor sees the pending record, so the
     * marriage runs 30 years. A fact that waits for deletion does not count,
     * otherwise the old wedding would give 40 years, the old divorce 10 and
     * both old facts 20.
     */
    #[Test]
    public function getMarriageDurationExtremesIgnoresFamilyFactsThatWaitForDeletion(): void
    {
        $family = static fn (string $marriage, string $divorce): string => "0 @F1@ FAM\n1 HUSB @I1@\n1 WIFE @I2@\n1 MARR\n2 DATE " . $marriage . "\n1 DIV\n2 DATE " . $divorce;

        self::assertSame(
            [['F1', 30, MarriageEndReason::Divorce]],
            $this->shortestWithPendingChange(
                [$this->pendingSpouse('I1', 'Paul', 'M', '1950'), $this->pendingSpouse('I2', 'Petra', 'F', '1950')],
                'F1',
                $family('1 JAN 1900', '1 JAN 1920'),
                $family('1 JAN 1910', '1 JAN 1940'),
            ),
        );
    }

    /**
     * A change that waits for approval moves the death of the husband from 1930
     * to 1940. The wedding was in 1900 and the wife died in 1950, so the editor
     * sees the marriage run 40 years. The old death waits for deletion and does
     * not end the marriage after 30 years.
     */
    #[Test]
    public function getMarriageDurationExtremesIgnoresADeathThatWaitsForDeletion(): void
    {
        self::assertSame(
            [['F1', 40, MarriageEndReason::Death]],
            $this->shortestWithPendingChange(
                [$this->pendingSpouse('I2', 'Petra', 'F', '1950'), "0 @F1@ FAM\n1 HUSB @I1@\n1 WIFE @I2@\n1 MARR\n2 DATE 1 JAN 1900"],
                'I1',
                $this->pendingSpouse('I1', 'Paul', 'M', '1930'),
                $this->pendingSpouse('I1', 'Paul', 'M', '1940'),
            ),
        );
    }

    /**
     * The end events of a husband married in 1900 and the marriages that follow
     * from them.
     *
     * @return iterable<string, array{string, list<array{string, int, MarriageEndReason}>}>
     */
    public static function husbandEndEvents(): iterable
    {
        $death     = "1 DEAT\n2 DATE 1 JAN 1930";
        $burial    = "1 BURI\n2 DATE 1 JAN 1935";
        $cremation = "1 CREM\n2 DATE 1 JAN 1925";

        yield 'a burial alone' => [$burial, [['F1', 35, MarriageEndReason::Death]]];
        yield 'a cremation alone' => [$cremation, [['F1', 25, MarriageEndReason::Death]]];
        yield 'a burial listed after an earlier cremation' => [$cremation . "\n" . $burial, [['F1', 35, MarriageEndReason::Death]]];
        yield 'a death listed after an earlier cremation' => [$cremation . "\n" . $death, [['F1', 30, MarriageEndReason::Death]]];
        yield 'a death without a date beside a burial' => ["1 DEAT Y\n" . $burial, [['F1', 35, MarriageEndReason::Death]]];
        yield 'a burial without a date beside a cremation' => ["1 BURI Y\n" . $cremation, [['F1', 25, MarriageEndReason::Death]]];
        yield 'a death before the wedding beside a burial' => ["1 DEAT\n2 DATE 1 JAN 1890\n" . $burial, []];
        yield 'a burial before the wedding' => ["1 BURI\n2 DATE 1 JAN 1890", []];
    }

    /**
     * A marriage without a dated death ends with the burial, otherwise with the
     * cremation. The kind of the event decides, not its date or its place in
     * the record, as on the webtrees page of the person.
     *
     * @param string                                      $events   The end events of the husband
     * @param list<array{string, int, MarriageEndReason}> $expected The marriages as triples
     */
    #[Test]
    #[DataProvider('husbandEndEvents')]
    public function getMarriageDurationExtremesFallsBackToTheBurialAndTheCremation(string $events, array $expected): void
    {
        self::assertSame(
            $expected,
            $this->extremeTriples($this->repository($this->coupleWithHusbandEvents($events))->getMarriageDurationExtremes()['shortest'], 'years'),
        );
    }

    /**
     * The wife is read like the husband, down to the last kind of event.
     */
    #[Test]
    public function getMarriageDurationExtremesReadsTheCremationOfTheWife(): void
    {
        $tree = $this->importGedcomTree(
            'marriage-cremation-wife',
            "0 HEAD\n1 CHAR UTF-8\n0 @I1@ INDI\n1 NAME Paul /Test/\n1 SEX M\n1 FAMS @F1@\n"
            . "0 @I2@ INDI\n1 NAME Petra /Test/\n1 SEX F\n1 CREM\n2 DATE 1 JAN 1935\n1 FAMS @F1@\n"
            . "0 @F1@ FAM\n1 HUSB @I1@\n1 WIFE @I2@\n1 MARR\n2 DATE 1 JAN 1900\n0 TRLR\n",
        );

        self::assertSame(
            [['F1', 35, MarriageEndReason::Death]],
            $this->extremeTriples($this->repository($tree)->getMarriageDurationExtremes()['shortest'], 'years'),
        );
    }

    /**
     * The date of the death is confidential and the burial is not. The
     * administrator sees the marriage end with the death, a visitor sees it
     * end with the burial.
     */
    #[Test]
    public function getMarriageDurationExtremesEndsAtTheBurialWhenTheDeathIsHidden(): void
    {
        $tree = $this->coupleWithHusbandEvents(
            "1 DEAT\n2 DATE 1 JAN 1930\n2 RESN confidential\n1 BURI\n2 DATE 1 JAN 1935",
        );

        self::assertSame(
            [['F1', 30, MarriageEndReason::Death]],
            $this->extremeTriples($this->repository($tree)->getMarriageDurationExtremes()['shortest'], 'years'),
        );

        Auth::logout();

        self::assertSame(
            [['F1', 35, MarriageEndReason::Death]],
            $this->extremeTriples($this->repository($tree)->getMarriageDurationExtremes()['shortest'], 'years'),
        );
    }

    /**
     * Family F1 with a wedding in 1900 and the given end events of the husband.
     * No event ends the marriage on the side of the wife.
     *
     * @param string $events The end events of the husband as GEDCOM lines
     *
     * @return Tree The imported tree
     */
    private function coupleWithHusbandEvents(string $events): Tree
    {
        return $this->importGedcomTree(
            'marriage-burial',
            "0 HEAD\n1 CHAR UTF-8\n0 @I1@ INDI\n1 NAME Paul /Test/\n1 SEX M\n1 BIRT\n2 DATE 1 JAN 1870\n" . $events . "\n1 FAMS @F1@\n"
            . "0 @I2@ INDI\n1 NAME Petra /Test/\n1 SEX F\n1 BIRT\n2 DATE 1 JAN 1875\n1 FAMS @F1@\n"
            . "0 @F1@ FAM\n1 HUSB @I1@\n1 WIFE @I2@\n1 MARR\n2 DATE 1 JAN 1900\n0 TRLR\n",
        );
    }

    /**
     * A divorce dated "before" a day leaves the length of the marriage open. It
     * ranks among the shortest by the days up to its limit, and a limit in years is
     * shown rounded up. It neither holds a record nor is one of the longest.
     */
    #[Test]
    public function aDivorceDatedBeforeADayGivesAnUpperLimit(): void
    {
        $tree = $this->couplesWithEnds([
            ['1 JAN 1925', 'BEF 1930'],
            ['1 JAN 1925', '1 JAN 1929'],
            ['1 JAN 1925', 'BEF 1 JUL 1925'],
            ['1 JAN 1925', '1 JAN 1935'],
            ['1 JUN 1925', 'BEF 1975'],
        ]);
        $repository = $this->repository($tree);
        $extremes   = $repository->getMarriageDurationExtremes(5);
        $row        = static fn (MarriageDurationExtreme $marriage): array => [
            $marriage->familyXref,
            $marriage->displayValue(),
            $marriage->displayUnit(),
            $marriage->isUpperLimit,
        ];

        self::assertSame(
            [
                ['F3', 181, 'days', true],
                ['F2', 4, 'years', false],
                ['F1', 5, 'years', true],
                ['F4', 10, 'years', false],
                ['F5', 50, 'years', true],
            ],
            array_map($row, $extremes['shortest']),
        );
        self::assertSame([MarriageEndReason::Divorce], array_unique(array_column($extremes['shortest'], 'endReason'), SORT_REGULAR));
        self::assertSame(
            [['F4', 10, 'years', false]],
            array_map($row, $repository->getMarriageDurationExtremes(1)['longest']),
        );
        self::assertSame('F4', $repository->longestMarriageRecord()?->family->xref());
        self::assertSame('F2', $repository->shortestMarriageRecord()?->family->xref());
    }

    /**
     * Only "before" turns the date of a divorce into an upper limit. Any other date
     * ends the marriage on its first day.
     *
     * @param string $divorce The date of the divorce after a wedding on 1 January 1920
     */
    #[Test]
    #[DataProvider('divorceDatesWithoutAnUpperLimit')]
    public function anotherDateOfTheDivorceGivesNoUpperLimit(string $divorce): void
    {
        $shortest = $this->repository($this->couplesWithEnds([['1 JAN 1920', $divorce]]))->getMarriageDurationExtremes(1)['shortest'];

        self::assertSame([10], array_map(static fn (MarriageDurationExtreme $marriage): int => $marriage->displayValue(), $shortest));
        self::assertSame([false], array_column($shortest, 'isUpperLimit'));
    }

    /**
     * @return Generator<string, array{string}>
     */
    public static function divorceDatesWithoutAnUpperLimit(): Generator
    {
        yield 'a year' => ['1930'];
        yield 'about a year' => ['ABT 1930'];
        yield 'after a year' => ['AFT 1930'];
        yield 'between years' => ['BET 1930 AND 1932'];
    }

    /**
     * A marriage that ends on an exact day counts up to that day. Ten years to the
     * day therefore belong to the second band.
     */
    #[Test]
    public function theDurationChartCountsAnExactEndUpToItsDay(): void
    {
        $distribution = $this->repository($this->couplesWithEnds([['1920', '1930']]))->durationDistribution();

        self::assertSame([0, 1], array_slice(array_values($distribution), 0, 2));
    }

    /**
     * The duration chart counts a marriage with an upper limit only when every
     * possible duration falls into the first band. The day of the limit itself is
     * no possible end, so ten years to the day still leave the band certain.
     *
     * @param string $divorce The date of the divorce after a wedding on 1 January 1920
     * @param int    $counted The number of marriages in the first band
     */
    #[Test]
    #[DataProvider('upperLimitsAroundTheFirstBand')]
    public function theDurationChartCountsAnUpperLimitInACertainBandOnly(string $divorce, int $counted): void
    {
        $distribution = $this->repository($this->couplesWithEnds([['1 JAN 1920', $divorce]]))->durationDistribution();

        self::assertSame($counted, array_sum($distribution));
        self::assertSame($counted, array_values($distribution)[0] ?? null);
    }

    /**
     * @return Generator<string, array{string, int}>
     */
    public static function upperLimitsAroundTheFirstBand(): Generator
    {
        yield 'a limit inside the first band' => ['BEF 1925', 1];
        yield 'a limit on the first day after the band' => ['BEF 1 JAN 1930', 1];
        yield 'a limit one day later' => ['BEF 2 JAN 1930', 0];
    }

    /**
     * A divorce dated "before" a day limits the duration only when the wedding has
     * a known first day. With an open one the marriage may have lasted for decades,
     * so neither the list nor the chart holds it.
     *
     * @param string $wedding   The date of the wedding
     * @param bool   $isLimited Whether the marriage has an upper limit
     */
    #[Test]
    #[DataProvider('weddingsBeforeAnOpenDivorce')]
    public function anUpperLimitNeedsAKnownFirstDayOfTheWedding(string $wedding, bool $isLimited): void
    {
        $repository = $this->repository($this->couplesWithEnds([[$wedding, 'BEF 1930']]));

        self::assertSame(
            $isLimited ? [true] : [],
            array_column($repository->getMarriageDurationExtremes()['shortest'], 'isUpperLimit'),
        );
        self::assertSame($isLimited ? 1 : 0, array_sum($repository->durationDistribution()));
    }

    /**
     * The qualifiers of a wedding, with a known and with an open first day.
     *
     * @return Generator<string, array{string, bool}>
     */
    public static function weddingsBeforeAnOpenDivorce(): Generator
    {
        yield 'a plain year' => ['1925', true];
        yield 'after a year' => ['AFT 1925', true];
        yield 'a range' => ['BET 1925 AND 1926', true];
        yield 'from a year on' => ['FROM 1925', true];
        yield 'before a year' => ['BEF 1925', false];
        yield 'before a year and a second wedding' => ["BEF 1925\n1 MARR\n2 DATE 1927", false];
        yield 'before a year and a second wedding in it' => ["1925\n1 MARR\n2 DATE BEF 1925", false];
        yield 'a second wedding that may be the first one' => ["1925\n1 MARR\n2 DATE BEF 1928", false];
        yield 'a second wedding without a date' => ["1925\n1 MARR\n2 PLAC Berlin", true];
        yield 'a range in reverse order' => ['BET 1926 AND 1910', false];
        yield 'to a year' => ['TO 1925', false];
        yield 'about a year' => ['ABT 1925', false];
    }

    /**
     * The first day of the wedding matters for an upper limit only. A marriage
     * with an exact end counts from the indexed day of its wedding.
     *
     * @param string $wedding The date of the wedding
     */
    #[Test]
    #[TestWith(['ABT 1920'], 'about a year')]
    #[TestWith(['BEF 1920'], 'before a year')]
    #[TestWith(['BET 1921 AND 1920'], 'a range in reverse order')]
    public function anExactEndNeedsNoKnownFirstDayOfTheWedding(string $wedding): void
    {
        $repository = $this->repository($this->couplesWithEnds([[$wedding, '1 JAN 1935']]));

        self::assertSame(
            [false],
            array_column($repository->getMarriageDurationExtremes()['shortest'], 'isUpperLimit'),
        );
        self::assertSame(1, array_sum($repository->durationDistribution()));
    }

    /**
     * An earlier divorce with an exact date ends the marriage on its day, and a
     * later limit does not matter.
     */
    #[Test]
    public function anExactDivorceBeforeTheLimitGivesTheExactDuration(): void
    {
        $tree = $this->importGedcomTree(
            'marriage-limit',
            "0 HEAD\n1 CHAR UTF-8\n0 @F1@ FAM\n1 MARR\n2 DATE 1 JAN 1920\n"
            . "1 DIV\n2 DATE BEF 1930\n1 DIV\n2 DATE 21 JAN 1920\n0 TRLR\n",
        );
        $row = $this->repository($tree)->getMarriageDurationExtremes()['shortest'][0] ?? self::fail('The marriage is missing.');

        self::assertSame([20, false], [$row->durationDays, $row->isUpperLimit]);
    }

    /**
     * A couple divorces while both spouses live, so the death does not name the end
     * of a marriage that a divorce before a day has ended.
     */
    #[Test]
    public function anEarlierDeathDoesNotTurnTheLimitIntoAnExactEnd(): void
    {
        $repository = $this->repository($this->coupleWithEarlierDeath('1 JAN 1920'));
        $row        = $repository->getMarriageDurationExtremes()['shortest'][0] ?? self::fail('The marriage is missing.');

        self::assertSame(
            [40, true, MarriageEndReason::Divorce],
            [$row->durationYears, $row->isUpperLimit, $row->endReason],
        );
        self::assertSame(0, array_sum($repository->durationDistribution()));
        self::assertNull($repository->longestMarriageRecord());
    }

    /**
     * Without a known first day of the wedding there is no limit, and the death does
     * not replace it.
     */
    #[Test]
    public function anEarlierDeathGivesNoEndToAWeddingWithAnOpenFirstDay(): void
    {
        $repository = $this->repository($this->coupleWithEarlierDeath('BEF 1920'));

        self::assertSame([], $repository->getMarriageDurationExtremes()['shortest']);
    }

    /**
     * Import a couple whose husband died before the day that limits the divorce.
     *
     * @param string $wedding The date of the wedding
     *
     * @return Tree The tree with the family F1
     */
    private function coupleWithEarlierDeath(string $wedding): Tree
    {
        return $this->importGedcomTree(
            'marriage-limit-death',
            "0 HEAD\n1 CHAR UTF-8\n0 @I1@ INDI\n1 NAME Paul /Test/\n1 SEX M\n1 DEAT\n2 DATE 1 JAN 1950\n1 FAMS @F1@\n"
            . "0 @F1@ FAM\n1 HUSB @I1@\n1 MARR\n2 DATE " . $wedding . "\n1 DIV\n2 DATE BEF 1960\n0 TRLR\n",
        );
    }

    /**
     * Import one couple per pair of dates, without further events.
     *
     * @param list<array{string, string}> $couples The date of the wedding and of the divorce
     *
     * @return Tree The tree with the families F1, F2 and so on
     */
    private function couplesWithEnds(array $couples): Tree
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach ($couples as $index => [$wedding, $divorce]) {
            $gedcom .= '0 @F' . ($index + 1) . "@ FAM\n1 MARR\n2 DATE " . $wedding . "\n1 DIV\n2 DATE " . $divorce . "\n";
        }

        return $this->importGedcomTree('marriage-upper-limit', $gedcom . "0 TRLR\n");
    }

    /**
     * The record of one spouse of family F1 for the pending-change tests.
     *
     * @param string $xref  The XREF of the spouse
     * @param string $given The given name
     * @param string $sex   The SEX value
     * @param string $death The year of death
     *
     * @return string The GEDCOM record without a trailing line break
     */
    private function pendingSpouse(string $xref, string $given, string $sex, string $death): string
    {
        return '0 @' . $xref . "@ INDI\n1 NAME " . $given . " /Pending/\n1 SEX " . $sex . "\n1 DEAT\n2 DATE 1 JAN " . $death . "\n1 FAMS @F1@";
    }

    /**
     * Import the accepted records, add a change that waits for approval and
     * replaces one of them, and read the shortest marriages as the
     * administrator, who sees the pending record.
     *
     * @param list<string> $others   The accepted GEDCOM records the change leaves alone
     * @param string       $xref     The XREF of the record the change replaces
     * @param string       $accepted The accepted record the change replaces
     * @param string       $pending  The record after the change
     *
     * @return list<array{string, int, MarriageEndReason|null}> The shortest marriages as triples
     */
    private function shortestWithPendingChange(array $others, string $xref, string $accepted, string $pending): array
    {
        $tree = $this->importGedcomTree(
            'marriage-pending',
            "0 HEAD\n1 CHAR UTF-8\n" . implode("\n", [...$others, $accepted]) . "\n0 TRLR\n",
        );

        $this->addPendingChange($tree, $xref, $accepted, $pending);

        return $this->extremeTriples($this->repository($tree)->getMarriageDurationExtremes()['shortest'], 'years');
    }

    /**
     * Import one couple without further records.
     *
     * @param string $husband The event lines of the husband
     * @param string $wife    The event lines of the wife
     * @param string $family  The event lines of the family
     *
     * @return Tree The imported tree
     */
    private function couple(
        string $husband,
        string $wife,
        string $family = '',
    ): Tree {
        return $this->importGedcomTree(
            'single-couple',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @H1@ INDI\n1 NAME Hans /Test/\n1 SEX M\n" . $husband . "1 FAMS @F1@\n"
            . "0 @W1@ INDI\n1 NAME Wilma /Test/\n1 SEX F\n" . $wife . "1 FAMS @F1@\n"
            . "0 @F1@ FAM\n1 HUSB @H1@\n1 WIFE @W1@\n" . $family . "0 TRLR\n",
        );
    }

    /**
     * The widowhood needs no wedding and no births. Of two recorded deaths of the
     * husband the later one counts in either order, so the wife outlived him by two
     * years and not by twelve.
     *
     * @param string $first  The date of the death listed first
     * @param string $second The date of the death listed second
     */
    #[Test]
    #[DataProvider('recordedDeathOrderProvider')]
    public function widowhoodYearsDistributionTakesTheLastRecordedDeath(string $first, string $second): void
    {
        $tree = $this->couple(
            "1 DEAT\n2 DATE " . $first . "\n1 DEAT\n2 DATE " . $second . "\n",
            "1 DEAT\n2 DATE 1 JAN 1862\n",
        );

        $result = $this->repository($tree)->widowhoodYearsDistribution();

        self::assertSame(1, $result['0–4'] ?? null);
        self::assertSame(1, array_sum($result));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function recordedDeathOrderProvider(): iterable
    {
        yield 'later death listed first' => ['1 JAN 1860', '1 JAN 1850'];
        yield 'later death listed second' => ['1 JAN 1850', '1 JAN 1860'];
    }

    /**
     * Two deaths before the first Julian day keep the years between them.
     */
    #[Test]
    public function widowhoodYearsDistributionCountsDeathsBeforeTheFirstJulianDay(): void
    {
        $tree = $this->couple(
            "1 DEAT\n2 DATE 5000 B.C.\n",
            "1 DEAT\n2 DATE 4980 B.C.\n",
        );

        $result = $this->repository($tree)->widowhoodYearsDistribution();

        self::assertSame(1, $result['20–24'] ?? null);
        self::assertSame(1, array_sum($result));
    }

    /**
     * A death without a date gives no widowhood.
     */
    #[Test]
    public function widowhoodYearsDistributionLeavesOutAnUndatedDeath(): void
    {
        $tree = $this->couple(
            "1 BIRT\n2 DATE 1800\n1 DEAT Y\n",
            "1 BIRT\n2 DATE 1806\n1 DEAT\n2 DATE 1862\n",
        );

        self::assertSame(0, array_sum($this->repository($tree)->widowhoodYearsDistribution()));
    }

    /**
     * A wedding dated before the birth of the husband is a wrong date, so it gives
     * no age and no record.
     */
    #[Test]
    public function aWeddingBeforeTheBirthGivesNoAge(): void
    {
        $tree       = $this->couple("1 BIRT\n2 DATE 1850\n", "1 BIRT\n2 DATE 1800\n", "1 MARR\n2 DATE 1830\n");
        $repository = $this->repository($tree);

        self::assertSame(0, array_sum($repository->ageAtMarriageDistribution('M')));
        self::assertSame(1, array_sum($repository->ageAtMarriageDistribution('F')));
        self::assertNull($repository->oldestSpouseAtMarriageRecord('M'));
        self::assertNotNull($repository->oldestSpouseAtMarriageRecord('F'));
    }

    /**
     * Of two recorded weddings the earlier one counts for the century, the month and
     * the records, and the later one for the age distribution, in either order.
     *
     * @param string $first  The date of the wedding listed first
     * @param string $second The date of the wedding listed second
     */
    #[Test]
    #[DataProvider('recordedWeddingOrderProvider')]
    public function theCardsPickTheirWeddingByDate(string $first, string $second): void
    {
        $repository = $this->repository($this->couple(
            "1 BIRT\n2 DATE 1 JAN 1800\n",
            '',
            "1 MARR\n2 DATE " . $first . "\n1 MARR\n2 DATE " . $second . "\n",
        ));

        self::assertSame([19 => 1], $repository->weddingsByCentury());
        self::assertSame(['MAY' => 1], $repository->weddingsByMonth());
        self::assertSame(27, $repository->youngestSpouseAtMarriageRecord('M')?->ageYears);
        self::assertSame(1, $repository->ageAtMarriageDistribution('M')['60+'] ?? null);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function recordedWeddingOrderProvider(): iterable
    {
        yield 'later wedding listed first' => ['10 MAR 1901', '10 MAY 1827'];
        yield 'later wedding listed second' => ['10 MAY 1827', '10 MAR 1901'];
    }

    /**
     * A year alone does not hide the month of another wedding date that starts on
     * the same day.
     *
     * @param string $first  The date of the wedding listed first
     * @param string $second The date of the wedding listed second
     */
    #[Test]
    #[DataProvider('sameFirstDayProvider')]
    public function weddingsByMonthTakesTheDateThatStatesTheMonth(string $first, string $second): void
    {
        $tree = $this->couple('', '', "1 MARR\n2 DATE " . $first . "\n1 MARR\n2 DATE " . $second . "\n");

        self::assertSame(['JAN' => 1], $this->repository($tree)->weddingsByMonth());
    }

    /**
     * The dates start on the same day, and one of them states its month.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function sameFirstDayProvider(): iterable
    {
        yield 'year before the exact date' => ['1901', '1 JAN 1901'];
        yield 'exact date before the year' => ['1 JAN 1901', '1901'];
        yield 'year before the month' => ['1901', 'JAN 1901'];
        yield 'range before the exact date' => ['BET 1901 AND 1905', '1 JAN 1901'];
    }

    /**
     * A wedding dated with the year alone counts with its first day for the records.
     * The husband turned 30 in July of that year.
     */
    #[Test]
    public function theSpouseRecordTakesTheFirstDayOfAYearAlone(): void
    {
        $tree = $this->couple("1 BIRT\n2 DATE 1 JUL 1800\n", '', "1 MARR\n2 DATE 1830\n");

        self::assertSame(29, $this->repository($tree)->youngestSpouseAtMarriageRecord('M')?->ageYears);
    }

    /**
     * Of two recorded births the earlier one counts, in either order.
     *
     * @param string $first  The date of the birth listed first
     * @param string $second The date of the birth listed second
     */
    #[Test]
    #[DataProvider('recordedBirthOrderProvider')]
    public function theAgeCountsFromTheEarliestBirth(string $first, string $second): void
    {
        $tree = $this->couple(
            "1 BIRT\n2 DATE " . $first . "\n1 BIRT\n2 DATE " . $second . "\n",
            '',
            "1 MARR\n2 DATE 10 MAR 1830\n",
        );

        self::assertSame(30, $this->repository($tree)->youngestSpouseAtMarriageRecord('M')?->ageYears);
    }

    /**
     * The person has two recorded births ten years apart.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function recordedBirthOrderProvider(): iterable
    {
        yield 'later birth listed first' => ['1 JAN 1810', '1 JAN 1800'];
        yield 'later birth listed second' => ['1 JAN 1800', '1 JAN 1810'];
    }

    /**
     * A range written in reverse order starts with the date written first, as in
     * webtrees. The husband counts as born in 1880 and the wedding falls into 1901,
     * while the smaller dates would give 1870 and 1899.
     */
    #[Test]
    public function aRangeInReverseOrderStartsWithTheDateWrittenFirst(): void
    {
        $repository = $this->repository($this->couple(
            "1 BIRT\n2 DATE BET 1880 AND 1870\n",
            '',
            "1 MARR\n2 DATE BET 1901 AND 1899\n",
        ));

        self::assertSame([20 => 1], $repository->weddingsByCentury());
        self::assertSame(21, $repository->youngestSpouseAtMarriageRecord('M')?->ageYears);
        self::assertSame(1, $repository->ageAtMarriageDistribution('M')['20–24'] ?? null);
    }

    /**
     * Of two partners with the same birth date neither is older, so the couple is
     * missing from both sides.
     */
    #[Test]
    public function ageGapDistributionLeavesOutPartnersBornOnTheSameDay(): void
    {
        $tree = $this->couple("1 BIRT\n2 DATE 1800\n", "1 BIRT\n2 DATE 1800\n");

        self::assertSame(0, $this->ageGapTotal($this->repository($tree)->ageGapDistribution()));
    }

    /**
     * A death and the next wedding dated with the same year alone share their last
     * day, so the wedding still follows the death.
     */
    #[Test]
    public function remarriageIntervalCountsAWeddingInTheYearOfTheDeath(): void
    {
        $tree = $this->importGedcomTree(
            'remarriage-same-year',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @H1@ INDI\n1 NAME Hans /Test/\n1 SEX M\n1 FAMS @F1@\n1 FAMS @F2@\n"
            . "0 @W1@ INDI\n1 NAME Vera /Test/\n1 SEX F\n1 DEAT\n2 DATE 1830\n1 FAMS @F1@\n"
            . "0 @F1@ FAM\n1 HUSB @H1@\n1 WIFE @W1@\n1 MARR\n2 DATE 1820\n"
            . "0 @F2@ FAM\n1 HUSB @H1@\n1 MARR\n2 DATE 1830\n0 TRLR\n",
        );

        $result = $this->repository($tree)->remarriageIntervalDistribution();

        self::assertSame(1, $result['<6'] ?? null);
        self::assertSame(1, array_sum($result));
    }

    /**
     * The marriages of a person are paired in the order of their dates, whatever
     * the order of the records, and an imprecise wedding counts with its last day.
     * The first wife died in January 1830 and the second wedding took place by
     * December.
     */
    #[Test]
    public function remarriageIntervalPairsTheMarriagesByDate(): void
    {
        $tree = $this->importGedcomTree(
            'remarriage-order',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @H1@ INDI\n1 NAME Hans /Test/\n1 SEX M\n1 FAMS @F1@\n1 FAMS @F2@\n"
            . "0 @W1@ INDI\n1 NAME Wilma /Test/\n1 SEX F\n1 FAMS @F1@\n"
            . "0 @W2@ INDI\n1 NAME Vera /Test/\n1 SEX F\n1 DEAT\n2 DATE 1 JAN 1830\n1 FAMS @F2@\n"
            . "0 @F1@ FAM\n1 HUSB @H1@\n1 WIFE @W1@\n1 MARR\n2 DATE BET 10 JAN 1830 AND 10 DEC 1830\n"
            . "0 @F2@ FAM\n1 HUSB @H1@\n1 WIFE @W2@\n1 MARR\n2 DATE 1 JAN 1820\n0 TRLR\n",
        );

        $result = $this->repository($tree)->remarriageIntervalDistribution();

        self::assertSame(1, $result['6–11'] ?? null);
        self::assertSame(1, array_sum($result));
    }

    /**
     * A birth, a death or a family link that a pending change replaces or removes
     * does not count for a viewer who sees the pending record. The husband is 20 and
     * not 30 at the wedding, the wife died five years before him and not twenty, and
     * he keeps one of his two families.
     */
    #[Test]
    public function aFactThatAPendingChangeRemovesDoesNotCount(): void
    {
        $person   = "0 @H1@ INDI\n1 NAME Hans /Test/\n1 SEX M\n";
        $accepted = $person . "1 BIRT\n2 DATE 1 JAN 1800\n1 DEAT\n2 DATE 1 JAN 1870\n1 FAMS @F1@\n1 FAMS @F2@";
        $pending  = $person . "1 BIRT\n2 DATE 1 JAN 1810\n1 DEAT\n2 DATE 1 JAN 1855\n1 FAMS @F1@";

        $tree = $this->importGedcomTree(
            'marriage-pending-person',
            "0 HEAD\n1 CHAR UTF-8\n" . $accepted . "\n"
            . "0 @W1@ INDI\n1 NAME Wilma /Test/\n1 SEX F\n1 DEAT\n2 DATE 1 JAN 1850\n1 FAMS @F1@\n"
            . "0 @F1@ FAM\n1 HUSB @H1@\n1 WIFE @W1@\n1 MARR\n2 DATE 10 MAR 1830\n"
            . "0 @F2@ FAM\n1 HUSB @H1@\n0 TRLR\n",
        );

        self::assertSame(2, $this->repository($tree)->mostSpousesRecord()?->count, 'precondition: two families before the change');

        $this->addPendingChange($tree, 'H1', $accepted, $pending);

        $repository = $this->repository($tree);

        self::assertSame(1, $repository->ageAtMarriageDistribution('M')['20–24'] ?? null);
        self::assertSame(1, $repository->widowhoodYearsDistribution()['5–9'] ?? null);
        self::assertNull($repository->mostSpousesRecord());
    }

    /**
     * A family that only a change awaiting approval adds counts for the record of most
     * marriages. The accepted families alone decide who is checked and in which order.
     *
     * @param array{int, int}              $first    Accepted and added families of the person H1
     * @param array{int, int}              $second   Accepted and added families of the person H2
     * @param array{string|null, int|null} $expected The person with the record and the families
     */
    #[Test]
    #[DataProvider('addedFamilyProvider')]
    public function mostSpousesRecordCountsAFamilyThatAPendingChangeAdds(
        array $first,
        array $second,
        array $expected,
    ): void {
        $gedcom  = "0 HEAD\n1 CHAR UTF-8\n";
        $changes = [];

        foreach (['H1' => $first, 'H2' => $second] as $xref => [$accepted, $added]) {
            $record = "0 @{$xref}@ INDI\n1 NAME Hans /Test/\n1 SEX M";
            $before = $record;

            foreach (range(1, $accepted + $added) as $number) {
                $gedcom .= "0 @{$xref}F{$number}@ FAM\n1 HUSB @{$xref}@\n";
                $record .= "\n1 FAMS @{$xref}F{$number}@";

                if ($number === $accepted) {
                    $before = $record;
                }
            }

            $gedcom .= $before . "\n";

            if ($added > 0) {
                $changes[$xref] = [$before, $record];
            }
        }

        $tree = $this->importGedcomTree('most-spouses-pending', $gedcom . "0 TRLR\n");

        foreach ($changes as $xref => [$before, $after]) {
            $this->addPendingChange($tree, $xref, $before, $after);
        }

        $record = $this->repository($tree)->mostSpousesRecord();

        self::assertSame($expected, [$record?->individual->xref(), $record?->count]);
    }

    /**
     * The accepted and the added families of two people.
     *
     * @return iterable<string, array{array{int, int}, array{int, int}, array{string|null, int|null}}>
     */
    public static function addedFamilyProvider(): iterable
    {
        yield 'an added family counts' => [[2, 1], [2, 0], ['H1', 3]];
        yield 'added families alone bring nobody in' => [[1, 0], [1, 3], [null, null]];
        yield 'added families do not change the order' => [[2, 2], [3, 0], ['H2', 3]];
    }

    /**
     * A widow counts like a widower. Her second wedding took place four months after
     * the death of her first husband.
     */
    #[Test]
    public function remarriageIntervalCountsAWidow(): void
    {
        $tree = $this->importGedcomTree(
            'remarriage-widow',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @W1@ INDI\n1 NAME Wilma /Test/\n1 SEX F\n1 FAMS @F1@\n1 FAMS @F2@\n"
            . "0 @H1@ INDI\n1 NAME Hans /Test/\n1 SEX M\n1 DEAT\n2 DATE 1 JAN 1830\n1 FAMS @F1@\n"
            . "0 @H2@ INDI\n1 NAME Karl /Test/\n1 SEX M\n1 FAMS @F2@\n"
            . "0 @F1@ FAM\n1 HUSB @H1@\n1 WIFE @W1@\n1 MARR\n2 DATE 1 JAN 1820\n"
            . "0 @F2@ FAM\n1 HUSB @H2@\n1 WIFE @W1@\n1 MARR\n2 DATE 10 MAY 1830\n0 TRLR\n",
        );

        $result = $this->repository($tree)->remarriageIntervalDistribution();

        self::assertSame(1, $result['<6'] ?? null);
        self::assertSame(1, array_sum($result));
    }

    /**
     * A wedding with a partner whose record the tree does not hold stays in the
     * sequence of the known partner. The interval runs to that wedding, and the
     * marriages before and after it do not pair, whichever side the person stands on.
     *
     * @param string $personTag  The tag that names the person in the families
     * @param string $partnerTag The tag that names the partners
     */
    #[Test]
    #[DataProvider('spouseSideProvider')]
    public function remarriageIntervalKeepsAWeddingWithAMissingPartner(string $personTag, string $partnerTag): void
    {
        $result = $this->repository($this->threeMarriages($personTag, $partnerTag, '@X9@', ''))
            ->remarriageIntervalDistribution();

        self::assertSame(1, $result['12–23'] ?? null);
        self::assertSame(1, array_sum($result));
    }

    /**
     * The same holds for a visitor who may not see the link to the partner.
     *
     * @param string $personTag  The tag that names the person in the families
     * @param string $partnerTag The tag that names the partners
     */
    #[Test]
    #[DataProvider('spouseSideProvider')]
    public function remarriageIntervalKeepsAWeddingWithAHiddenPartner(string $personTag, string $partnerTag): void
    {
        $tree = $this->threeMarriages($personTag, $partnerTag, '@P2@', "2 RESN confidential\n");

        Auth::logout();

        $result = $this->repository($tree)->remarriageIntervalDistribution();

        self::assertSame(1, $result['12–23'] ?? null);
        self::assertSame(1, array_sum($result));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function spouseSideProvider(): iterable
    {
        yield 'widower' => ['HUSB', 'WIFE'];
        yield 'widow' => ['WIFE', 'HUSB'];
    }

    /**
     * Import a person who married in 1890, 1901 and 1910 and whose first partner died
     * in 1900.
     *
     * @param string $personTag     The tag that names the person in the families
     * @param string $partnerTag    The tag that names the partners
     * @param string $secondPartner The pointer to the partner of the second wedding
     * @param string $restriction   The restriction line of that pointer
     *
     * @return Tree The imported tree
     */
    private function threeMarriages(
        string $personTag,
        string $partnerTag,
        string $secondPartner,
        string $restriction,
    ): Tree {
        $person = "\n1 " . $personTag . " @P0@\n1 " . $partnerTag . ' ';

        return $this->importGedcomTree(
            'three-marriages',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @P0@ INDI\n1 NAME Kim /Test/\n1 DEAT Y\n1 FAMS @F1@\n1 FAMS @F2@\n1 FAMS @F3@\n"
            . "0 @P1@ INDI\n1 NAME Alex /Test/\n1 DEAT\n2 DATE 1 JAN 1900\n1 FAMS @F1@\n"
            . "0 @P2@ INDI\n1 NAME Robin /Test/\n1 DEAT Y\n1 FAMS @F2@\n"
            . "0 @P3@ INDI\n1 NAME Toni /Test/\n1 DEAT Y\n1 FAMS @F3@\n"
            . '0 @F1@ FAM' . $person . "@P1@\n1 MARR\n2 DATE 1 JAN 1890\n"
            . '0 @F2@ FAM' . $person . $secondPartner . "\n" . $restriction . "1 MARR\n2 DATE 1 JAN 1901\n"
            . '0 @F3@ FAM' . $person . "@P3@\n1 MARR\n2 DATE 1 JAN 1910\n0 TRLR\n",
        );
    }

    /**
     * A wedding in another calendar counts in the century and the month of the
     * converted date. 10 Vendémiaire XII was a day in October 1803.
     */
    #[Test]
    public function weddingsOfAnotherCalendarAreConverted(): void
    {
        $repository = $this->repository($this->couple('', '', "1 MARR\n2 DATE @#DFRENCH R@ 10 VEND 12\n"));

        self::assertSame([19 => 1], $repository->weddingsByCentury());
        self::assertSame(['OCT' => 1], $repository->weddingsByMonth());
    }
}
