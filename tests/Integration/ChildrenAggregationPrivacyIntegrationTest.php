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
use Fisharebest\Webtrees\Factories\CacheFactory;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

use function array_filter;
use function array_replace;
use function array_sum;
use function count;
use function preg_match;
use function str_replace;

/**
 * Checks that the cards about the children of a family count only the families,
 * links and facts that the viewer may see.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class ChildrenAggregationPrivacyIntegrationTest extends AbstractIntegrationTestCase
{
    /**
     * What each card counts for the current viewer.
     *
     * @param Tree $tree The tree the statistics are computed for
     *
     * @return array<string, int|float> The counts by card
     */
    private function counts(Tree $tree): array
    {
        $children  = self::childrenRepository($tree);
        $sizes     = $children->childrenPerFamilyDistribution();
        $childless = $children->childlessFamiliesDistribution();
        $months    = $children->firstChildrenByMonth();
        $byDecade  = [];

        foreach ($children->familySizeStackedByDecade()->series as $series) {
            $byDecade[] = array_sum($series->data);
        }

        return [
            'families'                  => array_sum($sizes),
            'with children'             => $childless[0]['value'] ?? 0,
            'without children'          => $childless[1]['value'] ?? 0,
            'one child'                 => $sizes['1'] ?? 0,
            'two children'              => $sizes['2'] ?? 0,
            'average'                   => $children->averageChildrenPerFamily(),
            'one child, by decade'      => $byDecade[0] ?? 0,
            'two children, by decade'   => $byDecade[1] ?? 0,
            'three years apart'         => $children->siblingAgeGapDistribution()['3y'] ?? 0,
            'first child born in March' => $months['MAR'] ?? 0,
            'first child born in April' => $months['APR'] ?? 0,
        ];
    }

    /**
     * The number of families by the number of children, without the empty bars.
     *
     * @param Tree $tree The tree the statistics are computed for
     *
     * @return array<array-key, int> The numbers of families
     */
    private static function sizes(Tree $tree): array
    {
        return array_filter(
            self::childrenRepository($tree)->childrenPerFamilyDistribution(),
            static fn (int $families): bool => $families > 0,
        );
    }

    /**
     * The GEDCOM text of families that share every date and differ in the place of
     * one restriction. The couple married in 1830. The first child was born in
     * March 1831 and the second one in April 1834.
     *
     * @param list<array<string, string>> $restrictions The restriction of each family by the restricted place
     *
     * @return string The GEDCOM text
     */
    private static function families(array $restrictions): string
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach ($restrictions as $number => $restriction) {
            $line = static fn (string $place, int $level): string => isset($restriction[$place])
                ? "{$level} RESN {$restriction[$place]}\n"
                : '';

            $gedcom .= "0 @A{$number}@ INDI\n1 NAME Anna /Test/\n1 SEX F\n" . $line('first child', 1)
                . "1 BIRT\n2 DATE 10 MAR 1831\n" . $line('first birth', 2)
                . "1 DEAT\n2 DATE 1890\n"
                . "1 FAMC @F{$number}@\n" . $line('first family link', 2)
                . "0 @B{$number}@ INDI\n1 NAME Bert /Test/\n1 SEX M\n"
                . "1 BIRT\n2 DATE 10 APR 1834\n1 DEAT\n2 DATE 1890\n1 FAMC @F{$number}@\n"
                . "0 @F{$number}@ FAM\n" . $line('family', 1)
                . "1 MARR\n2 DATE 10 JAN 1830\n" . $line('marriage', 2)
                . "1 CHIL @A{$number}@\n" . $line('first link', 2)
                . "1 CHIL @B{$number}@\n";
        }

        return $gedcom . "0 TRLR\n";
    }

    /**
     * Every card leaves out what the viewer may not see. A hidden family and a
     * family with a hidden child count nowhere, a hidden link takes the child out
     * of its family. A hidden first birth passes the month to the next child, and a
     * hidden wedding takes the family out of the cards by decade. The member also sees the family with the `privacy`
     * restriction, and the administrator sees everything.
     */
    #[Test]
    public function theCardsCountOnlyWhatTheViewerMaySee(): void
    {
        $tree = $this->importGedcomTree(
            'children-cards-privacy',
            self::families([
                [],
                ['family' => 'privacy'],
                ['family' => 'confidential'],
                ['first child' => 'confidential'],
                ['first link' => 'confidential'],
                ['first family link' => 'confidential'],
                ['first birth' => 'confidential'],
                ['marriage' => 'confidential'],
            ])
        );

        $visitor = [
            'families'                  => 5,
            'with children'             => 5,
            'without children'          => 0,
            'one child'                 => 2,
            'two children'              => 3,
            'average'                   => 1.6,
            'one child, by decade'      => 2,
            'two children, by decade'   => 2,
            'three years apart'         => 2,
            'first child born in March' => 2,
            'first child born in April' => 3,
        ];

        $member = array_replace($visitor, [
            'families'                  => 6,
            'with children'             => 6,
            'two children'              => 4,
            'average'                   => 10 / 6,
            'two children, by decade'   => 3,
            'three years apart'         => 3,
            'first child born in March' => 3,
        ]);

        $administrator = [
            'families'                  => 8,
            'with children'             => 8,
            'without children'          => 0,
            'one child'                 => 0,
            'two children'              => 8,
            'average'                   => 2.0,
            'one child, by decade'      => 0,
            'two children, by decade'   => 8,
            'three years apart'         => 8,
            'first child born in March' => 8,
            'first child born in April' => 0,
        ];

        self::assertSame($administrator, $this->counts($tree), 'administrator');

        Auth::logout();
        self::assertSame($visitor, $this->counts($tree), 'visitor');

        $this->loginAsMember($tree);
        self::assertSame($member, $this->counts($tree), 'member');
    }

    /**
     * The recorded number of children counts when it is larger than the number of
     * the children in the tree, and only when the viewer may see it.
     */
    #[Test]
    public function theRecordedNumberOfChildrenCountsWhenItIsVisible(): void
    {
        $tree = $this->importGedcomTree(
            'children-recorded-number',
            str_replace(
                "1 CHIL @B0@\n",
                "1 CHIL @B0@\n1 NCHI 5\n2 RESN confidential\n1 NCHI 3\n",
                self::families([[]]),
                $replaced,
            )
        );

        self::assertSame(1, $replaced, 'precondition: the family states two numbers');

        self::assertSame(['5' => 1], self::sizes($tree));

        Auth::logout();
        self::assertSame(['3' => 1], self::sizes($tree));
    }

    /**
     * The spelling of the pointers does not change what is counted.
     *
     * @param array<string, string> $changes The replacements by the text that they replace
     */
    #[Test]
    #[DataProvider('pointerProvider')]
    public function theSpellingOfThePointersDoesNotMatter(array $changes): void
    {
        $gedcom = self::families([['first family link' => 'confidential']]);

        foreach ($changes as $search => $replacement) {
            $gedcom = str_replace($search, $replacement, $gedcom, $replaced);

            self::assertGreaterThan(0, $replaced, 'precondition: the text holds ' . $search);
        }

        $tree = $this->importGedcomTree('children-pointers', $gedcom);

        self::assertSame(['2' => 1], self::sizes($tree));
        self::assertSame(1, $this->counts($tree)['three years apart'] ?? null);

        Auth::logout();
        self::assertSame(['1' => 1], self::sizes($tree));
        self::assertSame(0, $this->counts($tree)['three years apart'] ?? null);
    }

    /**
     * A child counts when the family names it, also when the record of the child does
     * not name the family. A family that only the child names does not have it as a
     * child, as in webtrees.
     */
    #[Test]
    public function theFamilyRecordDecidesWhoIsAChild(): void
    {
        $family = self::families([[]]);
        $named  = str_replace("1 FAMC @F0@\n", '', $family, $links);

        self::assertSame(2, $links, 'precondition: both children named the family');

        $tree = $this->importGedcomTree('children-family-link-only', $named);

        self::assertSame(['2' => 1], self::sizes($tree));
        self::assertSame(1, $this->counts($tree)['three years apart'] ?? null);

        $unnamed = str_replace(["1 CHIL @A0@\n", "1 CHIL @B0@\n"], '', $family, $links);

        self::assertSame(2, $links, 'precondition: the family named both children');

        $tree = $this->importGedcomTree('children-own-link-only', $unnamed);

        self::assertSame(['0' => 1], self::sizes($tree));
        self::assertSame(0, $this->counts($tree)['three years apart'] ?? null);
    }

    /**
     * @return array<string, array{array<string, string>}> The changes of the text
     */
    public static function pointerProvider(): array
    {
        return [
            'lower case'  => [['@A0@' => '@a0@', '@B0@' => '@b0@', '@F0@' => '@f0@']],
            'digits only' => [['@A0@' => '@10@', '@B0@' => '@11@', '@F0@' => '@12@']],
            'named twice' => [['1 CHIL @B0@' => "1 CHIL @B0@\n1 CHIL @B0@"]],
        ];
    }

    /**
     * A child that its own link names as adopted is a child of the family and no
     * sibling, in whatever letter case the link is written and whether or not the
     * tree shows private relationships.
     *
     * @param string $pointer              The pointer to the family as the child writes it
     * @param string $privateRelationships The value of the tree setting `SHOW_PRIVATE_RELATIONSHIPS`
     */
    #[Test]
    #[DataProvider('familyPointerProvider')]
    public function anAdoptedChildIsNoSibling(
        string $pointer,
        string $privateRelationships,
    ): void {
        $gedcom = str_replace(
            "1 FAMC @F0@\n0 @F0@ FAM\n",
            "1 FAMC {$pointer}\n2 PEDI adopted\n0 @F0@ FAM\n",
            self::families([[]]),
            $replaced
        );

        self::assertSame(1, $replaced, 'precondition: the second child names the family');

        $tree = $this->importGedcomTree('children-adopted', $gedcom);

        $tree->setPreference('SHOW_PRIVATE_RELATIONSHIPS', $privateRelationships);

        self::assertSame(['2' => 1], self::sizes($tree));
        self::assertSame(0, $this->counts($tree)['three years apart'] ?? null);
    }

    /**
     * The month of the first birth is the one of the oldest child, also when the
     * link of that child names no birth family.
     */
    #[Test]
    public function anAdoptedFirstChildGivesTheMonthOfTheFirstBirth(): void
    {
        $gedcom = str_replace(
            "1 FAMC @F0@\n0 @B0@ INDI\n",
            "1 FAMC @F0@\n2 PEDI adopted\n0 @B0@ INDI\n",
            self::families([[]]),
            $replaced
        );

        self::assertSame(1, $replaced, 'precondition: the first child names the family');

        $counts = $this->counts($this->importGedcomTree('children-adopted-first', $gedcom));

        self::assertSame(1, $counts['first child born in March'] ?? null);
        self::assertSame(0, $counts['first child born in April'] ?? null);
        self::assertSame(0, $counts['three years apart'] ?? null);
    }

    /**
     * The spellings of the link beside the record `F0` of the family, each with both
     * values of the setting for private relationships.
     *
     * @return array<string, array{string, string}> The pointer to the family and the setting
     */
    public static function familyPointerProvider(): array
    {
        return [
            'as the record'                                   => ['@F0@', '1'],
            'as the record, private relationships hidden'     => ['@F0@', '0'],
            'other letter case'                               => ['@f0@', '1'],
            'other letter case, private relationships hidden' => ['@f0@', '0'],
        ];
    }

    /**
     * A person whom an editor adds to the family as an adopted child is no sibling for
     * the editor while the change awaits approval, and unknown to a visitor.
     */
    #[Test]
    public function aPendingAdoptedChildIsNoSibling(): void
    {
        $gedcom = str_replace("1 CHIL @B0@\n", '', self::families([[]]), $replaced);

        self::assertSame(1, $replaced, 'precondition: the family names one child');

        $tree = $this->importGedcomTree('children-pending-adoption', $gedcom);

        preg_match('/^0 @F0@ .*?(?=\n0 )/ms', $gedcom, $match);

        $family = $match[0] ?? self::fail('The family does not exist.');
        $child  = "0 @N0@ INDI\n1 NAME Nora /Test/\n1 SEX F\n1 BIRT\n2 DATE 10 APR 1834\n1 DEAT\n2 DATE 1890\n1 FAMC @F0@";

        $this->addPendingChange($tree, 'F0', $family, $family . "\n1 CHIL @N0@");
        $this->addPendingChange($tree, 'N0', '', $child . "\n2 PEDI adopted");

        self::assertSame(['2' => 1], self::sizes($tree));
        self::assertSame(0, $this->counts($tree)['three years apart'] ?? null);

        // The control is the same change with a birth link.
        $control = $this->importGedcomTree('children-pending-birth-link', $gedcom);

        $this->addPendingChange($control, 'F0', $family, $family . "\n1 CHIL @N0@");
        $this->addPendingChange($control, 'N0', '', $child);

        self::assertSame(1, $this->counts($control)['three years apart'] ?? null);

        Auth::logout();
        self::assertSame(['1' => 1], self::sizes($tree));
    }

    /**
     * The link of a child before and after a change that awaits approval.
     *
     * @return array<string, array{string, string, int, int}> The accepted and the pending detail of the link, the sibling gaps of the editor and of a visitor
     */
    public static function pendingPedigreeProvider(): array
    {
        return [
            'birth child becomes adopted' => ['', "\n2 PEDI adopted", 0, 1],
            'adopted child becomes birth' => ["\n2 PEDI adopted", "\n2 PEDI birth", 1, 0],
        ];
    }

    /**
     * A pending change of the link of an existing child counts for the editor alone.
     *
     * @param string $accepted The accepted detail of the link
     * @param string $pending  The detail of the link after the change
     * @param int    $editor   The sibling gaps that the editor sees
     * @param int    $visitor  The sibling gaps that a visitor sees
     */
    #[Test]
    #[DataProvider('pendingPedigreeProvider')]
    public function aPendingChangeOfTheLinkCountsForTheEditorAlone(
        string $accepted,
        string $pending,
        int $editor,
        int $visitor,
    ): void {
        preg_match('/^0 @B0@ .*?(?=\n0 )/ms', self::families([[]]), $match);

        $child = $match[0] ?? self::fail('The child does not exist.');
        $tree  = $this->importGedcomTree(
            'children-pending-pedigree',
            str_replace($child, $child . $accepted, self::families([[]])),
        );

        $this->addPendingChange($tree, 'B0', $child . $accepted, $child . $pending);

        self::assertSame($editor, $this->counts($tree)['three years apart'] ?? null);

        Auth::logout();
        self::assertSame($visitor, $this->counts($tree)['three years apart'] ?? null);
    }

    /**
     * The host hides the record of a living child from visitors and a confidential
     * link from members. The adopted child with either of them pins that the accepted
     * link is read all the same, the birth children are the control.
     *
     * @return array<string, array{string, bool, int}> The accepted detail of the link, whether the children live and the sibling gaps
     */
    public static function deletedFamilyProvider(): array
    {
        return [
            'adopted child'                    => ["\n2 PEDI adopted", false, 0],
            'adopted child, confidential link' => ["\n2 PEDI adopted\n2 RESN confidential", false, 0],
            'birth child'                      => ['', false, 1],
            'living adopted child'             => ["\n2 PEDI adopted", true, 0],
            'living birth child'               => ['', true, 1],
        ];
    }

    /**
     * The host takes the links to a family out of the records of the children when an
     * editor deletes the family. Until the change is approved the family keeps its
     * numbers, so the accepted link decides.
     *
     * @param string $detail The accepted detail of the link of the second child
     * @param bool   $living Whether the children live
     * @param int    $gaps   The sibling gaps
     */
    #[Test]
    #[DataProvider('deletedFamilyProvider')]
    public function aFamilyThatAwaitsDeletionKeepsItsSiblings(
        string $detail,
        bool $living,
        int $gaps,
    ): void {
        $gedcom = str_replace("1 FAMC @F0@\n0 @F0@ FAM\n", "1 FAMC @F0@{$detail}\n0 @F0@ FAM\n", self::families([[]]));

        if ($living) {
            $gedcom = str_replace(["1 DEAT\n2 DATE 1890\n", ' 1831', ' 1834'], ['', ' 2011', ' 2014'], $gedcom);

            self::assertStringNotContainsString('1 DEAT', $gedcom, 'precondition: nobody has a death');
            self::assertStringContainsString(' 2014', $gedcom, 'precondition: the births are recent');
        }

        $tree = $this->importGedcomTree('children-deleted-family', $gedcom);

        self::assertSame($gaps, $this->counts($tree)['three years apart'] ?? null, 'before the deletion');

        foreach (['A0' => '', 'B0' => $detail] as $xref => $linkDetail) {
            preg_match("/^0 @{$xref}@ .*?(?=\n0 )/ms", $gedcom, $match);

            $accepted = $match[0] ?? self::fail('The child does not exist.');
            $pending  = str_replace("\n1 FAMC @F0@" . $linkDetail, '', $accepted, $replaced);

            self::assertSame(1, $replaced, 'precondition: the child names the family');

            $this->addPendingChange($tree, $xref, $accepted, $pending);
        }

        $this->addPendingChange($tree, 'F0', '0 @F0@ FAM', '');

        // A new request reads the records with their pending changes.
        Registry::cache(new CacheFactory());

        self::assertSame(['2' => 1], self::sizes($tree));
        self::assertSame($gaps, $this->counts($tree)['three years apart'] ?? null);
    }

    /**
     * What a pending change removes does not count for a viewer who sees the change.
     * A family whose whole record awaits deletion keeps its numbers until the change
     * is approved.
     *
     * @param string                     $xref   The XREF of the changed record
     * @param string                     $number The recorded number of children of the family, empty for none
     * @param array{string, string}|null $edit   The text to search for and its replacement, null to delete the record
     * @param array<array-key, int>      $sizes  The families by the number of children
     * @param string                     $month  The month of the first birth
     */
    #[Test]
    #[DataProvider('pendingChangeProvider')]
    public function aPendingChangeCountsAsTheViewerSeesIt(
        string $xref,
        string $number,
        ?array $edit,
        array $sizes,
        string $month,
    ): void {
        $gedcom = str_replace("1 CHIL @B0@\n", "1 CHIL @B0@\n" . $number, self::families([[]]));
        $tree   = $this->importGedcomTree('children-pending', $gedcom);

        preg_match("/^0 @{$xref}@ .*?(?=\n0 )/ms", $gedcom, $match);

        $accepted = $match[0] ?? self::fail('The record does not exist.');
        $pending  = '';

        if ($edit !== null) {
            $pending = str_replace($edit[0], $edit[1], $accepted, $replaced);

            self::assertSame(1, $replaced, 'precondition: the record holds the text');
        }

        $this->addPendingChange($tree, $xref, $accepted, $pending);

        self::assertSame($sizes, self::sizes($tree));
        self::assertSame(
            [$month => 1],
            array_filter(
                self::childrenRepository($tree)->firstChildrenByMonth(),
                static fn (int $families): bool => $families > 0,
            ),
        );
    }

    /**
     * @return array<string, array{string, string, array{string, string}|null, array<array-key, int>, string}>
     */
    public static function pendingChangeProvider(): array
    {
        return [
            'a removed child'                    => ['F0', '', ["\n1 CHIL @A0@", ''], ['1' => 1], 'APR'],
            'a removed number'                   => ['F0', "1 NCHI 4\n", ["\n1 NCHI 4", ''], ['2' => 1], 'MAR'],
            'a moved birth'                      => ['A0', '', ['10 MAR 1831', '10 JUN 1831'], ['2' => 1], 'JUN'],
            'a family that awaits deletion'      => ['F0', '', null, ['2' => 1], 'MAR'],
            'a number in a family to be deleted' => ['F0', "1 NCHI 4\n", null, ['4' => 1], 'MAR'],
        ];
    }

    /**
     * A pointer to a person that the tree does not hold counts as a child, as the
     * recorded number of children would.
     */
    #[Test]
    public function aChildWithoutARecordCounts(): void
    {
        $tree = $this->importGedcomTree(
            'children-without-record',
            str_replace('1 CHIL @B0@', "1 CHIL @B0@\n1 CHIL @Z9@", self::families([[]])),
        );

        Auth::logout();
        self::assertSame(['3' => 1], self::sizes($tree));
    }

    /**
     * A recorded number that is smaller than the number of children in the tree does
     * not take a child away.
     */
    #[Test]
    public function aSmallerRecordedNumberDoesNotCount(): void
    {
        $tree = $this->importGedcomTree(
            'children-smaller-number',
            str_replace('1 CHIL @B0@', "1 CHIL @B0@\n1 NCHI 1", self::families([[]])),
        );

        self::assertSame([2 => 1], self::sizes($tree));
    }

    /**
     * A family that its own restriction shows to everyone leaves out the child whose
     * record is hidden.
     */
    #[Test]
    public function aHiddenChildOfAnOpenFamilyDoesNotCount(): void
    {
        $tree = $this->importGedcomTree(
            'children-open-family',
            self::families([['family' => 'none', 'first child' => 'confidential']]),
        );

        self::assertSame([2 => 1], self::sizes($tree));

        Auth::logout();
        self::assertSame([1 => 1], self::sizes($tree));
    }

    /**
     * A viewer who sees no family gets empty cards.
     */
    #[Test]
    public function aTreeWithoutAVisibleFamilyGivesEmptyCards(): void
    {
        $tree = $this->importGedcomTree(
            'children-none-visible',
            self::families([['family' => 'confidential']]),
        );

        Auth::logout();

        foreach ($this->counts($tree) as $card => $count) {
            self::assertEqualsWithDelta(0.0, $count, 0.0, $card);
        }
    }

    /**
     * A birth that names the month alone counts for the month of the first child and
     * gives no gap between siblings, because the gap needs the day.
     */
    #[Test]
    public function aBirthWithoutADayGivesNoSiblingGap(): void
    {
        $tree = $this->importGedcomTree(
            'children-month-only',
            str_replace('2 DATE 10 MAR 1831', '2 DATE MAR 1831', self::families([[]])),
        );

        $counts = $this->counts($tree);

        self::assertSame(1, $counts['first child born in March'] ?? null);
        self::assertSame(0, $counts['three years apart'] ?? null);
    }

    /**
     * The tab walks over the families once for the cards about the couples and the
     * cards about the children, because the host resolves each family with all its
     * members.
     */
    #[Test]
    public function theFamilyTabReadsEachFamilyOnce(): void
    {
        $tree = $this->importGedcomTree('children-one-walk', self::families([[]]));

        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();

        $children = self::childrenRepository($tree);
        $children->averageChildrenPerFamily();

        $walk = $this->familyReads();

        DB::connection()->flushQueryLog();

        $this->renderStatisticTab($tree, 'family');

        $tab = $this->familyReads();

        DB::connection()->disableQueryLog();

        self::assertSame(1, $walk, 'precondition: one walk reads the family texts once');
        self::assertSame($walk, $tab);
    }

    /**
     * The number of queries that read the texts of a block of families.
     *
     * @return int The number of queries
     */
    private function familyReads(): int
    {
        return count(
            array_filter(
                DB::connection()->getQueryLog(),
                static fn (array $entry): bool => preg_match(
                    '/^select .*f_gedcom.* from .*families.* in \(/',
                    $entry['query'],
                ) === 1,
            )
        );
    }
}
