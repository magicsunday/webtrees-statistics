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
use Fisharebest\Webtrees\Tree;
use MagicSunday\Webtrees\Statistic\Repository\DivorceRepository;
use MagicSunday\Webtrees\Statistic\Repository\MarriageRepository;
use MagicSunday\Webtrees\Statistic\Repository\VisibleMarriageRepository;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\VisibleFamily;
use PHPUnit\Framework\Attributes\Test;

use function array_column;
use function array_sum;
use function range;

/**
 * Checks that the marriage and divorce cards count only the families, links and
 * facts that the viewer may see.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class MarriageAggregationPrivacyIntegrationTest extends AbstractIntegrationTestCase
{
    /**
     * The number of couples that each card counts for the current viewer.
     *
     * @param Tree $tree The tree the statistics are computed for
     *
     * @return array<string, int> The counts by card
     */
    private function counts(Tree $tree): array
    {
        $visibleMarriages = new VisibleMarriageRepository($tree);
        $marriages        = new MarriageRepository($tree, $visibleMarriages);
        $divorces         = new DivorceRepository($visibleMarriages);

        return [
            'age at marriage, husbands' => $marriages->ageAtMarriageDistribution('M')['30–34'] ?? 0,
            'age at marriage, wives'    => $marriages->ageAtMarriageDistribution('F')['20–24'] ?? 0,
            'age gap'                   => $marriages->ageGapDistribution()['5–9']['left'] ?? 0,
            'widowhood'                 => $marriages->widowhoodYearsDistribution()['10–14'] ?? 0,
            'weddings by century'       => $marriages->weddingsByCentury()[19] ?? 0,
            'weddings by month'         => $marriages->weddingsByMonth()['MAR'] ?? 0,
            'divorces by century'       => $divorces->divorcesByCentury()[19] ?? 0,
            'divorces by month'         => $divorces->divorcesByMonth()['SEP'] ?? 0,
            'age at divorce, husbands'  => $divorces->ageAtDivorceDistribution('M')['40–49'] ?? 0,
            'age at divorce, wives'     => $divorces->ageAtDivorceDistribution('F')['30–39'] ?? 0,
        ];
    }

    /**
     * The GEDCOM text of couples that share every date and differ in the place of
     * one restriction. The husband was born in 1800 and died in 1850, the wife was
     * born in 1806 and died in 1862. They married in March 1830 and divorced in
     * September 1845.
     *
     * @param list<array<string, string>> $restrictions The restriction of each couple by the restricted place
     *
     * @return string The GEDCOM text
     */
    private static function couples(array $restrictions): string
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach ($restrictions as $number => $restriction) {
            $line = static fn (string $place, int $level): string => isset($restriction[$place])
                ? "{$level} RESN {$restriction[$place]}\n"
                : '';

            $gedcom .= "0 @H{$number}@ INDI\n1 NAME Hans /Test/\n1 SEX M\n"
                . "1 BIRT\n2 DATE 1 JAN 1800\n" . $line('husband birth', 2)
                . "1 DEAT\n2 DATE 1 JAN 1850\n1 FAMS @F{$number}@\n" . $line('husband family link', 2)
                . "0 @W{$number}@ INDI\n1 NAME Wilma /Test/\n1 SEX F\n"
                . "1 BIRT\n2 DATE 1 JAN 1806\n1 DEAT\n2 DATE 1 JAN 1862\n" . $line('wife death', 2)
                . "1 FAMS @F{$number}@\n"
                . "0 @F{$number}@ FAM\n" . $line('family', 1)
                . "1 HUSB @H{$number}@\n1 WIFE @W{$number}@\n" . $line('wife link', 2)
                . "1 MARR\n2 DATE 10 MAR 1830\n" . $line('marriage', 2)
                . "1 DIV\n2 DATE 10 SEP 1845\n" . $line('divorce', 2);
        }

        return $gedcom . "0 TRLR\n";
    }

    /**
     * Every card leaves out a couple whose family, link or fact the viewer may not
     * see, and only the cards that need the hidden part do so. The administrator
     * sees every couple. The member also sees the family with the
     * `privacy` restriction, which a visitor does not.
     */
    #[Test]
    public function theCardsCountOnlyWhatTheViewerMaySee(): void
    {
        $tree = $this->importGedcomTree('marriage-cards-privacy', self::couples([
            [],
            ['family' => 'privacy'],
            ['family' => 'confidential'],
            ['husband birth' => 'confidential'],
            ['husband family link' => 'confidential'],
            ['wife death' => 'confidential'],
            ['wife link' => 'confidential'],
            ['marriage' => 'confidential'],
            ['divorce' => 'confidential'],
        ]));

        $visitor = [
            'age at marriage, husbands' => 4,
            'age at marriage, wives'    => 5,
            'age gap'                   => 4,
            'widowhood'                 => 4,
            'weddings by century'       => 6,
            'weddings by month'         => 6,
            'divorces by century'       => 6,
            'divorces by month'         => 6,
            'age at divorce, husbands'  => 4,
            'age at divorce, wives'     => 5,
        ];

        $administrator = [];
        $member        = [];

        foreach ($visitor as $card => $count) {
            $administrator[$card] = 9;
            $member[$card]        = $count + 1;
        }

        self::assertSame($administrator, $this->counts($tree), 'the administrator sees every couple');

        Auth::logout();

        self::assertSame($visitor, $this->counts($tree), 'the visitor');

        $this->loginAsMember($tree);

        self::assertSame($member, $this->counts($tree), 'the member');
    }

    /**
     * The youngest and the oldest spouse are picked among the visible marriages, so
     * a hidden holder makes room for the next one and does not empty the card.
     */
    #[Test]
    public function theSpouseRecordsPassToTheNextVisibleHolder(): void
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach ([1 => 1814, 2 => 1810, 3 => 1790, 4 => 1770] as $number => $year) {
            $hidden = ($number === 1) || ($number === 4) ? "2 RESN confidential\n" : '';

            $gedcom .= "0 @H{$number}@ INDI\n1 NAME Hans /Test/\n1 SEX M\n1 BIRT\n2 DATE 1 JAN {$year}\n{$hidden}1 FAMS @F{$number}@\n"
                . "0 @F{$number}@ FAM\n1 HUSB @H{$number}@\n1 MARR\n2 DATE 10 MAR 1830\n";
        }

        $tree    = $this->importGedcomTree('spouse-records-privacy', $gedcom . "0 TRLR\n");
        $holders = static function () use ($tree): array {
            $marriages = new MarriageRepository($tree, new VisibleMarriageRepository($tree));
            $youngest  = $marriages->youngestSpouseAtMarriageRecord('M');
            $oldest    = $marriages->oldestSpouseAtMarriageRecord('M');

            return [
                [$youngest?->individual->xref(), $youngest?->ageYears],
                [$oldest?->individual->xref(), $oldest?->ageYears],
            ];
        };

        self::assertSame([['H1', 16], ['H4', 60]], $holders());

        Auth::logout();

        self::assertSame([['H2', 20], ['H3', 40]], $holders());
    }

    /**
     * The remarriage interval needs the death of the first wife and both weddings.
     * Each widower lost his first wife in January 1830 and married again in
     * May 1830. One has a hidden death, one a hidden first family and one a hidden
     * second wedding.
     */
    #[Test]
    public function theRemarriageIntervalReadsOnlyVisibleDeathsAndWeddings(): void
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach (['', 'death', 'first family', 'second wedding'] as $number => $hidden) {
            $line = static fn (string $place, int $level): string => $place === $hidden
                ? "{$level} RESN confidential\n"
                : '';

            $gedcom .= "0 @H{$number}@ INDI\n1 NAME Hans /Test/\n1 SEX M\n1 DEAT\n2 DATE 1860\n1 FAMS @A{$number}@\n1 FAMS @B{$number}@\n"
                . "0 @V{$number}@ INDI\n1 NAME Vera /Test/\n1 SEX F\n1 DEAT\n2 DATE 1 JAN 1830\n" . $line('death', 2) . "1 FAMS @A{$number}@\n"
                . "0 @W{$number}@ INDI\n1 NAME Wilma /Test/\n1 SEX F\n1 DEAT\n2 DATE 1870\n1 FAMS @B{$number}@\n"
                . "0 @A{$number}@ FAM\n" . $line('first family', 1) . "1 HUSB @H{$number}@\n1 WIFE @V{$number}@\n1 MARR\n2 DATE 1 JAN 1820\n"
                . "0 @B{$number}@ FAM\n1 HUSB @H{$number}@\n1 WIFE @W{$number}@\n1 MARR\n2 DATE 10 MAY 1830\n" . $line('second wedding', 2);
        }

        $tree      = $this->importGedcomTree('remarriage-privacy', $gedcom . "0 TRLR\n");
        $intervals = static function () use ($tree): array {
            $bands = (new MarriageRepository($tree, new VisibleMarriageRepository($tree)))->remarriageIntervalDistribution();

            return [$bands['<6'] ?? null, array_sum($bands)];
        };

        self::assertSame([4, 4], $intervals());

        Auth::logout();

        self::assertSame([1, 1], $intervals());
    }

    /**
     * A restriction of `none` keeps both families visible, although the visitor may
     * not see the husband. The weddings count, his remarriage does not.
     */
    #[Test]
    public function theRemarriageIntervalLeavesOutAHiddenPersonOfAVisibleFamily(): void
    {
        $tree = $this->importGedcomTree(
            'remarriage-hidden-person',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @H1@ INDI\n1 NAME Hans /Test/\n1 SEX M\n1 RESN confidential\n1 FAMS @A@\n1 FAMS @B@\n"
            . "0 @V@ INDI\n1 NAME Vera /Test/\n1 SEX F\n1 DEAT\n2 DATE 1 JAN 1830\n1 FAMS @A@\n"
            . "0 @W@ INDI\n1 NAME Wilma /Test/\n1 SEX F\n1 DEAT Y\n1 FAMS @B@\n"
            . "0 @A@ FAM\n1 RESN none\n1 HUSB @H1@\n1 WIFE @V@\n1 MARR\n2 DATE 1 JAN 1820\n"
            . "0 @B@ FAM\n1 RESN none\n1 HUSB @H1@\n1 WIFE @W@\n1 MARR\n2 DATE 10 MAY 1830\n0 TRLR\n",
        );

        $counts = static function () use ($tree): array {
            $marriages = new MarriageRepository($tree, new VisibleMarriageRepository($tree));

            return [
                array_sum($marriages->weddingsByCentury()),
                array_sum($marriages->remarriageIntervalDistribution()),
            ];
        };

        self::assertSame([2, 1], $counts());

        Auth::logout();

        self::assertSame([2, 0], $counts());
    }

    /**
     * The person with the most marriages is the one with the most visible
     * families. The husband H1 has three families, of which a visitor sees one, H2
     * has two. H3 has two visible families as well and loses the tie.
     */
    #[Test]
    public function theMostSpousesRecordCountsOnlyVisibleFamilies(): void
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach ([1 => ['1 RESN confidential', '1 RESN confidential', ''], 2 => ['', ''], 3 => ['', '']] as $number => $families) {
            $person = "0 @H{$number}@ INDI\n1 NAME Hans /Test/\n1 SEX M\n1 DEAT Y\n";

            foreach ($families as $position => $restriction) {
                $person .= "1 FAMS @F{$number}{$position}@\n";
                $gedcom .= "0 @F{$number}{$position}@ FAM\n1 HUSB @H{$number}@\n" . ($restriction === '' ? '' : $restriction . "\n");
            }

            $gedcom .= $person;
        }

        $tree   = $this->importGedcomTree('most-spouses-privacy', $gedcom . "0 TRLR\n");
        $holder = static function () use ($tree): array {
            $record = (new MarriageRepository($tree, new VisibleMarriageRepository($tree)))->mostSpousesRecord();

            return [$record?->individual->xref(), $record?->count];
        };

        self::assertSame(['H1', 3], $holder());

        Auth::logout();

        self::assertSame(['H2', 2], $holder());
    }

    /**
     * A family does not count as a marriage of a person for a visitor when the link
     * is restricted, in the person or in the family.
     */
    #[Test]
    public function theMostSpousesRecordLeavesOutAHiddenLink(): void
    {
        $tree = $this->importGedcomTree(
            'most-spouses-hidden-link',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @H1@ INDI\n1 NAME Hans /Test/\n1 SEX M\n1 DEAT Y\n1 FAMS @F1@\n1 FAMS @F2@\n2 RESN confidential\n"
            . "0 @H2@ INDI\n1 NAME Karl /Test/\n1 SEX M\n1 DEAT Y\n1 FAMS @F3@\n1 FAMS @F4@\n"
            . "0 @F1@ FAM\n1 HUSB @H1@\n0 @F2@ FAM\n1 HUSB @H1@\n"
            . "0 @F3@ FAM\n1 HUSB @H2@\n0 @F4@ FAM\n1 HUSB @H2@\n2 RESN confidential\n"
            . "0 @W1@ INDI\n1 NAME Wilma /Test/\n1 SEX F\n1 DEAT Y\n1 FAMS @F5@\n1 FAMS @F6@\n"
            . "0 @F5@ FAM\n1 WIFE @W1@\n0 @F6@ FAM\n1 WIFE @W1@\n2 RESN confidential\n0 TRLR\n",
        );

        $record = (new MarriageRepository($tree, new VisibleMarriageRepository($tree)))->mostSpousesRecord();

        self::assertSame(['H1', 2], [$record?->individual->xref(), $record?->count]);

        Auth::logout();

        self::assertNull((new MarriageRepository($tree, new VisibleMarriageRepository($tree)))->mostSpousesRecord());
    }

    /**
     * A link to a family that the tree does not hold is no marriage, so H2 with two
     * families wins over H1 with one family and two such links.
     */
    #[Test]
    public function theMostSpousesRecordIgnoresLinksToMissingFamilies(): void
    {
        $tree = $this->importGedcomTree(
            'most-spouses-missing-family',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @H1@ INDI\n1 NAME Hans /Test/\n1 SEX M\n1 FAMS @F1@\n1 FAMS @F8@\n1 FAMS @F9@\n"
            . "0 @H2@ INDI\n1 NAME Karl /Test/\n1 SEX M\n1 FAMS @F2@\n1 FAMS @F3@\n"
            . "0 @F1@ FAM\n1 HUSB @H1@\n0 @F2@ FAM\n1 HUSB @H2@\n0 @F3@ FAM\n1 HUSB @H2@\n0 TRLR\n",
        );

        $record = (new MarriageRepository($tree, new VisibleMarriageRepository($tree)))->mostSpousesRecord();

        self::assertSame(['H2', 2], [$record?->individual->xref(), $record?->count]);
    }

    /**
     * On the same number of visible families the smaller XREF wins, also when the
     * other person has more links.
     */
    #[Test]
    public function theMostSpousesRecordTakesTheSmallerXrefOnATie(): void
    {
        $tree = $this->importGedcomTree(
            'most-spouses-tie',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @I1@ INDI\n1 NAME Hans /Test/\n1 SEX M\n1 FAMS @F1@\n1 FAMS @F2@\n"
            . "0 @I2@ INDI\n1 NAME Otto /Test/\n1 SEX M\n1 FAMS @F5@\n1 FAMS @F6@\n"
            . "0 @I9@ INDI\n1 NAME Karl /Test/\n1 SEX M\n1 FAMS @F3@\n1 FAMS @F4@\n1 FAMS @F9@\n"
            . "0 @F1@ FAM\n1 HUSB @I1@\n0 @F2@ FAM\n1 HUSB @I1@\n"
            . "0 @F3@ FAM\n1 HUSB @I9@\n0 @F4@ FAM\n1 HUSB @I9@\n"
            . "0 @F5@ FAM\n1 HUSB @I2@\n0 @F6@ FAM\n1 HUSB @I2@\n0 TRLR\n",
        );

        $record = (new MarriageRepository($tree, new VisibleMarriageRepository($tree)))->mostSpousesRecord();

        self::assertSame(['I1', 2], [$record?->individual->xref(), $record?->count]);
    }

    /**
     * The person with the most families wins wherever they stand in the order of the
     * XREFs, also behind a person with fewer families than the ones before.
     */
    #[Test]
    public function theMostSpousesRecordFindsTheHolderBehindFewerMarriages(): void
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach (['I1' => 3, 'I2' => 2, 'I3' => 4] as $xref => $families) {
            $gedcom .= "0 @{$xref}@ INDI\n1 NAME Hans /Test/\n1 SEX M\n";

            foreach (range(1, $families) as $number) {
                $gedcom .= "1 FAMS @{$xref}F{$number}@\n";
            }

            foreach (range(1, $families) as $number) {
                $gedcom .= "0 @{$xref}F{$number}@ FAM\n1 HUSB @{$xref}@\n";
            }
        }

        $tree   = $this->importGedcomTree('most-spouses-order', $gedcom . "0 TRLR\n");
        $record = (new MarriageRepository($tree, new VisibleMarriageRepository($tree)))->mostSpousesRecord();

        self::assertSame(['I3', 4], [$record?->individual->xref(), $record?->count]);
    }

    /**
     * The holder found among the first people keeps the record when more people
     * follow than are checked at once.
     */
    #[Test]
    public function theMostSpousesRecordSpansMorePeopleThanAreCheckedAtOnce(): void
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @Z@ INDI\n1 NAME Karl /Test/\n1 SEX M\n1 FAMS @ZA@\n1 FAMS @ZB@\n1 FAMS @ZC@\n"
            . "0 @ZA@ FAM\n1 HUSB @Z@\n0 @ZB@ FAM\n1 HUSB @Z@\n0 @ZC@ FAM\n1 HUSB @Z@\n";

        foreach (range(1, VisibleFamily::CHUNK_SIZE + 1) as $number) {
            $gedcom .= "0 @P{$number}@ INDI\n1 NAME Hans /Test/\n1 SEX M\n1 FAMS @A{$number}@\n1 FAMS @B{$number}@\n"
                . "0 @A{$number}@ FAM\n1 HUSB @P{$number}@\n0 @B{$number}@ FAM\n1 HUSB @P{$number}@\n";
        }

        $tree   = $this->importGedcomTree('most-spouses-chunks', $gedcom . "0 TRLR\n");
        $record = (new MarriageRepository($tree, new VisibleMarriageRepository($tree)))->mostSpousesRecord();

        self::assertSame(['Z', 3], [$record?->individual->xref(), $record?->count]);
    }

    /**
     * The gap of a couple without any wedding date still counts, because the card
     * reads the births alone.
     */
    #[Test]
    public function theAgeGapNeedsNoWedding(): void
    {
        $tree = $this->importGedcomTree(
            'age-gap-without-wedding',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @H1@ INDI\n1 NAME Hans /Test/\n1 SEX M\n1 BIRT\n2 DATE 1 JAN 1800\n1 FAMS @F1@\n"
            . "0 @W1@ INDI\n1 NAME Wilma /Test/\n1 SEX F\n1 BIRT\n2 DATE 1 JAN 1806\n1 FAMS @F1@\n"
            . "0 @F1@ FAM\n1 HUSB @H1@\n1 WIFE @W1@\n0 TRLR\n",
        );

        $gaps = (new MarriageRepository($tree, new VisibleMarriageRepository($tree)))->ageGapDistribution();

        self::assertSame(1, array_sum(array_column($gaps, 'left')));
        self::assertSame(0, array_sum(array_column($gaps, 'right')));
    }
}
