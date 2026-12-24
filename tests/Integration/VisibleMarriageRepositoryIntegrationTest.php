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
use MagicSunday\Webtrees\Statistic\Enum\MarriageEndReason;
use MagicSunday\Webtrees\Statistic\Model\Marriage\EndedMarriage;
use MagicSunday\Webtrees\Statistic\Repository\VisibleMarriageRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

use function array_column;
use function array_map;

/**
 * Integration test of the per-request read of the marriages the viewer may see.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class VisibleMarriageRepositoryIntegrationTest extends AbstractIntegrationTestCase
{
    /**
     * The husband of F1 dies on the day of the divorce, so the divorce ends the
     * marriage. The husband of F2 dies a day before it, so his death does.
     */
    #[Test]
    public function theDivorceWinsATieWithADeathOnTheSameDay(): void
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach ([1 => '2 JAN 1930', 2 => '1 JAN 1930'] as $number => $death) {
            $gedcom .= "0 @I{$number}@ INDI\n1 NAME Paul /Test/\n1 DEAT\n2 DATE {$death}\n1 FAMS @F{$number}@\n"
                . "0 @F{$number}@ FAM\n1 HUSB @I{$number}@\n1 MARR\n2 DATE 1 JAN 1900\n1 DIV\n2 DATE 2 JAN 1930\n";
        }

        $marriages = new VisibleMarriageRepository($this->importGedcomTree('marriage-tie', $gedcom . "0 TRLR\n"));

        self::assertEqualsCanonicalizing(
            [['F1', MarriageEndReason::Divorce], ['F2', MarriageEndReason::Death]],
            array_map(static fn (EndedMarriage $marriage): array => [$marriage->xref, $marriage->endReason], $marriages->ended()),
        );
    }

    /**
     * An event on the day of the wedding does not end the marriage. A date that
     * names the year alone starts on the first day of that year.
     *
     * @param string $death   The lines of the husband's death
     * @param string $divorce The lines of the divorce
     */
    #[Test]
    #[DataProvider('eventsOnTheDayOfTheWedding')]
    public function anEventOnTheDayOfTheWeddingDoesNotEndTheMarriage(string $death, string $divorce): void
    {
        $marriages = new VisibleMarriageRepository($this->importGedcomTree(
            'marriage-same-day',
            "0 HEAD\n1 CHAR UTF-8\n0 @I1@ INDI\n1 NAME Paul /Test/\n{$death}1 FAMS @F1@\n"
            . "0 @F1@ FAM\n1 HUSB @I1@\n1 MARR\n2 DATE 1 JAN 1900\n{$divorce}0 TRLR\n",
        ));

        self::assertCount(1, $marriages->all());
        self::assertSame([], $marriages->ended());
    }

    /**
     * An event that dates to the day of the wedding.
     *
     * @return iterable<string, array{string, string}> The lines of the death and of the divorce
     */
    public static function eventsOnTheDayOfTheWedding(): iterable
    {
        yield 'a divorce' => ['', "1 DIV\n2 DATE 1 JAN 1900\n"];
        yield 'a death in the year of the wedding' => ["1 DEAT\n2 DATE 1900\n", ''];
    }

    /**
     * A marriage that counts as divorced ends with the first of the divorces that
     * count and date after the wedding, or with an earlier death. Without such a
     * divorce its end is unknown, and the death does not end it. A divorce that is
     * certainly earlier than the wedding neither counts nor ends the marriage. The
     * husband dies in 1950 in every case.
     *
     * @param list<string>           $divorces The dates of the divorces, an empty one for a divorce without a date
     * @param bool                   $divorced Whether the marriage counts as divorced
     * @param MarriageEndReason|null $reason   What ends the marriage, null for an unknown end
     * @param string                 $wedding  The date of the wedding
     */
    #[Test]
    #[DataProvider('divorcesNextToADeath')]
    public function theDivorceDatesDecideWhatEndsTheMarriage(
        array $divorces,
        bool $divorced,
        ?MarriageEndReason $reason,
        string $wedding = '1925',
    ): void {
        $events = '';

        foreach ($divorces as $date) {
            $events .= "1 DIV\n" . ($date === '' ? '' : "2 DATE {$date}\n");
        }

        $marriages = (new VisibleMarriageRepository($this->importGedcomTree(
            'marriage-open-order',
            "0 HEAD\n1 CHAR UTF-8\n0 @I1@ INDI\n1 NAME Paul /Test/\n1 DEAT\n2 DATE 1950\n1 FAMS @F1@\n"
            . "0 @F1@ FAM\n1 HUSB @I1@\n1 MARR\n2 DATE {$wedding}\n{$events}0 TRLR\n",
        )))->all();

        self::assertCount(1, $marriages);
        self::assertSame($divorced, $marriages[0]->divorced);
        self::assertSame($reason, $marriages[0]->ended?->endReason);
    }

    /**
     * The dates of the divorces of a couple with the result and the date of the
     * wedding when it is not 1925.
     *
     * @return iterable<string, array{0: list<string>, 1: bool, 2: MarriageEndReason|null, 3?: string}>
     */
    public static function divorcesNextToADeath(): iterable
    {
        yield 'no divorce' => [[], false, MarriageEndReason::Death];
        yield 'before the year of the wedding' => [['BEF 1925'], false, MarriageEndReason::Death];
        yield 'the year of the wedding' => [['1925'], true, null];
        yield 'after an earlier year' => [['AFT 1910'], true, null];
        yield 'no date' => [[''], true, null];
        yield 'an earlier year' => [['1910'], false, MarriageEndReason::Death];
        yield 'an earlier year and no date' => [['1910', ''], true, null];
        yield 'the year of the wedding and a later one' => [['1925', '1930'], true, MarriageEndReason::Divorce];
        yield 'a day in the year of the wedding' => [['15 JUN 1925'], true, MarriageEndReason::Divorce];
        yield 'before a later year' => [['BEF 1930'], true, MarriageEndReason::Divorce];
        yield 'the year of the death' => [['1950'], true, MarriageEndReason::Divorce];
        yield 'a day in the year before the wedding' => [['15 JUN 1925'], false, MarriageEndReason::Death, 'AFT 1925'];
        yield 'a day in the year before the wedding and a year after the death' => [['15 JUN 1925', '1960'], true, MarriageEndReason::Death, 'AFT 1925'];
        yield 'a day in the year before the wedding and no date' => [['15 JUN 1925', ''], true, null, 'AFT 1925'];
        yield 'a later year and no date' => [['1930', ''], true, MarriageEndReason::Divorce];
    }

    /**
     * A family whose whole record awaits deletion keeps its wedding until the
     * change is approved, but its marriage has no end.
     */
    #[Test]
    public function aFamilyThatAwaitsDeletionHasNoEndOfTheMarriage(): void
    {
        $family = "0 @F1@ FAM\n1 MARR\n2 DATE 1 JAN 1900\n1 DIV\n2 DATE 1 JAN 1910";
        $tree   = $this->importGedcomTree('marriage-deletion', "0 HEAD\n1 CHAR UTF-8\n{$family}\n0 TRLR\n");

        self::assertCount(1, (new VisibleMarriageRepository($tree))->ended(), 'precondition: the marriage has an end');

        $this->addPendingChange($tree, 'F1', $family, '');

        $marriages = new VisibleMarriageRepository($tree);

        self::assertCount(1, $marriages->all());
        self::assertSame([], $marriages->ended());
    }

    /**
     * A wedding that only a change awaiting approval adds does not count, whether or
     * not the children were read first. The accepted wedding of the other family shows
     * that the reading works.
     */
    #[Test]
    public function aPendingWeddingDoesNotCountAfterTheChildrenWereRead(): void
    {
        $family = "0 @F1@ FAM\n1 HUSB @I1@";
        $tree   = $this->importGedcomTree(
            'marriage-pending-wedding',
            "0 HEAD\n1 CHAR UTF-8\n0 @I1@ INDI\n1 NAME Paul /Test/\n1 FAMS @F1@\n{$family}\n"
            . "0 @F2@ FAM\n1 MARR\n2 DATE 1 JAN 1905\n0 TRLR\n",
        );

        $this->addPendingChange($tree, 'F1', $family, $family . "\n1 MARR\n2 DATE 1 JAN 1900");

        $alone  = new VisibleMarriageRepository($tree);
        $shared = new VisibleMarriageRepository($tree);

        self::assertCount(2, $shared->children());
        self::assertNotNull($shared->children()[0]->wedding, 'precondition: the viewer sees the pending wedding');
        self::assertCount(1, $alone->couples());
        self::assertCount(1, $shared->couples());
    }

    /**
     * Texts of a family and its child, whose visibility checks lead to a malformed
     * family record.
     *
     * @return array<string, array{string, string, bool}> The lines of the child, the lines of the family, whether a visitor looks at the tree
     */
    public static function malformedFamilyProvider(): array
    {
        return [
            'another family of the child'                                     => ["1 DEAT\n2 DATE 1890\n1 FAMC @F1@\n1 FAMC @F9@\n", '', false],
            'a marriage of an undated child of an open family, for a visitor' => [
                "1 FAMC @F1@\n1 FAMS @F9@\n",
                "1 RESN none\n",
                true,
            ],
        ];
    }

    /**
     * A family whose children cannot be read keeps its couple, whether or not the
     * children were read first. The other family shows that the reading works.
     *
     * @param string $child     The lines of the child
     * @param string $family    The lines of the family
     * @param bool   $asVisitor Whether a visitor looks at the tree
     */
    #[Test]
    #[DataProvider('malformedFamilyProvider')]
    public function childrenThatCannotBeReadDoNotTakeOutTheCouple(
        string $child,
        string $family,
        bool $asVisitor,
    ): void {
        $tree = $this->importGedcomTree(
            'marriage-malformed-family-of-a-child',
            "0 HEAD\n1 CHAR UTF-8\n0 @C1@ INDI\n{$child}"
            . "0 @F1@ FAM\n{$family}1 MARR\n2 DATE 1 JAN 1850\n1 CHIL @C1@\n"
            . "0 @F2@ FAM\n1 MARR\n2 DATE 1 JAN 1905\n0 @F9@ FAM\n1 9FOO x\n0 TRLR\n",
        );

        if ($asVisitor) {
            Auth::logout();
        }

        $alone  = new VisibleMarriageRepository($tree);
        $shared = new VisibleMarriageRepository($tree);

        self::assertSame(['F2'], array_column($shared->children(), 'family'));
        self::assertCount(2, $alone->couples());
        self::assertCount(2, $shared->couples());
    }

    /**
     * The marriages are read once. The same instance answers every later request
     * without a query, also for a tree without any marriage.
     */
    #[Test]
    public function theMarriagesAreReadOnce(): void
    {
        foreach (['divorce.ged' => 4, 'empty-tree.ged' => 0] as $fixture => $expected) {
            $marriages = new VisibleMarriageRepository($this->importFixtureTree($fixture));
            $first     = $marriages->all();

            DB::connection()->flushQueryLog();
            DB::connection()->enableQueryLog();

            $second = $marriages->all();
            $marriages->ended();

            $queries = DB::connection()->getQueryLog();
            DB::connection()->disableQueryLog();

            self::assertCount($expected, $first, $fixture);
            self::assertSame($first, $second, $fixture);
            self::assertSame([], $queries, $fixture);
        }
    }
}
