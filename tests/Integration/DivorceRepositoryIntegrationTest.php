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
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use MagicSunday\Webtrees\Statistic\Repository\DivorceRepository;
use MagicSunday\Webtrees\Statistic\Repository\VisibleMarriageRepository;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\VisibleFamily;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

use function array_sum;
use function implode;
use function range;

/**
 * Integration test for {@see DivorceRepository}. In `divorce.ged` F1, F2 and F4
 * are divorced and F3 is still married:
 *
 *   F1: Alf 1950, Anna 1952; MARR 1975, DIV 1990, Alf 40, Anna 38
 *   F2: Bert 1955, Beate 1958; MARR 1985, DIV 2005, Bert 50, Beate 47
 *   F4: Dirk 1970, Doris 1972; MARR 1995, DIV 2015, Dirk 45, Doris 43
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class DivorceRepositoryIntegrationTest extends AbstractIntegrationTestCase
{
    /**
     * The repository under test with its own readers.
     *
     * @param Tree $tree The tree the statistics are computed for
     *
     * @return DivorceRepository The repository
     */
    private function repository(Tree $tree): DivorceRepository
    {
        return new DivorceRepository(new VisibleMarriageRepository($tree));
    }

    /**
     * Age-at-divorce histogram for husbands surfaces Alf (40), Bert (50), Dirk
     * (45) in their respective 10-year buckets — Alf and Dirk both fall into
     * 40-49, Bert into 50-59.
     */
    #[Test]
    public function ageAtDivorceDistributionBucketsHusbands(): void
    {
        $tree   = $this->importFixtureTree('divorce.ged');
        $result = $this->repository($tree)->ageAtDivorceDistribution('M');

        self::assertSame(2, $result['40–49'] ?? null);
        self::assertSame(1, $result['50–59'] ?? null);
        self::assertSame(3, array_sum($result));
    }

    /**
     * No decade of the fixture reaches the minimum number of marriages, so the
     * card has no axis. A decade with one divorced marriage would read as a rate
     * of 100 % otherwise.
     */
    #[Test]
    public function divorceRateCohortFilterDropsThinDecades(): void
    {
        $tree   = $this->importFixtureTree('divorce.ged');
        $result = $this->repository($tree)->divorceRateByMarriageCohort();

        // Every decade in the fixture has < 3 marriages, so nothing
        // should be reported. The filter is the design.
        self::assertSame([], $result);
    }

    /**
     * The 1860s meet the minimum with no recorded divorces. They start the
     * axis, followed by thin and empty decades before the qualifying 1890s.
     * The thin decades outside that range do not extend it. The families of
     * the 1890s come first in the tree, the axis still ascends.
     */
    #[Test]
    public function divorceRateByMarriageCohortKeepsOnlyInternalGaps(): void
    {
        $tree = $this->importFixtureTree('divorce-cohort-gaps.ged');

        self::assertSame(
            [1860 => 0.0, 1870 => null, 1880 => null, 1890 => 0.6667],
            $this->repository($tree)->divorceRateByMarriageCohort(),
        );
    }

    /**
     * In a large tree a decade needs one percent of all marriages. The 1900s
     * stay below that share and do not extend the axis.
     */
    #[Test]
    public function divorceRateByMarriageCohortNeedsOnePercentOfAllMarriages(): void
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach (range(1, 400) as $number) {
            $gedcom .= "0 @F{$number}@ FAM\n1 MARR\n2 DATE " . ($number <= 397 ? 1895 : 1905) . "\n";
        }

        self::assertSame(
            [1890 => 0.0],
            $this->repository($this->importGedcomTree('divorce-share', $gedcom . "0 TRLR\n"))->divorceRateByMarriageCohort(),
        );
    }

    /**
     * A decade that holds exactly one percent of the marriages counts.
     */
    #[Test]
    public function divorceRateByMarriageCohortKeepsADecadeWithOnePercentOfAllMarriages(): void
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach (range(1, 400) as $number) {
            $gedcom .= "0 @F{$number}@ FAM\n1 MARR\n2 DATE " . ($number <= 396 ? 1895 : 1905) . "\n";
        }

        self::assertSame(
            [1890 => 0.0, 1900 => 0.0],
            $this->repository($this->importGedcomTree('divorce-one-percent', $gedcom . "0 TRLR\n"))->divorceRateByMarriageCohort(),
        );
    }

    /**
     * A hidden decade between two shown ones is a gap for the visitor. A wedding
     * with a date range belongs to the decade of the first date.
     */
    #[Test]
    public function divorceRateByMarriageCohortLeavesAGapForAHiddenDecade(): void
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach (range(1, 3) as $number) {
            $gedcom .= "0 @A{$number}@ FAM\n1 MARR\n2 DATE BET 1898 AND 1902\n"
                . "0 @B{$number}@ FAM\n1 RESN confidential\n1 MARR\n2 DATE 1905\n"
                . "0 @C{$number}@ FAM\n1 MARR\n2 DATE 1915\n";
        }

        $tree = $this->importGedcomTree('divorce-hidden-middle', $gedcom . "0 TRLR\n");

        self::assertSame([1890 => 0.0, 1900 => 0.0, 1910 => 0.0], $this->repository($tree)->divorceRateByMarriageCohort());

        Auth::logout();

        self::assertSame([1890 => 0.0, 1900 => null, 1910 => 0.0], $this->repository($tree)->divorceRateByMarriageCohort());
    }

    /**
     * Divorces-by-century groups the three DIVs into the expected centuries
     * (one in 20th, two in 21st).
     */
    #[Test]
    public function divorcesByCenturyCountsAllDivorces(): void
    {
        $tree   = $this->importFixtureTree('divorce.ged');
        $result = $this->repository($tree)->divorcesByCentury();

        // The fixture has three DIV events (1990, 2005, 2015).
        // Earlier the repository iterated core's return value with
        // `$k => $v` where `$v` was a `[label, count]` tuple — and
        // the `(int) $v` cast on an array collapsed every count to
        // 1, producing one row per century with value 1. The
        // sum-must-equal-three assertion catches that regression:
        // if the bug came back, the total would equal the number of
        // distinct centuries, not the number of divorces.
        self::assertSame(3, array_sum($result));
    }

    /**
     * `divorcesByMonth` returns the GEDCOM month-keyed counts. Fixture: F1 DIV
     * JUN 1990, F2 DIV SEP 2005, F4 DIV JUN 2015 → JUN ×2, SEP ×1.
     */
    #[Test]
    public function divorcesByMonthCountsByGedcomMonthCode(): void
    {
        $tree   = $this->importFixtureTree('divorce.ged');
        $result = $this->repository($tree)->divorcesByMonth();

        self::assertSame(2, $result['JUN'] ?? null);
        self::assertSame(1, $result['SEP'] ?? null);
        self::assertSame(3, array_sum($result));
    }

    /**
     * Age-at-divorce for wives separately: Anna 1952 → 1990 = 38 → 30-39
     * bucket; Beate 1958 → 2005 = 47 → 40-49; Doris 1972 → 2015 = 43 → 40-49.
     */
    #[Test]
    public function ageAtDivorceDistributionForWives(): void
    {
        $tree   = $this->importFixtureTree('divorce.ged');
        $result = $this->repository($tree)->ageAtDivorceDistribution('F');

        self::assertSame(1, $result['30–39'] ?? null);
        self::assertSame(2, $result['40–49'] ?? null);
        self::assertSame(3, array_sum($result));
    }

    /**
     * Every divorce histogram method must survive a tree with zero divorces (no
     * families at all) — the same acceptance contract issue #4 requires for
     * marriages also applies here because the sex-axis CSS tokens are shared
     * across the two sets.
     */
    #[Test]
    public function histogramsRenderEmptyOnZeroDivorces(): void
    {
        $tree = $this->importFixtureTree('empty-marriages.ged');
        $repo = $this->repository($tree);

        self::assertSame(0, array_sum($repo->ageAtDivorceDistribution('M')));
        self::assertSame(0, array_sum($repo->ageAtDivorceDistribution('F')));
        self::assertSame(0, array_sum($repo->divorcesByCentury()));
        self::assertSame(0, array_sum($repo->divorcesByMonth()));
        self::assertSame([], $repo->divorceRateByMarriageCohort());
    }

    /**
     * A couple with a ranged divorce or a ranged birth counts once, with the lower
     * bound of the range.
     *
     * The divorced families of the fixture `divorce-edge-cases.ged`:
     *
     * * F1 — full-date BIRT for both spouses + full-date MARR + DIV
     *   (control); husband age at divorce 45 → bucket `40–49`,
     *   wife age 40 → `40–49` (BIRT 10.6.1865 → DIV 14.9.1905, her
     *   40th birthday that year already passed);
     * * F2 — full-date BIRT + MARR, DIV `BET 1925 AND 1928`.
     *   Lower bound 01.01.1925, husband age 54 → `50–59`, wife age 52
     *   → `50–59`;
     * * F3 — husband BIRT `BET 1880 AND 1883`, full-date MARR + DIV.
     *   Lower bound 01.01.1880, husband age 45 → `40–49`,
     *   wife age 43 → `40–49`.
     */
    #[Test]
    public function ageAtDivorceDistributionDedupsRangedDivAndBirthRows(): void
    {
        $tree = $this->importFixtureTree('divorce-edge-cases.ged');
        $repo = $this->repository($tree);

        $husbands = $repo->ageAtDivorceDistribution('M');
        $wives    = $repo->ageAtDivorceDistribution('F');

        self::assertSame(3, array_sum($husbands), 'F1 + F2 + F3 = 3 men, each counted once');
        self::assertSame(2, $husbands['40–49'] ?? 0, 'F1 husband (45) + F3 husband (45)');
        self::assertSame(1, $husbands['50–59'] ?? 0, 'F2 husband (54)');

        self::assertSame(3, array_sum($wives), 'F1 + F2 + F3 = 3 women, each counted once');
        self::assertSame(2, $wives['40–49'] ?? 0, 'F1 wife (40) + F3 wife (43)');
        self::assertSame(1, $wives['50–59'] ?? 0, 'F2 wife (52)');
    }

    /**
     * A divorce with a date range counts once. F2 of `divorce-edge-cases.ged`
     * carries `DIV BET 1925 AND 1928`. The 1890s cohort holds F2, F4 and F5, of
     * which F2 alone is divorced, so its rate is one of three. The neighbouring
     * cohorts stay below the sample threshold and drop out.
     */
    #[Test]
    public function divorceRateByMarriageCohortCountsARangedDivorceOnce(): void
    {
        $tree   = $this->importFixtureTree('divorce-edge-cases.ged');
        $result = $this->repository($tree)->divorceRateByMarriageCohort();

        self::assertSame(
            [1890 => 0.3333],
            $result,
            'one of the three families of the 1890s cohort is divorced',
        );
    }

    /**
     * A divorce without a date counts in the rate. All four families of
     * `divorce-undated.ged` marry in the 1890s. F1 carries `1 DIV Y` and F2 a
     * `1 DIV` with a place only, so neither has a row in the date index. F3 has
     * no divorce and F4 carries a dated `1 DIVF`, which files a divorce and is
     * no divorce itself. The cohort rate is two of four.
     */
    #[Test]
    public function divorceRateByMarriageCohortCountsAnUndatedDivorce(): void
    {
        $tree   = $this->importFixtureTree('divorce-undated.ged');
        $result = $this->repository($tree)->divorceRateByMarriageCohort();

        self::assertSame(
            [1890 => 0.5],
            $result,
            'F1 and F2 divorced without a date count, the DIVF of F4 does not',
        );
    }

    /**
     * A divorce counts only when the viewer may see it. In
     * `divorce-undated-restricted.ged` the divorces of F1 (`1 DIV Y`), F2 (a
     * place only) and F4 (dated) carry `RESN confidential`, F3 has none. The
     * administrator sees three divorces of four marriages, a visitor none.
     * The decade still meets the threshold and its visible rate is zero.
     */
    #[Test]
    public function divorceRateByMarriageCohortCountsOnlyTheDivorcesTheViewerMaySee(): void
    {
        $tree = $this->importFixtureTree('divorce-undated-restricted.ged');

        self::assertSame([1890 => 0.75], $this->repository($tree)->divorceRateByMarriageCohort());

        Auth::logout();

        $family = Registry::familyFactory()->make('F1', $tree);
        self::assertInstanceOf(Family::class, $family);
        self::assertTrue($family->canShow(), 'precondition: the visitor sees the family');
        self::assertTrue($family->facts(['DIV'])->isEmpty(), 'precondition: the visitor does not see its divorce');

        self::assertSame([1890 => 0.0], $this->repository($tree)->divorceRateByMarriageCohort());
    }

    /**
     * A divorce in a family record that the viewer may not see does not count,
     * while a divorce the viewer may see still does. In
     * `divorce-hidden-family.ged` F1 and F2 carry `1 DIV Y`, and F2 itself is
     * restricted with `1 RESN confidential`. The administrator sees two divorces
     * of four marriages, a visitor the one of F1 among three marriages.
     */
    #[Test]
    public function divorceRateByMarriageCohortLeavesOutAHiddenFamily(): void
    {
        $tree = $this->importFixtureTree('divorce-hidden-family.ged');

        self::assertSame([1890 => 0.5], $this->repository($tree)->divorceRateByMarriageCohort());

        Auth::logout();

        $hidden = Registry::familyFactory()->make('F2', $tree);
        self::assertInstanceOf(Family::class, $hidden);
        self::assertFalse($hidden->canShow(), 'precondition: the visitor does not see the family F2');

        self::assertSame(
            [1890 => 0.3333],
            $this->repository($tree)->divorceRateByMarriageCohort(),
            'the hidden family F2 counts neither as a divorce nor as a marriage',
        );
    }

    /**
     * A decade at the end of the axis whose marriages are all hidden from the
     * viewer is left off, it shows neither a rate nor a gap. The marriages of the
     * 2010s are hidden as whole families, those of the 2020s as facts.
     */
    #[Test]
    public function divorceRateByMarriageCohortShowsNoDecadeOfHiddenMarriages(): void
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach (range(1, 3) as $number) {
            $gedcom .= "0 @A{$number}@ FAM\n1 MARR\n2 DATE 189{$number}\n"
                . "0 @B{$number}@ FAM\n1 RESN confidential\n1 MARR\n2 DATE 201{$number}\n"
                . "0 @C{$number}@ FAM\n1 MARR\n2 DATE 202{$number}\n2 RESN confidential\n";
        }

        $tree = $this->importGedcomTree('divorce-hidden-decades', $gedcom . "0 TRLR\n");
        $axis = $this->repository($tree)->divorceRateByMarriageCohort();

        self::assertSame(0.0, $axis[2010] ?? null, 'precondition: the administrator sees the 2010s');
        self::assertSame(0.0, $axis[2020] ?? null, 'precondition: the administrator sees the 2020s');

        Auth::logout();

        self::assertSame([1890 => 0.0], $this->repository($tree)->divorceRateByMarriageCohort());
    }

    /**
     * A family belongs to the decade of its earliest visible marriage, in the
     * Gregorian calendar. The Hebrew year 5661 began in 1900.
     */
    #[Test]
    public function divorceRateByMarriageCohortTakesTheEarliestVisibleMarriage(): void
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach (range(1, 3) as $number) {
            $gedcom .= "0 @F{$number}@ FAM\n1 MARR\n2 DATE 1925\n1 MARR\n2 DATE @#DHEBREW@ 10 SVN 5661\n"
                . "1 MARR\n2 DATE 1885\n2 RESN confidential\n";
        }

        $tree = $this->importGedcomTree('divorce-two-weddings', $gedcom . "0 TRLR\n");

        self::assertSame([1880 => 0.0], $this->repository($tree)->divorceRateByMarriageCohort());

        Auth::logout();

        self::assertSame([1900 => 0.0], $this->repository($tree)->divorceRateByMarriageCohort());
    }

    /**
     * A divorce that lies before the earliest visible wedding belongs to a wedding
     * the viewer may not see, so the visible one is not divorced. A divorce
     * without a date counts, and so does one whose range ends on the wedding day.
     */
    #[Test]
    public function divorceRateByMarriageCohortIgnoresADivorceBeforeTheVisibleWedding(): void
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach (['2 DATE 1910', '2 DATE BET 1 JAN 1925 AND 1 JUN 1925', '2 PLAC Berlin'] as $number => $divorce) {
            $gedcom .= "0 @F{$number}@ FAM\n1 MARR\n2 DATE 1 JAN 1900\n2 RESN confidential\n"
                . "1 DIV\n{$divorce}\n1 MARR\n2 DATE 1 JUN 1925\n";
        }

        $tree = $this->importGedcomTree('divorce-before-wedding', $gedcom . "0 TRLR\n");

        self::assertSame([1900 => 1.0], $this->repository($tree)->divorceRateByMarriageCohort());

        Auth::logout();

        self::assertSame([1920 => 0.6667], $this->repository($tree)->divorceRateByMarriageCohort());
    }

    /**
     * Only a divorce that is certainly earlier than every visible wedding does not
     * count. Each case is the only content of its tree, three times over.
     *
     * @param list<string> $weddings The dates of the weddings, an empty one for a wedding without a date
     * @param list<string> $divorces The dates of the divorces
     * @param float        $expected The rate of the only decade
     */
    #[Test]
    #[DataProvider('divorcesNextToWeddings')]
    public function divorceRateByMarriageCohortLeavesOutOnlyACertainlyEarlierDivorce(
        array $weddings,
        array $divorces,
        float $expected,
    ): void {
        $events = '';

        foreach (['MARR' => $weddings, 'DIV' => $divorces] as $tag => $dates) {
            foreach ($dates as $date) {
                $events .= '1 ' . $tag . "\n" . ($date === '' ? '' : '2 DATE ' . $date . "\n");
            }
        }

        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach (range(1, 3) as $number) {
            $gedcom .= "0 @F{$number}@ FAM\n" . $events;
        }

        $tree = $this->importGedcomTree('divorce-order', $gedcom . "0 TRLR\n");

        self::assertSame([1920 => $expected], $this->repository($tree)->divorceRateByMarriageCohort());
    }

    /**
     * The dates of the weddings and the divorces of a family with the rate they
     * give. A divorce counts unless it is certainly earlier than every wedding.
     *
     * @return iterable<string, array{0: list<string>, 1: list<string>, 2: float}>
     */
    public static function divorcesNextToWeddings(): iterable
    {
        yield 'earlier year' => [['1925'], ['1910'], 0.0];
        yield 'earlier range' => [['1925'], ['BET 1908 AND 1910'], 0.0];
        yield 'earlier period' => [['1925'], ['FROM 1908 TO 1910'], 0.0];
        yield 'before an earlier year' => [['1925'], ['BEF 1910'], 0.0];
        yield 'before the year of the wedding' => [['1925'], ['BEF 1925'], 0.0];
        yield 'before the day after the wedding' => [['31 DEC 1925'], ['BEF 1926'], 1.0];
        yield 'up to the year of the wedding' => [['1 JUN 1925'], ['TO 1925'], 1.0];
        yield 'up to an earlier year' => [['1925'], ['TO 1910'], 0.0];
        yield 'wedding after a later year' => [['AFT 1925'], ['1910'], 0.0];
        yield 'wedding after the year of the divorce' => [['AFT 1925'], ['1925'], 0.0];
        yield 'wedding after the day before the divorce' => [['AFT 1924'], ['1 JAN 1925'], 1.0];
        yield 'wedding from the year of the divorce on' => [['FROM 1925'], ['1 JUN 1925'], 1.0];
        yield 'wedding from a later year on' => [['FROM 1925'], ['1910'], 0.0];
        yield 'wedding in a later range' => [['BET 1925 AND 1926'], ['1910'], 0.0];
        yield 'within the year of the wedding' => [['1925'], ['15 JUN 1925'], 1.0];
        yield 'after an earlier year' => [['1925'], ['AFT 1910'], 1.0];
        yield 'from an earlier year on' => [['1925'], ['FROM 1910'], 1.0];
        yield 'about an earlier year' => [['1925'], ['ABT 1924'], 1.0];
        yield 'estimated in an earlier year' => [['1925'], ['EST 1924'], 1.0];
        yield 'calculated for an earlier year' => [['1925'], ['CAL 1924'], 1.0];
        yield 'interpreted as an earlier year' => [['1925'], ['INT 1924 (autumn)'], 1.0];
        yield 'range up to the year of the wedding' => [['1 JUN 1925'], ['BET 1908 AND 1925'], 1.0];
        yield 'wedding range from the year of the divorce on' => [['BET 1920 AND 1929'], ['1 JUN 1920'], 1.0];
        yield 'range with an unreadable end' => [['1925'], ['BET 1908 AND 32 FOO'], 1.0];
        yield 'earlier range in reverse order' => [['1925'], ['BET 1910 AND 1908'], 0.0];
        yield 'wedding in a later range in reverse order' => [['BET 1927 AND 1925'], ['1910'], 0.0];
        yield 'range in reverse order past the wedding' => [['1925'], ['BET 1930 AND 1910'], 1.0];
        yield 'wedding range in reverse order past the divorce' => [['BET 1929 AND 1920'], ['1925'], 1.0];
        yield 'range in reverse order from the year of the wedding' => [['1 JUN 1925'], ['BET 1925 AND 1908'], 1.0];
        yield 'wedding range in reverse order to the year of the divorce' => [['BET 1929 AND 1920'], ['1 JUN 1920'], 1.0];
        yield 'wedding before a later year' => [['BEF 1925'], ['1924'], 1.0];
        yield 'wedding up to a later year' => [['TO 1925'], ['1924'], 1.0];
        yield 'wedding about a later year' => [['ABT 1925'], ['1924'], 1.0];
        yield 'wedding estimated in a later year' => [['EST 1925'], ['1924'], 1.0];
        yield 'wedding calculated for a later year' => [['CAL 1925'], ['1924'], 1.0];
        yield 'wedding interpreted as a later year' => [['INT 1925 (autumn)'], ['1924'], 1.0];
        yield 'second wedding without a date' => [['1925', ''], ['1910'], 1.0];
        yield 'second wedding without a date, divorce before the first julian day' => [['1925', ''], ['5000 B.C.'], 1.0];
        yield 'earlier and later divorce' => [['1925'], ['1910', '1930'], 1.0];
    }

    /**
     * A divorce that a pending change removes no longer counts for an editor,
     * who sees the pending record. A divorce that the pending change rewrites
     * still counts.
     */
    #[Test]
    public function aDivorceThatAPendingChangeRemovesDoesNotCount(): void
    {
        $removed = "0 @F1@ FAM\n1 MARR\n2 DATE 1 JAN 1971\n1 DIV\n2 DATE 1 JAN 1975";
        $edited  = "0 @F2@ FAM\n1 MARR\n2 DATE 1 JAN 1972\n1 DIV\n2 DATE 1 JAN 1980";
        $married = "0 @F3@ FAM\n1 MARR\n2 DATE 1 JAN 1973";

        $tree = $this->treeWithPendingChanges(
            [$removed, $edited, $married],
            [
                'F1' => [$removed, "0 @F1@ FAM\n1 MARR\n2 DATE 1 JAN 1971"],
                'F2' => [$edited, "0 @F2@ FAM\n1 MARR\n2 DATE 1 JAN 1972\n1 DIV\n2 DATE 1 JAN 1981"],
            ],
        );

        self::assertEqualsWithDelta(
            [1970 => 1 / 3],
            $this->repository($tree)->divorceRateByMarriageCohort(),
            0.001,
        );
    }

    /**
     * A wedding that a pending change moves counts once for an editor, in the
     * decade of the new date.
     */
    #[Test]
    public function aWeddingThatAPendingChangeMovesCountsInItsNewDecade(): void
    {
        $records = [];
        $changes = [];

        foreach (range(1, 3) as $number) {
            $record                 = "0 @F{$number}@ FAM\n1 MARR\n2 DATE 1900";
            $records[]              = $record;
            $changes['F' . $number] = [$record, "0 @F{$number}@ FAM\n1 MARR\n2 DATE 1910"];
        }

        self::assertSame(
            [1910 => 0.0],
            $this->repository($this->treeWithPendingChanges($records, $changes))->divorceRateByMarriageCohort(),
        );
    }

    /**
     * A family whose whole record only awaits deletion stays in the rate until
     * the change is approved, and so does its divorce.
     */
    #[Test]
    public function theDivorceOfAFamilyThatAwaitsDeletionStillCounts(): void
    {
        $deleted = "0 @F1@ FAM\n1 MARR\n2 DATE 1 JAN 1971\n1 DIV";
        $second  = "0 @F2@ FAM\n1 MARR\n2 DATE 1 JAN 1972";
        $third   = "0 @F3@ FAM\n1 MARR\n2 DATE 1 JAN 1973";

        $tree = $this->treeWithPendingChanges([$deleted, $second, $third], ['F1' => [$deleted, '']]);

        self::assertEqualsWithDelta(
            [1970 => 1 / 3],
            $this->repository($tree)->divorceRateByMarriageCohort(),
            0.001,
        );
    }

    /**
     * Import the accepted family records and add the changes that wait for
     * approval.
     *
     * @param list<string>                        $records The accepted GEDCOM records
     * @param array<string, array{string,string}> $changes The accepted and the pending record per XREF
     *
     * @return Tree The imported tree
     */
    private function treeWithPendingChanges(array $records, array $changes): Tree
    {
        $tree = $this->importGedcomTree(
            'divorce-pending',
            "0 HEAD\n1 CHAR UTF-8\n" . implode("\n", $records) . "\n0 TRLR\n",
        );

        foreach ($changes as $xref => [$accepted, $pending]) {
            $this->addPendingChange($tree, $xref, $accepted, $pending);
        }

        return $tree;
    }

    /**
     * More divorced families than one chunk holds are all counted, also when their
     * XREFs are plain numbers, and the lookup leaves none of their records in the
     * cache of the request, neither of the first chunk nor of the last one.
     */
    #[Test]
    public function divorceRateByMarriageCohortCountsTheDivorcesOfEveryChunk(): void
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach (range(1, VisibleFamily::CHUNK_SIZE + 1) as $number) {
            $gedcom .= "0 @H{$number}@ INDI\n1 NAME H /Test/\n1 FAMS @{$number}@\n1 DEAT Y\n"
                . "0 @W{$number}@ INDI\n1 NAME W /Test/\n1 FAMS @{$number}@\n1 DEAT Y\n"
                . "0 @{$number}@ FAM\n1 HUSB @H{$number}@\n1 WIFE @W{$number}@\n1 MARR\n2 DATE 1895\n1 DIV Y\n";
        }

        $tree = $this->importGedcomTree('divorce-chunks', $gedcom . "0 TRLR\n");
        $this->actAsVisitorWithLivingHidden($tree);

        self::assertSame([1890 => 1.0], $this->repository($tree)->divorceRateByMarriageCohort());

        // The families are read in the byte order of their XREFs or by number, so
        // each of them is probed.
        foreach (range(1, VisibleFamily::CHUNK_SIZE + 1) as $number) {
            DB::connection()->flushQueryLog();
            DB::connection()->enableQueryLog();
            Registry::familyFactory()->make((string) $number, $tree);

            self::assertNotSame([], DB::connection()->getQueryLog(), "the family {$number} is not in the cache of the request");

            DB::connection()->disableQueryLog();
        }
    }

    /**
     * A wedding recorded in both calendars counts for the decade of its Gregorian
     * date, whichever date stands first.
     *
     * @param bool $julianFirst Whether the Julian date stands first
     */
    #[Test]
    #[DataProvider('calendarOrderProvider')]
    public function divorceRateByMarriageCohortReadsTheGregorianDateOfAWedding(bool $julianFirst): void
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach (range(1, 3) as $number) {
            $gedcom .= "0 @F{$number}@ FAM\n" . self::eventInBothCalendars('MARR', 1910, $julianFirst);
        }

        $tree = $this->importGedcomTree('divorce-both-calendars', $gedcom . "0 TRLR\n");

        self::assertSame([1910 => 0.0], $this->repository($tree)->divorceRateByMarriageCohort());
    }

    /**
     * A divorce counts without a date of the wedding and without the birth of the
     * husband.
     */
    #[Test]
    public function aDivorceWithoutADatedWeddingCounts(): void
    {
        $repository = $this->repository($this->divorcedCouple('', "1 BIRT\n2 DATE 1806\n"));

        self::assertSame([19 => 1], $repository->divorcesByCentury());
        self::assertSame(['SEP' => 1], $repository->divorcesByMonth());
        self::assertSame(0, array_sum($repository->ageAtDivorceDistribution('M')));
        self::assertSame(1, $repository->ageAtDivorceDistribution('F')['30–39'] ?? null);
    }

    /**
     * A year alone does not hide the month of another divorce date that starts on
     * the same day.
     */
    #[Test]
    public function divorcesByMonthTakesTheDateThatStatesTheMonth(): void
    {
        $tree = $this->coupleWithDivorce("1 DIV\n2 DATE 1901\n1 DIV\n2 DATE 1 JAN 1901\n");

        self::assertSame(['JAN' => 1], $this->repository($tree)->divorcesByMonth());
    }

    /**
     * A divorce dated with the year alone counts with its first day. The husband
     * turned 40 in July of that year.
     */
    #[Test]
    public function theAgeAtDivorceTakesTheFirstDayOfAYearAlone(): void
    {
        $tree = $this->coupleWithDivorce("1 DIV\n2 DATE 1840\n");

        self::assertSame(1, $this->repository($tree)->ageAtDivorceDistribution('M')['30–39'] ?? null);
    }

    /**
     * Import a husband who was born on 1 July 1800 and his divorced family.
     *
     * @param string $divorce The event lines of the family
     *
     * @return Tree The imported tree
     */
    private function coupleWithDivorce(string $divorce): Tree
    {
        return $this->importGedcomTree(
            'husband-with-divorce',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @H1@ INDI\n1 NAME Hans /Test/\n1 SEX M\n1 BIRT\n2 DATE 1 JUL 1800\n1 FAMS @F1@\n"
            . "0 @F1@ FAM\n1 HUSB @H1@\n" . $divorce . "0 TRLR\n",
        );
    }

    /**
     * A divorce dated before the birth of a partner is a wrong date and gives no
     * age.
     */
    #[Test]
    public function aDivorceBeforeTheBirthGivesNoAge(): void
    {
        $repository = $this->repository($this->divorcedCouple("1 BIRT\n2 DATE 1860\n", "1 BIRT\n2 DATE 1806\n"));

        self::assertSame(0, array_sum($repository->ageAtDivorceDistribution('M')));
        self::assertSame(1, array_sum($repository->ageAtDivorceDistribution('F')));
    }

    /**
     * A divorce in another calendar counts in the century and the month of the
     * converted date. 10 Vendémiaire XII was a day in October 1803.
     */
    #[Test]
    public function divorcesOfAnotherCalendarAreConverted(): void
    {
        $repository = $this->repository($this->importGedcomTree(
            'divorce-french',
            "0 HEAD\n1 CHAR UTF-8\n0 @F1@ FAM\n1 DIV\n2 DATE @#DFRENCH R@ 10 VEND 12\n0 TRLR\n",
        ));

        self::assertSame([19 => 1], $repository->divorcesByCentury());
        self::assertSame(['OCT' => 1], $repository->divorcesByMonth());
    }

    /**
     * Of two recorded divorces the earlier one counts, in either order.
     *
     * @param string $first  The date of the divorce listed first
     * @param string $second The date of the divorce listed second
     */
    #[Test]
    #[DataProvider('recordedDivorceOrderProvider')]
    public function theCardsCountTheEarliestDivorce(string $first, string $second): void
    {
        $tree = $this->importGedcomTree(
            'two-divorces',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @H1@ INDI\n1 NAME Hans /Test/\n1 SEX M\n1 BIRT\n2 DATE 1 JAN 1800\n1 FAMS @F1@\n"
            . "0 @F1@ FAM\n1 HUSB @H1@\n1 DIV\n2 DATE " . $first . "\n1 DIV\n2 DATE " . $second . "\n0 TRLR\n",
        );

        $repository = $this->repository($tree);

        self::assertSame([19 => 1], $repository->divorcesByCentury());
        self::assertSame(['MAY' => 1], $repository->divorcesByMonth());
        self::assertSame(1, $repository->ageAtDivorceDistribution('M')['30–39'] ?? null);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function recordedDivorceOrderProvider(): iterable
    {
        yield 'later divorce listed first' => ['10 MAR 1901', '10 MAY 1835'];
        yield 'later divorce listed second' => ['10 MAY 1835', '10 MAR 1901'];
    }

    /**
     * Import one couple that divorced in September 1845 and has no recorded wedding.
     *
     * @param string $husband The event lines of the husband
     * @param string $wife    The event lines of the wife
     *
     * @return Tree The imported tree
     */
    private function divorcedCouple(string $husband, string $wife): Tree
    {
        return $this->importGedcomTree(
            'divorce-without-wedding',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @H1@ INDI\n1 NAME Hans /Test/\n1 SEX M\n" . $husband . "1 FAMS @F1@\n"
            . "0 @W1@ INDI\n1 NAME Wilma /Test/\n1 SEX F\n" . $wife . "1 FAMS @F1@\n"
            . "0 @F1@ FAM\n1 HUSB @H1@\n1 WIFE @W1@\n1 DIV\n2 DATE SEP 1845\n0 TRLR\n",
        );
    }
}
