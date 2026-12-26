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
use Fisharebest\Webtrees\Factories\CacheFactory;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use MagicSunday\Webtrees\Statistic\Model\Ranking\RankingEntry;
use MagicSunday\Webtrees\Statistic\Repository\FamilyRankingRepository;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\VisibleFamily;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\VisibleRanking;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use stdClass;

use function array_column;
use function str_replace;

/**
 * The rankings of families and persons count what the viewer may see.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class FamilyRankingPrivacyIntegrationTest extends AbstractIntegrationTestCase
{
    /**
     * A husband with two families. `F1` has the given number of children, `F2` one
     * child. The first child of `F1` has a family with a child of its own.
     *
     * @param int                   $children     The number of children of `F1`
     * @param array<string, string> $restrictions The restriction by the restricted record or link
     *
     * @return string The GEDCOM text
     */
    private static function gedcom(int $children, array $restrictions = []): string
    {
        $line = static fn (string $place, int $level): string => isset($restrictions[$place])
            ? "{$level} RESN {$restrictions[$place]}\n"
            : '';

        $dead   = "1 BIRT\n2 DATE 1801\n1 DEAT\n2 DATE 1880\n";
        $people = "0 @H@ INDI\n1 NAME Hans /Test/\n1 SEX M\n{$dead}1 FAMS @F1@\n1 FAMS @F2@\n";
        $links  = '';

        for ($number = 1; $number <= $children; ++$number) {
            $people .= "0 @C{$number}@ INDI\n1 NAME Kind /Test/\n1 SEX M\n" . $line('C' . $number, 1) . $dead . "1 FAMC @F1@\n"
                . (($number === 1) ? "1 FAMS @F3@\n" : '');
            $links .= "1 CHIL @C{$number}@\n" . $line('link ' . $number, 2);
        }

        return "0 HEAD\n1 CHAR UTF-8\n" . $people
            . "0 @D@ INDI\n1 NAME Dora /Test/\n1 SEX F\n{$dead}1 FAMC @F2@\n"
            . "0 @G@ INDI\n1 NAME Gerd /Test/\n1 SEX M\n{$dead}1 FAMC @F3@\n"
            . "0 @F1@ FAM\n" . $line('F1', 1) . "1 HUSB @H@\n" . $links
            . "0 @F2@ FAM\n1 HUSB @H@\n1 CHIL @D@\n"
            . "0 @F3@ FAM\n" . $line('F3', 1) . "1 HUSB @C1@\n1 CHIL @G@\n"
            . "0 TRLR\n";
    }

    /**
     * @param list<RankingEntry> $entries The rows of a card
     *
     * @return array<array-key, int> The numbers by XREF, in the order of the ranking
     */
    private static function numbers(array $entries): array
    {
        return array_column($entries, 'value', 'xref');
    }

    /**
     * @param FamilyRankingRepository $ranking The rankings of a tree
     *
     * @return array{string|null, int|null} The XREF of the largest family and the highest number of children of a person
     */
    private static function holders(FamilyRankingRepository $ranking): array
    {
        return [
            $ranking->largestFamilyRecord()?->family->xref(),
            $ranking->mostChildrenPerPersonRecord()?->count,
        ];
    }

    /**
     * @param array<string, int> $expected The number expected for each candidate, by XREF
     *
     * @return Collection<int, stdClass> The rows as the database returns them
     */
    private static function rows(array $expected): Collection
    {
        $rows = new Collection();

        foreach ($expected as $xref => $most) {
            $row       = new stdClass();
            $row->xref = $xref;
            $row->most = $most;

            $rows->push($row);
        }

        return $rows;
    }

    /**
     * Import a tree that hides the relationships of hidden records as well.
     *
     * @param string $name   The name of the tree
     * @param string $gedcom The GEDCOM text
     *
     * @return Tree The tree
     */
    private function tree(string $name, string $gedcom): Tree
    {
        $tree = $this->importGedcomTree($name, $gedcom);

        $tree->setPreference('SHOW_PRIVATE_RELATIONSHIPS', '0');

        return $tree;
    }

    /**
     * A hidden family leaves every ranking and the next one moves up.
     */
    #[Test]
    public function aHiddenFamilyLeavesTheRankings(): void
    {
        $tree    = $this->tree('ranking-hidden-family', self::gedcom(3, ['F1' => 'confidential']));
        $ranking = new FamilyRankingRepository($tree);

        self::assertSame(['F1' => 3, 'F2' => 1, 'F3' => 1], self::numbers($ranking->topLargestFamilies(3)));
        self::assertSame(['F1' => 1], self::numbers($ranking->topGrandchildFamilies(3)));
        self::assertSame(['F1', 4], self::holders($ranking));

        Auth::logout();

        self::assertSame(['F2' => 1, 'F3' => 1], self::numbers($ranking->topLargestFamilies(3)));
        self::assertSame([], $ranking->topGrandchildFamilies(3));
        self::assertSame(['F2', 1], self::holders($ranking));

        // The only child of `C1` equals the remaining child of `H`.
        self::assertSame('C1', $ranking->mostChildrenPerPersonRecord()?->individual->xref());
    }

    /**
     * A hidden link to a child lowers the number of the family and of the parent.
     */
    #[Test]
    public function aHiddenLinkToAChildDoesNotCount(): void
    {
        $tree = $this->tree('ranking-hidden-child', self::gedcom(4, ['link 2' => 'confidential']));

        Auth::logout();

        $ranking = new FamilyRankingRepository($tree);

        self::assertSame(['F1' => 3], self::numbers($ranking->topLargestFamilies(1)));
        self::assertSame(4, $ranking->mostChildrenPerPersonRecord()?->count);
    }

    /**
     * A hidden person does not hold the record, although the family with the most
     * children stays visible.
     */
    #[Test]
    public function aHiddenPersonLeavesTheRecordOfTheMostChildren(): void
    {
        $ranking = new FamilyRankingRepository($this->tree(
            'ranking-hidden-person',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @H1@ INDI\n1 RESN confidential\n1 SEX M\n1 DEAT Y\n1 FAMS @F1@\n"
            . "0 @H2@ INDI\n1 SEX M\n1 DEAT Y\n1 FAMS @F2@\n"
            . "0 @C1@ INDI\n1 DEAT Y\n1 FAMC @F1@\n"
            . "0 @C2@ INDI\n1 DEAT Y\n1 FAMC @F1@\n"
            . "0 @C3@ INDI\n1 DEAT Y\n1 FAMC @F2@\n"
            . "0 @F1@ FAM\n1 RESN none\n1 HUSB @H1@\n1 CHIL @C1@\n1 CHIL @C2@\n"
            . "0 @F2@ FAM\n1 HUSB @H2@\n1 CHIL @C3@\n"
            . "0 TRLR\n",
        ));

        $holder = $ranking->mostChildrenPerPersonRecord();

        self::assertSame('H1', $holder?->individual->xref());
        self::assertSame(2, $holder->count);

        Auth::logout();

        $holder = $ranking->mostChildrenPerPersonRecord();

        self::assertSame('H2', $holder?->individual->xref());
        self::assertSame(1, $holder->count);
        self::assertSame(['F1' => 2], self::numbers($ranking->topLargestFamilies(1)));
    }

    /**
     * No visible person has a child, so nobody holds the record.
     */
    #[Test]
    public function theOnlyParentIsHiddenAndNobodyHoldsTheRecord(): void
    {
        $ranking = new FamilyRankingRepository($this->tree(
            'ranking-no-holder',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @H1@ INDI\n1 RESN confidential\n1 DEAT Y\n1 FAMS @F1@\n"
            . "0 @C1@ INDI\n1 DEAT Y\n1 FAMC @F1@\n"
            . "0 @F1@ FAM\n1 RESN none\n1 HUSB @H1@\n1 CHIL @C1@\n"
            . "0 TRLR\n",
        ));

        self::assertSame(1, $ranking->mostChildrenPerPersonRecord()?->count);

        Auth::logout();

        self::assertNull($ranking->mostChildrenPerPersonRecord());
    }

    /**
     * The largest family is hidden and its children are still named, because the
     * tree shows the relationships of hidden records. The next family takes its
     * place.
     */
    #[Test]
    public function aHiddenFamilyMakesRoomInTheRankingBySize(): void
    {
        $tree = $this->tree('ranking-hidden-largest', self::gedcom(3, ['F1' => 'confidential']));
        $tree->setPreference('SHOW_PRIVATE_RELATIONSHIPS', '1');

        $ranking = new FamilyRankingRepository($tree);

        self::assertSame(['F1' => 3], self::numbers($ranking->topLargestFamilies(1)));

        Auth::logout();

        self::assertSame(['F2' => 1], self::numbers($ranking->topLargestFamilies(1)));
        self::assertSame(['F2', 1], self::holders($ranking));
    }

    /**
     * A tree that shows the relationships of hidden records still names the children
     * of a hidden family. The family leaves the ranking all the same and the next
     * one takes its place.
     */
    #[Test]
    public function aHiddenFamilyMakesRoomInTheRankingByGrandchildren(): void
    {
        $tree = $this->tree(
            'ranking-hidden-grandparents',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @C1@ INDI\n1 DEAT Y\n1 FAMC @G1@\n1 FAMS @M1@\n"
            . "0 @C2@ INDI\n1 DEAT Y\n1 FAMC @G2@\n1 FAMS @M2@\n"
            . "0 @K1@ INDI\n1 DEAT Y\n1 FAMC @M1@\n"
            . "0 @K2@ INDI\n1 DEAT Y\n1 FAMC @M1@\n"
            . "0 @K3@ INDI\n1 DEAT Y\n1 FAMC @M2@\n"
            . "0 @G1@ FAM\n1 RESN confidential\n1 CHIL @C1@\n"
            . "0 @G2@ FAM\n1 CHIL @C2@\n"
            . "0 @M1@ FAM\n1 HUSB @C1@\n1 CHIL @K1@\n1 CHIL @K2@\n"
            . "0 @M2@ FAM\n1 HUSB @C2@\n1 CHIL @K3@\n"
            . "0 TRLR\n",
        );
        $tree->setPreference('SHOW_PRIVATE_RELATIONSHIPS', '1');

        $ranking = new FamilyRankingRepository($tree);

        self::assertSame(['G1' => 2], self::numbers($ranking->topGrandchildFamilies(1)));

        Auth::logout();

        self::assertSame(['G2' => 1], self::numbers($ranking->topGrandchildFamilies(1)));
    }

    /**
     * A tree that shows the relationships of hidden records counts a hidden child,
     * as webtrees does on the page of the family. The family has a rule of its own,
     * because it would be hidden along with the child otherwise.
     */
    #[Test]
    public function aHiddenChildCountsWhenTheTreeShowsItsRelationships(): void
    {
        $tree = $this->tree('ranking-shown-link', self::gedcom(4, ['F1' => 'none', 'C2' => 'confidential']));

        Auth::logout();

        self::assertSame(['F1' => 3], self::numbers((new FamilyRankingRepository($tree))->topLargestFamilies(1)));

        $tree->setPreference('SHOW_PRIVATE_RELATIONSHIPS', '1');

        self::assertSame(['F1' => 4], self::numbers((new FamilyRankingRepository($tree))->topLargestFamilies(1)));
    }

    /**
     * A child that waits for approval counts for an editor. The accepted number
     * still decides the order in which the families are checked, so the family
     * takes the first place only when the search reaches it.
     */
    #[Test]
    public function aChildThatAwaitsApprovalCountsForAFamilyThatIsChecked(): void
    {
        $tree   = $this->tree('ranking-pending', self::gedcom(2));
        $family = "0 @F2@ FAM\n1 HUSB @H@\n1 CHIL @D@";

        $this->addPendingChange($tree, 'F2', $family, $family . "\n1 CHIL @C1@\n1 CHIL @G@");
        $this->loginAsEditor($tree);

        $ranking = new FamilyRankingRepository($tree);

        self::assertSame(['F2' => 3, 'F1' => 2], self::numbers($ranking->topLargestFamilies(2)));
        self::assertSame(['F1' => 2], self::numbers($ranking->topLargestFamilies(1)));
    }

    /**
     * The accepted records decide who is checked for the most children, so the first
     * child of a person counts for an editor only once it is approved.
     */
    #[Test]
    public function aFirstChildThatAwaitsApprovalBringsNoPersonIn(): void
    {
        $family = "0 @F1@ FAM\n1 HUSB @H@";
        $tree   = $this->tree(
            'ranking-first-child',
            "0 HEAD\n1 CHAR UTF-8\n0 @H@ INDI\n1 SEX M\n1 FAMS @F1@\n0 @C1@ INDI\n1 SEX F\n" . $family . "\n0 TRLR\n",
        );

        $this->loginAsEditor($tree);
        $this->addPendingChange($tree, 'F1', $family, $family . "\n1 CHIL @C1@");
        Registry::cache(new CacheFactory());

        self::assertSame(1, Registry::familyFactory()->make('F1', $tree)?->numberOfChildren(), 'precondition: the editor sees the child');
        self::assertNull((new FamilyRankingRepository($tree))->mostChildrenPerPersonRecord());
    }

    /**
     * A child, a recorded number or a family link that an editor removed still counts
     * until the change is approved, as in the numbers that webtrees shows.
     *
     * @param string $xref The XREF of the changed record
     * @param string $line The removed line
     */
    #[Test]
    #[DataProvider('linesThatAwaitDeletion')]
    public function aLineThatAwaitsDeletionCountsAsInWebtrees(string $xref, string $line): void
    {
        $tree     = $this->tree('ranking-line-deletion', str_replace("0 @F2@ FAM\n", "0 @F2@ FAM\n1 NCHI 4\n", self::gedcom(2)));
        $accepted = Registry::gedcomRecordFactory()->make($xref, $tree)?->gedcom() ?? '';
        $pending  = str_replace("\n" . $line, '', $accepted, $removed);

        self::assertSame(1, $removed, 'precondition: the record holds the line');

        Registry::cache(new CacheFactory());

        $this->loginAsEditor($tree);
        $this->addPendingChange($tree, $xref, $accepted, $pending);

        $ranking = new FamilyRankingRepository($tree);

        self::assertSame(['F2' => 4, 'F1' => 2, 'F3' => 1], self::numbers($ranking->topLargestFamilies(3)));
        self::assertSame(['F1' => 1], self::numbers($ranking->topGrandchildFamilies(3)));
        self::assertSame(['F2', 6], self::holders($ranking));
    }

    /**
     * The lines of a child, of a recorded number, of a family of the person with the
     * most children, of the family of a child and of a grandchild, each with the
     * record that holds it.
     *
     * @return array<string, array{string, string}>
     */
    public static function linesThatAwaitDeletion(): array
    {
        return [
            'a child of the family'     => ['F1', '1 CHIL @C1@'],
            'a recorded number'         => ['F2', '1 NCHI 4'],
            'a family of the person'    => ['H', '1 FAMS @F1@'],
            'the own family of a child' => ['C1', '1 FAMS @F3@'],
            'a grandchild'              => ['F3', '1 CHIL @G@'],
        ];
    }

    /**
     * The number is the one that webtrees shows for the family, so the largest
     * visible recorded number counts when it exceeds the children in the tree.
     */
    #[Test]
    public function theRecordedNumberCountsAsInWebtrees(): void
    {
        $gedcom = str_replace("0 @F2@ FAM\n", "0 @F2@ FAM\n1 NCHI 9\n", self::gedcom(3), $replaced);

        self::assertSame(1, $replaced, 'precondition: the family states a number');

        $ranking = new FamilyRankingRepository($this->tree('ranking-recorded-number', $gedcom));

        self::assertSame(['F2' => 9, 'F1' => 3], self::numbers($ranking->topLargestFamilies(2)));
        self::assertSame(12, $ranking->mostChildrenPerPersonRecord()?->count);
    }

    /**
     * The search goes on behind the first block when the block holds only hidden
     * families, and equal numbers keep the order of the XREFs.
     */
    #[Test]
    public function theSearchContinuesBehindABlockOfHiddenFamilies(): void
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        for ($number = 0; $number < VisibleFamily::CHUNK_SIZE + 5; ++$number) {
            $gedcom .= "0 @H{$number}@ FAM\n1 RESN confidential\n1 NCHI 7\n";
        }

        $gedcom .= "0 @V2@ FAM\n1 NCHI 3\n0 @V1@ FAM\n1 NCHI 3\n0 @V3@ FAM\n1 NCHI 2\n0 TRLR\n";
        $tree = $this->tree('ranking-blocks', $gedcom);

        Auth::logout();

        self::assertSame(
            ['V1' => 3, 'V2' => 3],
            self::numbers((new FamilyRankingRepository($tree))->topLargestFamilies(2)),
        );
    }

    /**
     * The last place decides whether the search goes on to the next block. The first
     * block leaves `Z` in the last place, and `A` behind it has the same number and
     * the smaller XREF.
     */
    #[Test]
    public function theNextBlockIsReadWhileItCanReachTheLastPlace(): void
    {
        $expected = ['B' => 9, 'Z' => 9];

        for ($number = 2; $number < VisibleFamily::CHUNK_SIZE; ++$number) {
            $expected['H' . $number] = 9;
        }

        $expected['A'] = 5;
        $visible       = ['B' => 9, 'Z' => 5, 'A' => 5];

        $best = VisibleRanking::top(
            $this->importGedcomTree('ranking-block-edge', self::gedcom(1)),
            self::rows($expected),
            2,
            static fn (string $xref): ?int => $visible[$xref] ?? null,
        );

        self::assertSame([['xref' => 'B', 'count' => 9], ['xref' => 'A', 'count' => 5]], $best);
    }

    /**
     * A family with the `privacy` restriction counts for a member and not for a visitor.
     */
    #[Test]
    public function aMemberSeesAFamilyWithThePrivacyRestriction(): void
    {
        $tree    = $this->tree('ranking-member', self::gedcom(3, ['F1' => 'privacy']));
        $ranking = new FamilyRankingRepository($tree);

        $this->loginAsMember($tree);
        self::assertSame(['F1' => 3], self::numbers($ranking->topLargestFamilies(1)));

        Auth::logout();
        self::assertSame(['F2' => 1], self::numbers($ranking->topLargestFamilies(1)));
    }

    /**
     * An XREF of digits only finds its family.
     */
    #[Test]
    public function anXrefOfDigitsFindsItsFamily(): void
    {
        $tree = $this->tree('ranking-digits', str_replace('@F1@', '@17@', self::gedcom(3)));

        self::assertSame([17 => 3], self::numbers((new FamilyRankingRepository($tree))->topLargestFamilies(1)));
    }

    /**
     * The search goes on behind a candidate whose record cannot be read.
     */
    #[Test]
    public function theSearchGoesOnBehindAMalformedRecord(): void
    {
        $best = VisibleRanking::top(
            $this->importGedcomTree('ranking-malformed', self::gedcom(1)),
            self::rows(['A' => 9, 'B' => 5]),
            1,
            static fn (string $xref): int => ($xref === 'A') ? throw new InvalidArgumentException() : 5,
        );

        self::assertSame([['xref' => 'B', 'count' => 5]], $best);
    }

    /**
     * The search resolves no family that cannot reach the ranking any more.
     */
    #[Test]
    public function theSearchEndsWhenNoFamilyCanReachTheRanking(): void
    {
        $checked = [];

        $best = VisibleRanking::top(
            $this->importGedcomTree('ranking-end', self::gedcom(1)),
            self::rows(['A' => 9, 'C' => 5, 'D' => 5, 'B' => 5, 'E' => 4]),
            1,
            static function (string $xref) use (&$checked): ?int {
                $checked[] = $xref;

                return ($xref === 'A') ? null : 5;
            },
        );

        self::assertSame([['xref' => 'B', 'count' => 5]], $best);
        self::assertSame(['A', 'C', 'B'], $checked);
    }

    /**
     * Equal numbers follow the bytes of the XREF, so F10 stands before F9.
     */
    #[Test]
    public function theRankingSettlesATieByTheBytesOfTheXref(): void
    {
        $best = VisibleRanking::top(
            $this->importGedcomTree('ranking-tie', self::gedcom(1)),
            self::rows(['F9' => 3, 'F10' => 3]),
            1,
            static fn (): int => 3,
        );

        self::assertSame([['xref' => 'F10', 'count' => 3]], $best);
    }

    /**
     * A recorded number that the viewer may not see adds no children to a person.
     */
    #[Test]
    public function aHiddenRecordedNumberDoesNotCountForAPerson(): void
    {
        $tree = $this->tree(
            'ranking-hidden-recorded-number',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @P1@ INDI\n1 DEAT Y\n1 FAMS @F1@\n"
            . "0 @C1@ INDI\n1 DEAT Y\n1 FAMC @F1@\n"
            . "0 @F1@ FAM\n1 HUSB @P1@\n1 CHIL @C1@\n1 NCHI 9\n2 RESN confidential\n"
            . "0 TRLR\n",
        );

        $ranking = new FamilyRankingRepository($tree);

        self::assertSame(['F1', 9], self::holders($ranking));

        Auth::logout();

        self::assertSame(['F1', 1], self::holders($ranking));
    }
}
