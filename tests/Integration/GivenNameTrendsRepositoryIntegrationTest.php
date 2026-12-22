<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Integration;

use Fisharebest\Webtrees\DB;
use MagicSunday\Webtrees\Statistic\Repository\GivenNameTrendsRepository;
use MagicSunday\Webtrees\Statistic\Support\Database\DatedEvents;
use MagicSunday\Webtrees\Statistic\Test\Support\Narrowing\PayloadNarrowing;
use PHPUnit\Framework\Attributes\Test;

use function array_column;
use function count;
use function sprintf;

/**
 * End-to-end test of the per-decade given-name aggregator against a curated
 * fixture covering: a name peaking in one decade, a name with two peaks, a name
 * spanning more than one decade, and an individual with no birth date (must be
 * silently skipped).
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class GivenNameTrendsRepositoryIntegrationTest extends AbstractIntegrationTestCase
{
    /**
     * The fixture has eleven dated individuals across five decades: Anna×2 in
     * the 1850s and Anna×1 in the 1900s (total 3), Friedrich×2 in the 1860s,
     * Maria×2 in the 1900s, Hans×3 in the 1950s, Lisa×1 in the 1960s. A twelfth
     * individual carries no BIRT date and is silently skipped by the
     * aggregator.
     */
    #[Test]
    public function countByDecadeReturnsTheExpectedSeries(): void
    {
        $tree   = $this->importFixtureTree('name-trends.ged');
        $result = (new GivenNameTrendsRepository($tree, new DatedEvents($tree)))->countByDecade(10);

        // Decades span the entire dated population (1850 → 1960) in
        // ten-year steps, including the two gap decades (1870s, 1880s,
        // 1890s, 1910s, 1920s, 1930s, 1940s) where the top names have
        // no births. Holding the full range stable lets the renderer
        // show fade-out tails at both ends of the stream.
        self::assertSame(
            [1850, 1860, 1870, 1880, 1890, 1900, 1910, 1920, 1930, 1940, 1950, 1960],
            $result->decades,
        );

        // Top-N order comes from the shared TopNAggregator::rankKeys() (count
        // descending, then fold key ascending in PHP byte order), so ties break
        // on the fold key, engine-independently. Fold keys sort
        // anna < friedrich < hans < lisa < maria; the count-3 pair (Anna, Hans)
        // leads in that key order, then the count-2 pair (Friedrich, Maria),
        // then the lone count-1 Lisa.
        self::assertSame(
            ['Anna', 'Hans', 'Friedrich', 'Maria', 'Lisa'],
            $result->names,
        );

        PayloadNarrowing::assertValueAt(
            [
                1850 => 2,
                1860 => 0,
                1870 => 0,
                1880 => 0,
                1890 => 0,
                1900 => 1,
                1910 => 0,
                1920 => 0,
                1930 => 0,
                1940 => 0,
                1950 => 0,
                1960 => 0,
            ],
            $result->series,
            'Anna',
            'Anna peaks twice — in the 1850s and again in the 1900s',
        );

        self::assertSame(3, $result->series['Hans'][1950] ?? null);
        self::assertSame(2, $result->series['Friedrich'][1860] ?? null);
        self::assertSame(0, $result->series['Friedrich'][1900] ?? null);
    }

    /**
     * BCE given-name births fold into negative decade keys, because the date index
     * stores a year before the common era as a negative number. name-trends-bce.ged
     * seeds five "Gaius" in the 50s B.C. (decade −50) and three "Marcus" in the
     * 40s B.C. (decade −40); both clear top-N so the dense decade axis stays
     * BCE-bounded (−50…−40, oldest first) with no CE-straddle. The view renders
     * the keys through DecadeName as "50s BCE" / "40s BCE".
     */
    #[Test]
    public function countByDecadeBucketsBceBirthsIntoNegativeDecades(): void
    {
        $tree   = $this->importFixtureTree('name-trends-bce.ged');
        $result = (new GivenNameTrendsRepository($tree, new DatedEvents($tree)))->countByDecade(10);

        self::assertSame([-50, -40], $result->decades);
        self::assertSame(['Gaius', 'Marcus'], $result->names);
        PayloadNarrowing::assertValueAt([-50 => 5, -40 => 0], $result->series, 'Gaius');
        PayloadNarrowing::assertValueAt([-50 => 0, -40 => 3], $result->series, 'Marcus');
    }

    /**
     * The reported bug (issue #135): a birth written in a non-Gregorian calendar
     * must bucket into the Gregorian decade it actually occurred in, not its
     * native-calendar year. name-trends-non-gregorian.ged seeds three "Napoleon"
     * born `@#DFRENCH R@ 1 VEND 12` (An XII = 1803) and two "Moses" born
     * `@#DHEBREW@ 1 TSH 5661` (= 1900). The former must land in the 1800s decade
     * (NOT decade 10, the literal An-XII year the old raw-GEDCOM scan produced)
     * and the latter in the 1900s (NOT decade 5660).
     */
    #[Test]
    public function countByDecadeConvertsNonGregorianBirthsToTheirGregorianDecade(): void
    {
        $tree   = $this->importFixtureTree('name-trends-non-gregorian.ged');
        $result = (new GivenNameTrendsRepository($tree, new DatedEvents($tree)))->countByDecade(10);

        self::assertSame(range(1800, 1900, 10), $result->decades);
        self::assertSame(['Napoleon', 'Moses'], $result->names);

        $napoleon = $result->series['Napoleon'] ?? self::fail(sprintf('no series %s', 'Napoleon'));
        PayloadNarrowing::assertValueAt(3, $napoleon, 1800, 'French Republican An XII → the 1800s decade.');

        $moses = $result->series['Moses'] ?? self::fail(sprintf('no series %s', 'Moses'));
        PayloadNarrowing::assertValueAt(2, $moses, 1900, 'Hebrew 5661 → the 1900s decade.');

        // The native-year buckets the old raw-GEDCOM scan produced must not exist.
        self::assertArrayNotHasKey(10, $result->series['Napoleon'], 'An XII is not bucketed as Gregorian year 12.');
        self::assertArrayNotHasKey(5660, $result->series['Moses'], 'Hebrew 5661 is not bucketed as year 5661.');
    }

    /**
     * Asking for a top-N smaller than the distinct-name count truncates the
     * result to exactly that many bands and to the decades where at least one
     * of those bands actually has data. Within each kept decade the series rows
     * stay dense — missing entries default to 0.
     */
    #[Test]
    public function countByDecadeRespectsTheTopNLimit(): void
    {
        $tree   = $this->importFixtureTree('name-trends.ged');
        $result = (new GivenNameTrendsRepository($tree, new DatedEvents($tree)))->countByDecade(2);

        self::assertSame(['Anna', 'Hans'], $result->names);

        // Decade range still spans the entire population's birth history
        // (1850–1960). The smaller top-N only narrows the bands, never
        // the x-axis.
        self::assertCount(12, $result->decades);
        self::assertSame(1850, $result->decades[0]);
        self::assertSame(1960, $result->decades[11]);

        $anna = $result->series['Anna'] ?? self::fail(sprintf('no series %s', 'Anna'));
        PayloadNarrowing::assertValueAt(2, $anna, 1850);
        PayloadNarrowing::assertValueAt(1, $anna, 1900);
        PayloadNarrowing::assertValueAt(0, $anna, 1950);

        $hans = $result->series['Hans'] ?? self::fail(sprintf('no series %s', 'Hans'));
        PayloadNarrowing::assertValueAt(3, $hans, 1950);
    }

    /**
     * Spelling variants fold into one stream band labelled with the dominant
     * spelling. The fixture's José (1850, 1860) and Jose (1870) share a fold
     * key, so the band is labelled "José" and carries the 1870 birth too —
     * proving the variant's decade counts under the dominant name rather than
     * splitting into its own band.
     */
    #[Test]
    public function countByDecadeFoldsSpellingVariantsUnderTheDominantName(): void
    {
        $tree   = $this->importFixtureTree('given-name-fold.ged');
        $result = (new GivenNameTrendsRepository($tree, new DatedEvents($tree)))->countByDecade(10);

        self::assertContains('José', $result->names);
        self::assertContains('Sofia', $result->names);
        self::assertNotContains('Jose', $result->names);
        self::assertNotContains('Sofía', $result->names);

        // The folded band spans the variant's decade: José in the 1850s/1860s
        // plus the folded-in Jose in the 1870s, each a single birth.
        $jose = $result->series['José'] ?? self::fail(sprintf('no series %s', 'José'));
        PayloadNarrowing::assertValueAt(1, $jose, 1850);
        PayloadNarrowing::assertValueAt(1, $jose, 1860);
        PayloadNarrowing::assertValueAt(1, $jose, 1870);
    }

    /**
     * The last-year aggregate keeps the same top-N-by-frequency selection as the
     * decade series, but reports each name's most recent birth year and orders
     * the result by that year, descending. The fixture's most recent births per
     * name are Anna 1900, Friedrich 1865, Maria 1905, Hans 1955, Lisa 1960; the
     * undated individual is skipped. With a reference year of 1980 and the
     * default 25-year active window, only names last seen in 1955 or later
     * (Hans, Lisa) count as active.
     */
    #[Test]
    public function lastYearByNameReportsMostRecentYearAndActiveFlag(): void
    {
        $tree   = $this->importFixtureTree('name-trends.ged');
        $result = (new GivenNameTrendsRepository($tree, new DatedEvents($tree)))->lastYearByName(10, 1980);

        self::assertSame(
            [
                ['name' => 'Lisa', 'lastYear' => 1960, 'total' => 1, 'isActive' => true],
                ['name' => 'Hans', 'lastYear' => 1955, 'total' => 3, 'isActive' => true],
                ['name' => 'Maria', 'lastYear' => 1905, 'total' => 2, 'isActive' => false],
                ['name' => 'Anna', 'lastYear' => 1900, 'total' => 3, 'isActive' => false],
                ['name' => 'Friedrich', 'lastYear' => 1865, 'total' => 2, 'isActive' => false],
            ],
            $result,
        );
    }

    /**
     * Selection is purely the top-N most frequent names — no active/extinct
     * balancing. With a top-2 request and a 1984 reference year (25-year window
     * → active from 1959), the two most frequent names are Anna (3) and Hans (3);
     * both are picked and ordered by last year descending (Hans 1955, Anna 1900),
     * each flagged inactive since 1955 and 1900 both predate 1959. The active but
     * single-occurrence Lisa (1960) is NOT surfaced — v1 never reserves a slot
     * for an active name over a more frequent one.
     */
    #[Test]
    public function lastYearByNameSelectsTopNByFrequencyWithoutBalancing(): void
    {
        $tree   = $this->importFixtureTree('name-trends.ged');
        $result = (new GivenNameTrendsRepository($tree, new DatedEvents($tree)))->lastYearByName(2, 1984);

        self::assertSame(
            [
                ['name' => 'Hans', 'lastYear' => 1955, 'total' => 3, 'isActive' => false],
                ['name' => 'Anna', 'lastYear' => 1900, 'total' => 3, 'isActive' => false],
            ],
            $result,
            'v1 takes the two most frequent names regardless of active status — Lisa is not reserved a slot',
        );
    }

    /**
     * The last-year aggregate folds spelling variants under the dominant form,
     * exactly like the decade series. In `given-name-fold.ged` José (×2) + Jose
     * (×1) share a fold key — one row labelled "José" with total 3 and the
     * latest of the three births (1870) — and Sofia (×2) + Sofía (×1) likewise
     * fold to "Sofia". Ordered by last year descending: Wilhelm (1880) leads,
     * then the José/Sofia pair tied at 1870 break on the display name.
     */
    #[Test]
    public function lastYearByNameFoldsSpellingVariantsUnderTheDominantName(): void
    {
        $tree   = $this->importFixtureTree('given-name-fold.ged');
        $result = (new GivenNameTrendsRepository($tree, new DatedEvents($tree)))->lastYearByName(10, 2000);

        self::assertSame(
            [
                ['name' => 'Wilhelm', 'lastYear' => 1880, 'total' => 1, 'isActive' => false],
                ['name' => 'José', 'lastYear' => 1870, 'total' => 3, 'isActive' => false],
                ['name' => 'Sofia', 'lastYear' => 1870, 'total' => 3, 'isActive' => false],
            ],
            $result,
        );
    }

    /**
     * Messy GIVN fields must not leak regnal numbers or parenthetical titles
     * into either card (issue #156). The fixture pairs three "William II" and
     * two "John (King)" — whose bare given names William / John must rank, while
     * the regnal "II" and the title "(King)" must vanish — with a control "Anna
     * Maria" that has to survive as two intact tokens. Asserting the full names
     * list across both `countByDecade` and `lastYearByName` is the discriminator:
     * before the tokenizer fix "II" (×3) and "(King)" (×2) ranked as their own
     * bands, and the William band would have carried only the leftover "II".
     */
    #[Test]
    public function bothCardsStripRegnalAndTitleNoiseFromMessyGivnFields(): void
    {
        $tree = $this->importFixtureTree('given-name-noisy.ged');
        $repo = new GivenNameTrendsRepository($tree, new DatedEvents($tree));

        $trends = $repo->countByDecade(10);

        // William (×3), John (×2) and the control's two tokens Anna / Maria
        // (×1 each) are the only bands; the regnal "II" and the title "(King)"
        // never surface.
        self::assertSame(['William', 'John', 'Anna', 'Maria'], $trends->names);
        self::assertNotContains('II', $trends->names);
        self::assertNotContains('(King)', $trends->names);

        // The William band folds all three regnal records — it is not split
        // into a "William" band plus a leftover "II" band.
        self::assertSame(3, $trends->series['William'][1850] ?? null);

        $lastYear = $repo->lastYearByName(10, 1980);
        $names    = array_column($lastYear, 'name');

        self::assertNotContains('II', $names);
        self::assertNotContains('(King)', $names);

        // Ordered by most recent birth descending, the 1900 control pair leads
        // (tie broken on the display name), then John (1861), then William
        // (1852) — each carrying its folded total, not a noise-split count.
        self::assertSame(
            [
                ['name' => 'Anna', 'lastYear' => 1900, 'total' => 1, 'isActive' => false],
                ['name' => 'Maria', 'lastYear' => 1900, 'total' => 1, 'isActive' => false],
                ['name' => 'John', 'lastYear' => 1861, 'total' => 2, 'isActive' => false],
                ['name' => 'William', 'lastYear' => 1852, 'total' => 3, 'isActive' => false],
            ],
            $lastYear,
        );
    }

    /**
     * The "no given name" placeholder (`@P.N.`) is not a real name. The
     * dedicated fixture pairs two dated "Anna" births (1900, 1910) with a third
     * individual who has only the placeholder and a 2010 birth. The aggregator
     * must drop the placeholder from both the decade series and the last-year
     * list — and because it is dropped before the decade range is computed, the
     * 2010 birth never widens the x-axis past the 1910s.
     */
    #[Test]
    public function excludesTheNoGivenNamePlaceholder(): void
    {
        $tree = $this->importFixtureTree('given-name-placeholder.ged');
        $repo = new GivenNameTrendsRepository($tree, new DatedEvents($tree));

        $trends = $repo->countByDecade(20);
        self::assertSame(['Anna'], $trends->names);
        self::assertNotContains('@P.N.', $trends->names);
        // The placeholder's 2010 birth must not widen the range past 1910.
        self::assertSame([1900, 1910], $trends->decades);

        $lastYear = $repo->lastYearByName(20);
        self::assertSame(['Anna'], array_column($lastYear, 'name'));
        self::assertNotContains('@P.N.', array_column($lastYear, 'name'));
    }

    /**
     * Individuals whose pointers are digits only are matched to their birth
     * year like any other: PHP turns a digit-only key into an integer, and the
     * match of a name to its birth year must still find it. A leading zero keeps
     * the pointer a string, a ranged birth counts with its lower bound and an
     * individual without a birth is left out.
     */
    #[Test]
    public function matchesNamesToBirthYearsForDigitOnlyPointers(): void
    {
        $tree   = $this->importFixtureTree('name-trends-numeric-xref.ged');
        $result = (new GivenNameTrendsRepository($tree, new DatedEvents($tree)))->countByDecade(10);

        self::assertSame(['Anna'], $result->names);
        self::assertSame([1900, 1910, 1920], $result->decades);
        self::assertSame(
            [
                1900 => 1,
                1910 => 1,
                1920 => 1,
            ],
            $result->series['Anna'] ?? null,
        );
    }

    /**
     * The decade series and the last-year list read the names and the birth
     * years once between them. The second card after the first costs no query,
     * and its result is the one it gives on a repository of its own.
     */
    #[Test]
    public function theTwoCardsReadTheNamesAndYearsOnlyOnce(): void
    {
        $tree = $this->importFixtureTree('name-trends.ged');
        $repo = new GivenNameTrendsRepository($tree, new DatedEvents($tree));

        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();

        $repo->countByDecade(10);
        $afterFirstCard = count(DB::connection()->getQueryLog());

        $shared          = $repo->lastYearByName(10, 1980);
        $afterSecondCard = count(DB::connection()->getQueryLog());

        DB::connection()->disableQueryLog();

        self::assertGreaterThan(0, $afterFirstCard);
        self::assertSame($afterFirstCard, $afterSecondCard);
        self::assertSame(
            (new GivenNameTrendsRepository($tree, new DatedEvents($tree)))->lastYearByName(10, 1980),
            $shared,
        );
    }
}
