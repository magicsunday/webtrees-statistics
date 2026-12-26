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
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use Illuminate\Database\Capsule\Manager as Capsule;
use MagicSunday\Webtrees\Statistic\Model\Ranking\RankingEntry;
use MagicSunday\Webtrees\Statistic\Repository\FamilyRankingRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TypeError;

use function array_column;
use function array_filter;
use function array_map;
use function preg_match;
use function strtr;

use const PHP_INT_MAX;

/**
 * Integration tests for {@see FamilyRankingRepository}, the rankings of the
 * families and the holders of a record.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class FamilyRankingRepositoryIntegrationTest extends AbstractIntegrationTestCase
{
    private function repository(Tree $tree): FamilyRankingRepository
    {
        return new FamilyRankingRepository($tree);
    }

    /**
     * Four families have the same number of children. The cut-off of the top
     * list keeps the lowest XREFs, whatever order the table returns the rows in.
     */
    #[Test]
    public function topLargestFamiliesBreakTiesByXref(): void
    {
        $tree   = $this->importFixtureTree('family-size-tie.ged');
        $result = $this->repository($tree)->topLargestFamilies(2);

        self::assertSame(
            ['F1', 'F2'],
            array_map(static fn (RankingEntry $entry): string => $entry->xref, $result),
        );
    }

    /**
     * The record holder among families of the same size is the one with the
     * lowest XREF.
     */
    #[Test]
    public function largestFamilyRecordBreaksTiesByXref(): void
    {
        $tree   = $this->importFixtureTree('family-size-tie.ged');
        $record = $this->repository($tree)->largestFamilyRecord();

        self::assertNotNull($record);
        self::assertSame('F1', $record->family->xref());
        self::assertSame(3, $record->count);
    }

    /**
     * The query hands over equal sizes in XREF order, so the families that win a
     * tie are resolved first. The test reads the ORDER BY clause of the executed
     * query.
     */
    #[Test]
    public function theLargestFamiliesQueryOrdersEqualSizesByXref(): void
    {
        $tree = $this->importFixtureTree('family-size-tie.ged');

        Capsule::connection()->enableQueryLog();
        $this->repository($tree)->topLargestFamilies(2);

        $statements = array_map(static fn (array $entry): string => (string) $entry['query'], Capsule::connection()->getQueryLog());

        Capsule::connection()->disableQueryLog();

        $ordered = array_filter(
            $statements,
            static fn (string $statement): bool => preg_match('/order by \S*f_numchil\S* desc,\s*\S*f_id\S*/i', $statement) === 1,
        );

        self::assertNotSame([], $ordered, 'the query orders equal family sizes by XREF');
    }

    /**
     * Top-N largest families list F1 first (3 children); F2 with 0 children
     * should still appear (the ranking sorts descending by child count, not
     * "only those > 0").
     */
    #[Test]
    public function topLargestFamiliesRanksByChildCount(): void
    {
        $tree   = $this->importFixtureTree('children.ged');
        $result = $this->repository($tree)->topLargestFamilies(10);

        // Two families in the fixture.
        self::assertCount(2, $result);
        // F1 wins with 3 children → first entry carries its XREF and count.
        self::assertSame('F1', $result[0]->xref);
        self::assertSame(3, $result[0]->value);
        // F2 with zero children still appears as a distinct row, not filtered out.
        self::assertSame('F2', $result[1]->xref);
        self::assertSame(0, $result[1]->value);
    }

    /**
     * Top-N families by grandchildren, the children of the family's own
     * children. The fixture has
     * three grandparent families with distinct counts whose ranking is
     * deliberately NOT in XREF order, so a result sorted by f_id instead of by
     * grandchild count would fail: G1 (children C1 + C2 with 3 + 2 children of
     * their own → 5), G2 (child C3 with 6 → 6), G3 (child C4 with 1 → 1). The
     * descending-count ranking is therefore G2, G1, G3 while the XREF order is
     * G1, G2, G3. A fourth family G4 has a child C5 who marries but stays
     * childless, so G4 has zero grandchildren and never surfaces (see
     * {@see topGrandchildFamiliesExcludesFamiliesWithoutGrandchildren}).
     */
    #[Test]
    public function topGrandchildFamiliesRanksByGrandchildCount(): void
    {
        $tree   = $this->importFixtureTree('grandchild-families.ged');
        $result = $this->repository($tree)->topGrandchildFamilies(10);

        self::assertCount(3, $result);
        self::assertSame('G2', $result[0]->xref);
        self::assertSame(6, $result[0]->value);
        self::assertSame('G1', $result[1]->xref);
        self::assertSame(5, $result[1]->value);
        self::assertSame('G3', $result[2]->xref);
        self::assertSame(1, $result[2]->value);
    }

    /**
     * The rows name a family in plain text, without the markup and the entities that
     * webtrees puts into a name.
     */
    #[Test]
    public function theRankingsNameAFamilyInPlainText(): void
    {
        $tree = $this->importGedcomTree(
            'ranking-plain-name',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @H@ INDI\n1 NAME Hans /O'Brien/\n1 SEX M\n1 FAMS @F1@\n"
            . "0 @W@ INDI\n1 NAME Wilma /Beta/\n1 SEX F\n1 FAMS @F1@\n"
            . "0 @C@ INDI\n1 NAME Carl /O'Brien/\n1 SEX M\n1 FAMC @F1@\n1 FAMS @F2@\n"
            . "0 @G@ INDI\n1 NAME Gerd /O'Brien/\n1 SEX M\n1 FAMC @F2@\n"
            . "0 @F1@ FAM\n1 HUSB @H@\n1 WIFE @W@\n1 CHIL @C@\n"
            . "0 @F2@ FAM\n1 HUSB @C@\n1 CHIL @G@\n"
            . "0 TRLR\n",
        );

        $label = static fn (RankingEntry $entry): string => $entry->label;

        self::assertSame(
            ["Hans O'Brien + Wilma Beta"],
            array_map($label, $this->repository($tree)->topLargestFamilies(1)),
        );
        self::assertSame(
            ["Hans O'Brien + Wilma Beta"],
            array_map($label, $this->repository($tree)->topGrandchildFamilies(1)),
        );
    }

    /**
     * The `$limit` caps the result to the highest-ranked families. With the
     * fixture's three qualifying families ranked 6 / 5 / 1, a limit of two keeps
     * G2 and G1 (the two highest by grandchild count) and drops G3.
     */
    #[Test]
    public function topGrandchildFamiliesRespectsTheLimit(): void
    {
        $tree   = $this->importFixtureTree('grandchild-families.ged');
        $result = $this->repository($tree)->topGrandchildFamilies(2);

        self::assertCount(2, $result);
        self::assertSame('G2', $result[0]->xref);
        self::assertSame('G1', $result[1]->xref);
    }

    /**
     * A grandparent family whose only child marries but stays childless (G4 /
     * child C5 / childless spouse-family C5F) contributes zero grandchildren and
     * must not appear at all.
     */
    #[Test]
    public function topGrandchildFamiliesExcludesFamiliesWithoutGrandchildren(): void
    {
        $tree   = $this->importFixtureTree('grandchild-families.ged');
        $result = $this->repository($tree)->topGrandchildFamilies(10);

        self::assertCount(3, $result);

        $xrefs = array_map(static fn (RankingEntry $entry): string => $entry->xref, $result);

        self::assertNotContains('G4', $xrefs);
    }

    /**
     * When two families share the same grandchild count and the limit cuts
     * through the tie, the smaller XREF stays. The fixture declares family FB
     * before FA, both with the same number of grandchildren.
     */
    #[Test]
    public function topGrandchildFamiliesBreaksCountTiesByXref(): void
    {
        $tree   = $this->importFixtureTree('grandchild-families-tie.ged');
        $result = $this->repository($tree)->topGrandchildFamilies(1);

        self::assertCount(1, $result);
        self::assertSame('FA', $result[0]->xref, 'the smaller XREF wins the tie although FB is declared first');
        self::assertSame(2, $result[0]->value);
    }

    /**
     * A hidden family of a child hides the grandchildren in it. The visitor sees the
     * grandparents and their child, but no way to the grandchildren.
     */
    #[Test]
    public function theGrandchildrenOfAHiddenFamilyDoNotCount(): void
    {
        $tree = $this->importFixtureTree('grandchild-families-privacy.ged');
        $tree->setPreference('SHOW_PRIVATE_RELATIONSHIPS', '0');

        $asAdmin = $this->repository($tree)->topGrandchildFamilies(1);

        self::assertCount(1, $asAdmin);
        self::assertSame('GP', $asAdmin[0]->xref);
        self::assertSame(3, $asAdmin[0]->value);

        Auth::logout();

        self::assertTrue(Registry::familyFactory()->make('GP', $tree)?->canShow(), 'precondition: the grandparents stay visible');
        self::assertSame([], $this->repository($tree)->topGrandchildFamilies(1));
    }

    /**
     * A family `G` with two dead children. The family `M1` of the first one has two
     * children, the family `M2` of the second one has one child.
     *
     * @param array<string, string> $restrictions The replacement for each changed line
     *
     * @return Tree The imported tree
     */
    private function grandchildTree(array $restrictions): Tree
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @C1@ INDI\n1 DEAT Y\n1 FAMC @G@\n1 FAMS @M1@\n"
            . "0 @C2@ INDI\n1 DEAT Y\n1 FAMC @G@\n1 FAMS @M2@\n"
            . "0 @K1@ INDI\n1 DEAT Y\n1 FAMC @M1@\n"
            . "0 @K2@ INDI\n1 DEAT Y\n1 FAMC @M1@\n"
            . "0 @K3@ INDI\n1 DEAT Y\n1 FAMC @M2@\n"
            . "0 @G@ FAM\n1 CHIL @C1@\n1 CHIL @C2@\n"
            . "0 @M1@ FAM\n1 HUSB @C1@\n1 CHIL @K1@\n1 CHIL @K2@\n"
            . "0 @M2@ FAM\n1 HUSB @C2@\n1 CHIL @K3@\n"
            . "0 TRLR\n";

        return $this->importGedcomTree('hidden-grandchild', strtr($gedcom, $restrictions));
    }

    /**
     * Each case hides one of the grandchildren. It names the lines of the records that
     * change with what replaces them, and the number that a member sees.
     *
     * @return iterable<string, array{array<string, string>, int}>
     */
    public static function hiddenGrandchildProvider(): iterable
    {
        yield 'the link from the grandparents to the child' => [
            ["1 CHIL @C2@\n" => "1 CHIL @C2@\n2 RESN confidential\n"],
            2,
        ];
        yield 'the link from the child to the own family' => [
            ["1 FAMS @M2@\n" => "1 FAMS @M2@\n2 RESN confidential\n"],
            2,
        ];
        yield 'the link from the family to the grandchild' => [
            ["1 CHIL @K2@\n" => "1 CHIL @K2@\n2 RESN confidential\n"],
            2,
        ];
        yield 'the grandchild in a family that stays visible' => [
            [
                "0 @K2@ INDI\n" => "0 @K2@ INDI\n1 RESN confidential\n",
                "0 @M1@ FAM\n"  => "0 @M1@ FAM\n1 RESN none\n",
            ],
            3,
        ];
    }

    /**
     * The tree keeps the relationships of hidden records to itself. A grandchild behind
     * a hidden link counts for nobody but the manager. A hidden grandchild counts for a
     * member, who may read its name, and not for a visitor.
     *
     * @param array<string, string> $restrictions The replacement for each changed line
     * @param int                   $forMember    The number of grandchildren that a member sees
     */
    #[Test]
    #[DataProvider('hiddenGrandchildProvider')]
    public function topGrandchildFamiliesLeavesOutAHiddenGrandchild(array $restrictions, int $forMember): void
    {
        $tree = $this->grandchildTree($restrictions);
        $tree->setPreference('SHOW_PRIVATE_RELATIONSHIPS', '0');

        $asAdmin = $this->repository($tree)->topGrandchildFamilies(1);

        self::assertCount(1, $asAdmin);
        self::assertSame('G', $asAdmin[0]->xref);
        self::assertSame(3, $asAdmin[0]->value);

        Auth::logout();

        $asVisitor = $this->repository($tree)->topGrandchildFamilies(1);

        self::assertCount(1, $asVisitor);
        self::assertSame('G', $asVisitor[0]->xref);
        self::assertSame(2, $asVisitor[0]->value);

        $this->loginAsMember($tree);

        $asMember = $this->repository($tree)->topGrandchildFamilies(1);

        self::assertCount(1, $asMember);
        self::assertSame('G', $asMember[0]->xref);
        self::assertSame($forMember, $asMember[0]->value);
    }

    /**
     * Each case hides a record on the way from the grandparents to a grandchild. It
     * names the lines of the records that change with what replaces them.
     *
     * @return iterable<string, array{array<string, string>}>
     */
    public static function hiddenWayToAGrandchildProvider(): iterable
    {
        yield 'the family of the child' => [
            ["0 @M1@ FAM\n" => "0 @M1@ FAM\n1 RESN confidential\n"],
        ];
        yield 'the child in families that stay visible' => [
            [
                "0 @C1@ INDI\n" => "0 @C1@ INDI\n1 RESN confidential\n",
                "0 @G@ FAM\n"   => "0 @G@ FAM\n1 RESN none\n",
                "0 @M1@ FAM\n"  => "0 @M1@ FAM\n1 RESN none\n",
            ],
        ];
    }

    /**
     * A tree that shows the relationships of hidden records names the grandchildren
     * behind a hidden record as well, so they count for a visitor.
     *
     * @param array<string, string> $restrictions The replacement for each changed line
     */
    #[Test]
    #[DataProvider('hiddenWayToAGrandchildProvider')]
    public function topGrandchildFamiliesCountsBehindAHiddenRecord(array $restrictions): void
    {
        $tree = $this->grandchildTree($restrictions);
        $tree->setPreference('SHOW_PRIVATE_RELATIONSHIPS', '1');

        Auth::logout();

        $asVisitor = $this->repository($tree)->topGrandchildFamilies(1);

        self::assertCount(1, $asVisitor);
        self::assertSame('G', $asVisitor[0]->xref);
        self::assertSame(3, $asVisitor[0]->value);
    }

    /**
     * The search ends at the first family below the last place, so the families have
     * to come with the highest number first. Here a family with fewer grandchildren
     * stands between the first one and the winner in XREF order.
     */
    #[Test]
    public function topGrandchildFamiliesFindsTheWinnerBehindASmallerFamily(): void
    {
        $records = '';

        foreach (['1' => 2, '2' => 1, '3' => 3] as $number => $grandchildren) {
            $children = '';

            for ($child = 1; $child <= $grandchildren; ++$child) {
                $xref = 'K' . $number . $child;
                $children .= '1 CHIL @' . $xref . "@\n";
                $records  .= '0 @' . $xref . "@ INDI\n1 FAMC @M" . $number . "@\n";
            }

            $records .= '0 @C' . $number . "@ INDI\n1 FAMC @G" . $number . "@\n1 FAMS @M" . $number . "@\n"
                . '0 @G' . $number . "@ FAM\n1 CHIL @C" . $number . "@\n"
                . '0 @M' . $number . "@ FAM\n1 HUSB @C" . $number . "@\n" . $children;
        }

        $tree   = $this->importGedcomTree('grandchild-order', "0 HEAD\n1 CHAR UTF-8\n" . $records . "0 TRLR\n");
        $result = $this->repository($tree)->topGrandchildFamilies(1);

        self::assertCount(1, $result);
        self::assertSame('G3', $result[0]->xref);
        self::assertSame(3, $result[0]->value);
    }

    /**
     * A recorded number names nobody, so only the grandchildren in the tree count.
     */
    #[Test]
    public function aRecordedNumberDoesNotCountAsGrandchildren(): void
    {
        $tree = $this->importGedcomTree(
            'grandchild-recorded-number',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @C@ INDI\n1 FAMC @G@\n1 FAMS @M@\n"
            . "0 @K@ INDI\n1 FAMC @M@\n"
            . "0 @G@ FAM\n1 CHIL @C@\n"
            . "0 @M@ FAM\n1 HUSB @C@\n1 NCHI 9\n1 CHIL @K@\n"
            . "0 TRLR\n",
        );

        $result = $this->repository($tree)->topGrandchildFamilies(1);

        self::assertCount(1, $result);
        self::assertSame('G', $result[0]->xref);
        self::assertSame(1, $result[0]->value);
    }

    /**
     * A tree with childless families only has no largest family.
     */
    #[Test]
    public function largestFamilyRecordNeedsAChild(): void
    {
        $tree = $this->importGedcomTree(
            'childless-families',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @H@ INDI\n1 FAMS @F@\n"
            . "0 @F@ FAM\n1 HUSB @H@\n"
            . "0 TRLR\n",
        );

        self::assertCount(1, $this->repository($tree)->topLargestFamilies(1));
        self::assertNull($this->repository($tree)->largestFamilyRecord());
    }

    /**
     * The person with the most children has them in two families that are smaller
     * than the largest one, and a person with fewer children stands in front of the
     * holder in XREF order.
     */
    #[Test]
    public function mostChildrenPerPersonAddsTheFamiliesOfAPerson(): void
    {
        $tree = $this->importGedcomTree(
            'most-children-sum',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @P1@ INDI\n1 FAMS @F1@\n"
            . "0 @P2@ INDI\n1 FAMS @F2@\n"
            . "0 @P3@ INDI\n1 FAMS @F3@\n1 FAMS @F4@\n"
            . "0 @F1@ FAM\n1 HUSB @P1@\n1 NCHI 3\n"
            . "0 @F2@ FAM\n1 HUSB @P2@\n1 NCHI 1\n"
            . "0 @F3@ FAM\n1 HUSB @P3@\n1 NCHI 2\n"
            . "0 @F4@ FAM\n1 HUSB @P3@\n1 NCHI 2\n"
            . "0 TRLR\n",
        );

        $holder = $this->repository($tree)->mostChildrenPerPersonRecord();

        self::assertSame('P3', $holder?->individual->xref());
        self::assertSame(4, $holder->count);
    }

    /**
     * The second wife of a widower adopted his children, so both of his families list
     * them. Each child counts once, and the person with three children is the holder.
     */
    #[Test]
    public function mostChildrenPerPersonCountsAChildOfTwoFamiliesOnce(): void
    {
        $tree = $this->importGedcomTree(
            'most-children-adopted',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @P1@ INDI\n1 SEX M\n1 FAMS @F1@\n1 FAMS @F2@\n"
            . "0 @P2@ INDI\n1 SEX M\n1 FAMS @F3@\n"
            . "0 @C1@ INDI\n1 FAMC @F1@\n1 FAMC @F2@\n2 PEDI adopted\n"
            . "0 @C2@ INDI\n1 FAMC @F1@\n1 FAMC @F2@\n2 PEDI adopted\n"
            . "0 @C3@ INDI\n1 FAMC @F3@\n"
            . "0 @C4@ INDI\n1 FAMC @F3@\n"
            . "0 @C5@ INDI\n1 FAMC @F3@\n"
            . "0 @F1@ FAM\n1 HUSB @P1@\n1 CHIL @C1@\n1 CHIL @C2@\n"
            . "0 @F2@ FAM\n1 HUSB @P1@\n1 CHIL @C1@\n1 CHIL @C2@\n"
            . "0 @F3@ FAM\n1 HUSB @P2@\n1 CHIL @C3@\n1 CHIL @C4@\n1 CHIL @C5@\n"
            . "0 TRLR\n",
        );

        $holder = $this->repository($tree)->mostChildrenPerPersonRecord();

        self::assertSame('P2', $holder?->individual->xref());
        self::assertSame(3, $holder->count);
    }

    /**
     * A family can record more children than it lists. The children that no family
     * lists count in addition to the listed ones, and a listed child of two families
     * still counts once.
     */
    #[Test]
    public function mostChildrenPerPersonAddsTheChildrenThatNoFamilyLists(): void
    {
        $tree = $this->importGedcomTree(
            'most-children-unlisted',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @P1@ INDI\n1 SEX M\n1 FAMS @F1@\n1 FAMS @F2@\n"
            . "0 @C1@ INDI\n1 FAMC @F1@\n1 FAMC @F2@\n2 PEDI adopted\n"
            . "0 @F1@ FAM\n1 HUSB @P1@\n1 CHIL @C1@\n1 NCHI 4\n"
            . "0 @F2@ FAM\n1 HUSB @P1@\n1 CHIL @C1@\n"
            . "0 TRLR\n",
        );

        self::assertSame(4, $this->repository($tree)->mostChildrenPerPersonRecord()?->count);
    }

    /**
     * A family that names one child on several lines still has that child once, with
     * and without a recorded number of children.
     *
     * @param string $recorded The line with the recorded number, empty without one
     * @param int    $expected The number of children of the person
     */
    #[Test]
    #[DataProvider('recordedNumbersNextToARepeatedChild')]
    public function mostChildrenPerPersonCountsARepeatedChildLineOnce(string $recorded, int $expected): void
    {
        $tree = $this->importGedcomTree(
            'most-children-repeated-line',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @P1@ INDI\n1 SEX M\n1 FAMS @F1@\n"
            . "0 @C1@ INDI\n1 FAMC @F1@\n"
            . "0 @F1@ FAM\n1 HUSB @P1@\n1 CHIL @C1@\n1 CHIL @C1@\n" . $recorded
            . "0 TRLR\n",
        );

        self::assertSame($expected, $this->repository($tree)->mostChildrenPerPersonRecord()?->count);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function recordedNumbersNextToARepeatedChild(): array
    {
        return [
            'no recorded number'                  => ['', 1],
            'one more child than the listed one'  => ["1 NCHI 2\n", 2],
            'a lower number than the listed ones' => ["1 NCHI 0\n", 1],
            'the higher number stands first'      => ["1 NCHI 3\n1 NCHI 2\n", 3],
        ];
    }

    /**
     * A mistyped number of children beyond the integer range stops at the largest
     * integer and does not break the record.
     *
     * @param string $first  The lines with the recorded number of the first family
     * @param string $second The line with the child or the number of the second family
     */
    #[Test]
    #[DataProvider('recordedNumbersBeyondTheIntegerRange')]
    public function mostChildrenPerPersonStopsAtTheLargestInteger(string $first, string $second): void
    {
        $tree = $this->importGedcomTree(
            'most-children-oversized',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @P1@ INDI\n1 SEX M\n1 FAMS @F1@\n1 FAMS @F2@\n"
            . "0 @C1@ INDI\n"
            . "0 @F1@ FAM\n1 HUSB @P1@\n" . $first
            . "0 @F2@ FAM\n1 HUSB @P1@\n" . $second
            . "0 TRLR\n",
        );

        try {
            $record = $this->repository($tree)->mostChildrenPerPersonRecord();
        } catch (TypeError $error) {
            self::fail('The sum of the children left the integer range: ' . $error->getMessage());
        }

        self::assertSame(PHP_INT_MAX, $record?->count);
    }

    /**
     * The import stores the leading digits of the first line, the record itself keeps
     * the whole value of every line.
     *
     * @return array<string, array{string, string}>
     */
    public static function recordedNumbersBeyondTheIntegerRange(): array
    {
        return [
            'an exponent next to a number'       => ["1 NCHI 5e30\n", "1 NCHI 2\n"],
            'too many digits next to a number'   => ["1 NCHI 5\n1 NCHI 99999999999999999999\n", "1 NCHI 2\n"],
            'an exponent next to a listed child' => ["1 NCHI 5e30\n", "1 CHIL @C1@\n"],
        ];
    }

    /**
     * A grandchild in the families of two children counts in both of them, for
     * example after the adoption by a sibling of a parent.
     */
    #[Test]
    public function topGrandchildFamiliesCountsAGrandchildInEveryFamilyOfTheChildren(): void
    {
        $tree = $this->importGedcomTree(
            'grandchild-of-two-children',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @C1@ INDI\n1 FAMC @G1@\n1 FAMS @F1@\n"
            . "0 @C2@ INDI\n1 FAMC @G1@\n1 FAMS @F2@\n"
            . "0 @K1@ INDI\n1 FAMC @F1@\n1 FAMC @F2@\n2 PEDI adopted\n"
            . "0 @G1@ FAM\n1 CHIL @C1@\n1 CHIL @C2@\n"
            . "0 @F1@ FAM\n1 HUSB @C1@\n1 CHIL @K1@\n"
            . "0 @F2@ FAM\n1 HUSB @C2@\n1 CHIL @K1@\n"
            . "0 TRLR\n",
        );

        self::assertSame(
            ['G1' => 2],
            array_column($this->repository($tree)->topGrandchildFamilies(1), 'value', 'xref'),
        );
    }

    /**
     * A family can name children that the tree holds no record of. They do not count
     * in a ranking, so the family that names more children stands behind the one with
     * more records.
     */
    #[Test]
    public function aChildWithoutARecordDoesNotCount(): void
    {
        $tree = $this->importGedcomTree(
            'ranking-child-without-a-record',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @P1@ INDI\n1 SEX M\n1 FAMC @G1@\n1 FAMS @F1@\n"
            . "0 @P2@ INDI\n1 SEX M\n1 FAMC @G2@\n1 FAMS @F2@\n"
            . "0 @C1@ INDI\n1 FAMC @F1@\n"
            . "0 @C2@ INDI\n1 FAMC @F2@\n"
            . "0 @C3@ INDI\n1 FAMC @F2@\n"
            . "0 @F1@ FAM\n1 HUSB @P1@\n1 CHIL @C1@\n1 CHIL @X8@\n1 CHIL @X9@\n"
            . "0 @F2@ FAM\n1 HUSB @P2@\n1 CHIL @C2@\n1 CHIL @C3@\n"
            . "0 @G1@ FAM\n1 CHIL @P1@\n"
            . "0 @G2@ FAM\n1 CHIL @P2@\n"
            . "0 TRLR\n",
        );

        $repository = $this->repository($tree);
        $holder     = $repository->mostChildrenPerPersonRecord();

        self::assertSame(['F2' => 2, 'F1' => 1], array_column($repository->topLargestFamilies(2), 'value', 'xref'));
        self::assertSame(['G2' => 2, 'G1' => 1], array_column($repository->topGrandchildFamilies(2), 'value', 'xref'));
        self::assertSame('F2', $repository->largestFamilyRecord()?->family->xref());
        self::assertSame('P2', $holder?->individual->xref());
        self::assertSame(2, $holder->count);
    }
}
