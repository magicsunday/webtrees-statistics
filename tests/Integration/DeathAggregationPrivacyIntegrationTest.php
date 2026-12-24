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
use MagicSunday\Webtrees\ModuleBase\Support\Locale\IsoCountryMap;
use MagicSunday\Webtrees\Statistic\Model\Mortality\MortalityAnomaly;
use MagicSunday\Webtrees\Statistic\Repository\FamilyRepository;
use MagicSunday\Webtrees\Statistic\Repository\LifeSpanRepository;
use MagicSunday\Webtrees\Statistic\Support\Database\DatedEvents;
use MagicSunday\Webtrees\Statistic\Support\Database\LivingIds;
use MagicSunday\Webtrees\Statistic\Support\Database\NonBirthLinks;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\VisibleDeathYears;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

use function array_fill;
use function array_key_last;
use function array_push;
use function range;
use function str_replace;
use function strlen;

/**
 * Checks that the cards on years with many deaths count only the deaths, families
 * and links that the viewer may see.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class DeathAggregationPrivacyIntegrationTest extends AbstractIntegrationTestCase
{
    /**
     * The years of the sibling death clusters with the number of siblings and of
     * families.
     *
     * @param Tree $tree The tree the statistics are computed for
     *
     * @return list<array{int, int, int}>
     */
    private function clusters(Tree $tree): array
    {
        $repository = new FamilyRepository(
            $tree,
            new VisibleDeathYears($tree, new DatedEvents($tree)),
            new LivingIds($tree),
            new NonBirthLinks($tree),
        );
        $clusters = [];

        foreach ($repository->getSiblingDeathClusters() as $cluster) {
            $clusters[] = [$cluster->year, $cluster->siblings, $cluster->families];
        }

        return $clusters;
    }

    /**
     * The years that the mortality card reports as outliers.
     *
     * @param Tree $tree The tree the statistics are computed for
     *
     * @return list<MortalityAnomaly>
     */
    private function outliers(Tree $tree): array
    {
        return (new LifeSpanRepository(
            $tree,
            $this->statisticsData($tree),
            new IsoCountryMap(),
            new DatedEvents($tree),
            new LivingIds($tree),
            new VisibleDeathYears($tree, new DatedEvents($tree)),
        ))->mortalityAnomalies();
    }

    /**
     * A tree with one person for each of the given deaths and two more deaths in
     * each year of the window around 1916.
     *
     * @param string       $name   The name of the tree
     * @param list<string> $deaths The GEDCOM lines of the death of each person
     *
     * @return Tree The imported tree
     */
    private function treeWithDeaths(string $name, array $deaths): Tree
    {
        foreach (range(1906, 1926) as $year) {
            array_push($deaths, ...array_fill(0, 2, "1 DEAT\n2 DATE {$year}\n"));
        }

        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach ($deaths as $index => $death) {
            $gedcom .= "0 @I{$index}@ INDI\n" . $death;
        }

        return $this->importGedcomTree($name, $gedcom . "0 TRLR\n");
    }

    /**
     * The GEDCOM text of families that each lost their children in 1850. One place
     * in the last family carries a restriction.
     *
     * @param list<int> $children    The number of children of each family
     * @param string    $place       The restricted place
     * @param string    $restriction The restriction
     *
     * @return string The GEDCOM text
     */
    private static function families(array $children, string $place, string $restriction): string
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";
        $last   = array_key_last($children);

        foreach ($children as $family => $count) {
            $record = "0 @F{$family}@ FAM\n";

            if (($family === $last) && ($place === 'family')) {
                $record .= "1 RESN {$restriction}\n";
            }

            foreach (range(1, $count) as $child) {
                $line = static fn (string $name): string => ($family === $last) && ($child === 1) && ($place === $name)
                    ? "2 RESN {$restriction}\n"
                    : '';

                $record .= "1 CHIL @C{$family}{$child}@\n" . $line('child link');
                $gedcom .= "0 @C{$family}{$child}@ INDI\n1 NAME Kind /Test/\n"
                    . "1 DEAT\n2 DATE 1850\n" . $line('death')
                    . "1 FAMC @F{$family}@\n" . $line('family link');
            }

            $gedcom .= $record;
        }

        return $gedcom . "0 TRLR\n";
    }

    /**
     * A visitor gets the year of the earliest death that is visible, the
     * administrator the earliest of all. The member also sees the death with the
     * `privacy` restriction. A death before the common era has no entry.
     */
    #[Test]
    public function theDeathYearIsTheOneOfTheEarliestVisibleDeath(): void
    {
        $tree = $this->importGedcomTree(
            'visible-death-years',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @1@ INDI\n1 DEAT\n2 DATE 1850\n"
            . "0 @FACT@ INDI\n1 DEAT\n2 DATE 1851\n2 RESN confidential\n"
            . "0 @RECORD@ INDI\n1 RESN confidential\n1 DEAT\n2 DATE 1852\n"
            . "0 @MEMBER@ INDI\n1 DEAT\n2 DATE 1853\n2 RESN privacy\n"
            . "0 @TWICE@ INDI\n1 DEAT\n2 DATE 1854\n2 RESN confidential\n1 DEAT\n2 DATE 1860\n"
            . "0 @BCE@ INDI\n1 DEAT\n2 DATE @#DJULIAN@ 50 B.C.\n"
            . "0 TRLR\n",
        );

        $years = static fn (): array => (new VisibleDeathYears($tree, new DatedEvents($tree)))->all();

        self::assertEquals(
            [1 => 1850, 'FACT' => 1851, 'RECORD' => 1852, 'MEMBER' => 1853, 'TWICE' => 1854],
            $years(),
            'the administrator',
        );

        Auth::logout();

        self::assertEquals([1 => 1850, 'TWICE' => 1860], $years(), 'the visitor');

        $this->loginAsMember($tree);

        self::assertEquals([1 => 1850, 'MEMBER' => 1853, 'TWICE' => 1860], $years(), 'the member');
    }

    /**
     * Two cards ask for the years, the second one costs no query.
     */
    #[Test]
    public function theDeathYearsAreReadOncePerRequest(): void
    {
        $tree       = $this->importGedcomTree('death-years-once', self::families([2], '', ''));
        $deathYears = new VisibleDeathYears($tree, new DatedEvents($tree));
        $first      = $deathYears->all();
        $connection = DB::connection();

        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            self::assertSame($first, $deathYears->all());
            self::assertSame([], $connection->getQueryLog());
        } finally {
            $connection->disableQueryLog();
        }
    }

    /**
     * A hidden death neither raises the count of a year nor brings the events of its
     * country into it. Of the two people who died in Germany in 1916, one has a
     * hidden death.
     */
    #[Test]
    public function aMortalityOutlierCountsOnlyVisibleDeathsAndPlaces(): void
    {
        $deaths = array_fill(0, 10, "1 DEAT\n2 DATE 1916\n");

        array_push(
            $deaths,
            "1 DEAT\n2 DATE 1916\n2 PLAC Berlin, Germany\n",
            "1 DEAT\n2 DATE 1916\n2 PLAC Berlin, Germany\n2 RESN confidential\n",
        );

        $tree          = $this->treeWithDeaths('mortality-privacy', $deaths);
        $administrator = $this->outliers($tree);

        self::assertCount(1, $administrator);
        self::assertSame(14, $administrator[0]->deaths);
        self::assertSame(['First World War (1914–1918)'], $administrator[0]->events);

        Auth::logout();

        $visitor = $this->outliers($tree);

        self::assertCount(1, $visitor);
        self::assertSame(1916, $visitor[0]->year);
        self::assertSame(13, $visitor[0]->deaths);
        self::assertSame([], $visitor[0]->events);
    }

    /**
     * The place of a hidden death does not count for a person whose other death is
     * visible. Both people have a visible death in 1916 without a place and a hidden
     * one in Germany.
     */
    #[Test]
    public function theCountryOfAHiddenDeathBringsNoEvents(): void
    {
        $deaths = [
            ...array_fill(0, 10, "1 DEAT\n2 DATE 1916\n"),
            ...array_fill(0, 2, "1 DEAT\n2 DATE 1916\n2 PLAC Berlin, Germany\n2 RESN confidential\n1 DEAT\n2 DATE 1916\n"),
        ];

        $tree          = $this->treeWithDeaths('mortality-hidden-place', $deaths);
        $administrator = $this->outliers($tree);

        self::assertCount(1, $administrator);
        self::assertSame(['First World War (1914–1918)'], $administrator[0]->events);

        Auth::logout();

        $visitor = $this->outliers($tree);

        self::assertCount(1, $visitor);
        self::assertSame([], $visitor[0]->events);
    }

    /**
     * The places in a family that a restriction can hide.
     *
     * @return array<string, array{string}>
     */
    public static function restrictedPlaceProvider(): array
    {
        return [
            'the family record'            => ['family'],
            'the death of a child'         => ['death'],
            'the child link of the family' => ['child link'],
            'the family link of the child' => ['family link'],
        ];
    }

    /**
     * A year needs two families that each lost two children. One of the two families
     * falls short for a visitor when a part of it is hidden.
     *
     * @param string $place The restricted place
     */
    #[Test]
    #[DataProvider('restrictedPlaceProvider')]
    public function aSiblingDeathClusterNeedsVisibleFamiliesLinksAndDeaths(string $place): void
    {
        $tree = $this->importGedcomTree('sibling-deaths-privacy', self::families([2, 2], $place, 'confidential'));

        self::assertSame([[1850, 4, 2]], $this->clusters($tree), 'the administrator');

        Auth::logout();

        self::assertSame([], $this->clusters($tree), 'the visitor');
    }

    /**
     * A hidden link takes one sibling out of the count and leaves the family in it.
     */
    #[Test]
    public function aSiblingDeathClusterLeavesOutTheHiddenSiblingAlone(): void
    {
        $tree = $this->importGedcomTree('sibling-deaths-one-hidden', self::families([2, 3], 'child link', 'confidential'));

        self::assertSame([[1850, 5, 2]], $this->clusters($tree), 'the administrator');

        Auth::logout();

        self::assertSame([[1850, 4, 2]], $this->clusters($tree), 'the visitor');
    }

    /**
     * The `privacy` restriction hides a family from a visitor and not from a member.
     */
    #[Test]
    public function aMemberSeesTheSiblingDeathsThatAVisitorDoesNot(): void
    {
        $tree = $this->importGedcomTree('sibling-deaths-member', self::families([2, 2], 'family', 'privacy'));

        Auth::logout();

        self::assertSame([], $this->clusters($tree), 'the visitor');

        $this->loginAsMember($tree);

        self::assertSame([[1850, 4, 2]], $this->clusters($tree), 'the member');
    }

    /**
     * The events that name a family without a family link of the person.
     *
     * @return array<string, array{string}>
     */
    public static function familyEventProvider(): array
    {
        return [
            'an adoption' => ["1 ADOP\n2 FAMC @F1@\n3 ADOP BOTH\n"],
            'a birth'     => ["1 BIRT\n2 FAMC @F1@\n"],
        ];
    }

    /**
     * An event can be the only statement that names the family of a child. The child
     * counts as a sibling when the viewer may see the event.
     *
     * @param string $event The event of the second child of the family
     */
    #[Test]
    #[DataProvider('familyEventProvider')]
    public function aSiblingDeathClusterNeedsAVisibleStatementOfTheLink(string $event): void
    {
        foreach (['' => [[1850, 4, 2]], "2 RESN confidential\n" => []] as $restriction => $expected) {
            $gedcom = str_replace(
                ["1 CHIL @C12@\n", "1 FAMC @F1@\n0 @F1@"],
                ['', $event . $restriction . '0 @F1@'],
                self::families([2, 2], '', ''),
            );

            $tree = $this->importGedcomTree('sibling-deaths-event-' . strlen($restriction), $gedcom);

            self::assertSame([[1850, 4, 2]], $this->clusters($tree), 'the administrator');

            $administrator = Auth::user();

            Auth::logout();

            self::assertSame($expected, $this->clusters($tree), 'the visitor');

            Auth::login($administrator);
        }
    }

    /**
     * A child whose event is hidden still counts when the family names the child,
     * because the page of the family shows it.
     */
    #[Test]
    public function aSiblingDeathClusterTakesTheVisibleStatementOfTheFamily(): void
    {
        $gedcom = str_replace(
            "1 FAMC @F1@\n0 @F1@",
            "1 ADOP\n2 FAMC @F1@\n2 RESN confidential\n0 @F1@",
            self::families([2, 2], '', ''),
        );

        $tree = $this->importGedcomTree('sibling-deaths-family-statement', $gedcom);

        Auth::logout();

        self::assertSame([[1850, 4, 2]], $this->clusters($tree), 'the visitor');
    }

    /**
     * A family with a line that the host rejects does not count, and the other
     * families still do.
     */
    #[Test]
    public function aFamilyWithAMalformedRecordDoesNotCount(): void
    {
        $gedcom = str_replace("0 @F2@ FAM\n", "0 @F2@ FAM\n1 9FOO x\n", self::families([2, 2, 2], '', ''));

        self::assertSame([[1850, 4, 2]], $this->clusters($this->importGedcomTree('sibling-deaths-malformed', $gedcom)));
    }

    /**
     * A member whose stored record has a line that the host rejects takes the own
     * family out of the count, the other families still count.
     */
    #[Test]
    public function aMalformedMemberRecordTakesOutItsFamilyAlone(): void
    {
        $tree = $this->importGedcomTree('sibling-deaths-malformed-member', self::families([2, 2, 3], '', ''));

        DB::table('individuals')
            ->where('i_file', '=', $tree->id())
            ->where('i_id', '=', 'C21')
            ->update(['i_gedcom' => "0 @C21@ INDI\n1 9FOO x\n1 FAMC @F2@"]);

        self::assertSame([[1850, 4, 2]], $this->clusters($tree));
    }

    /**
     * Records that lead from the last family of the tree to a malformed one.
     *
     * @return array<string, array{array<string, string>, bool}>
     */
    public static function malformedRelativeProvider(): array
    {
        return [
            'another family of a child' => [
                ["1 FAMC @F2@\n0 @C22@" => "1 FAMC @F2@\n1 FAMC @F9@\n0 @C22@"],
                false,
            ],
            'the marriage of a child that the family does not name' => [
                [
                    "1 CHIL @C21@\n"       => '',
                    "1 FAMC @F2@\n0 @C22@" => "1 FAMC @F2@\n1 FAMS @F9@\n0 @C22@",
                ],
                false,
            ],
            'the parents of an undated father, for a visitor' => [
                ["0 @F2@ FAM\n" => "0 @H@ INDI\n1 FAMC @F9@\n0 @F2@ FAM\n1 HUSB @H@\n"],
                true,
            ],
        ];
    }

    /**
     * The visibility checks of the host read relatives. A family for which they meet
     * a malformed record is left out, and the other families still count.
     *
     * @param array<string, string> $changes   The changes to the text of the tree
     * @param bool                  $asVisitor Whether a visitor looks at the tree
     */
    #[Test]
    #[DataProvider('malformedRelativeProvider')]
    public function aMalformedRelativeTakesOutItsFamilyAlone(array $changes, bool $asVisitor): void
    {
        $gedcom = str_replace("0 TRLR\n", "0 @F9@ FAM\n1 9FOO x\n0 TRLR\n", self::families([2, 2, 3], '', ''));

        foreach ($changes as $search => $replace) {
            self::assertStringContainsString($search, $gedcom);

            $gedcom = str_replace($search, $replace, $gedcom);
        }

        $tree = $this->importGedcomTree('sibling-deaths-malformed-relative', $gedcom);

        if ($asVisitor) {
            $this->actAsVisitorWithLivingHidden($tree);
        }

        self::assertSame([[1850, 4, 2]], $this->clusters($tree));
    }

    /**
     * A tree with more dated deaths than one block of records holds.
     */
    #[Test]
    public function theDeathYearsCoverEveryBlockOfRecords(): void
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach (range(1, 1001) as $number) {
            $gedcom .= "0 @I{$number}@ INDI\n1 DEAT\n2 DATE 1850\n";
        }

        $tree = $this->importGedcomTree('death-years-blocks', $gedcom . "0 TRLR\n");

        self::assertCount(1001, (new VisibleDeathYears($tree, new DatedEvents($tree)))->all());
    }
}
