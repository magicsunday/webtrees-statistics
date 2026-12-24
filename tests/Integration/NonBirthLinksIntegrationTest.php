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
use MagicSunday\Webtrees\Statistic\Support\Database\NonBirthLinks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

use function array_column;
use function array_filter;
use function preg_match;

/**
 * Tests for {@see NonBirthLinks} on imported records.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class NonBirthLinksIntegrationTest extends AbstractIntegrationTestCase
{
    /**
     * The level-1 facts of a child and the families whose link does not count.
     *
     * @return array<string, array{0: string, 1: array<string, array<int|string, true>>}>
     */
    public static function links(): array
    {
        $excluded = ['I1' => ['F1' => true]];

        return [
            'no detail'                             => ["1 FAMC @F1@\n", []],
            'birth'                                 => ["1 FAMC @F1@\n2 PEDI BIRTH\n", []],
            'adopted'                               => ["1 FAMC @F1@\n2 PEDI adopted\n", $excluded],
            'foster in upper case'                  => ["1 FAMC @F1@\n2 PEDI FOSTER\n", $excluded],
            'disproven birth link'                  => ["1 FAMC @F1@\n2 PEDI BIRTH\n2 STAT DISPROVEN\n", $excluded],
            'disproven in lower case'               => ["1 FAMC @F1@\n2 STAT disproven\n", $excluded],
            'challenged'                            => ["1 FAMC @F1@\n2 STAT challenged\n", []],
            'longer status'                         => ["1 FAMC @F1@\n2 STAT DISPROVENSOMETHING\n", []],
            'status of a note'                      => ["1 FAMC @F1@\n2 PEDI birth\n2 NOTE Refuted\n3 STAT DISPROVEN\n", []],
            'status of another fact'                => ["1 FAMC @F1@\n1 BIRT\n2 STAT DISPROVEN\n", []],
            'other family keeps its birth link'     => ["1 FAMC @F1@\n2 STAT DISPROVEN\n1 FAMC @F10@\n2 STAT PROVEN\n", $excluded],
            'same family adopted and by birth'      => ["1 FAMC @F1@\n2 PEDI adopted\n1 FAMC @F1@\n2 PEDI birth\n", []],
            'same family by birth and disproven'    => ["1 FAMC @F1@\n1 FAMC @F1@\n2 STAT DISPROVEN\n", []],
            'family below an adoption event'        => ["1 FAMC @F10@\n1 ADOP\n2 FAMC @F1@\n3 ADOP BOTH\n", $excluded],
            'family below a birth event'            => ["1 BIRT\n2 FAMC @F1@\n", []],
            'birth event beside an adoption'        => ["1 BIRT\n2 FAMC @F1@\n1 ADOP\n2 FAMC @F10@\n", ['I1' => ['F10' => true]]],
            'family below a christening'            => ["1 CHR\n2 FAMC @F1@\n", $excluded],
            'adoption event names the birth family' => ["1 ADOP\n2 FAMC @F1@\n1 FAMC @F1@\n", []],
            'event names the birth family'          => ["1 BIRT\n2 FAMC @F1@\n1 FAMC @F1@\n", []],
            'birth and adoption, spelled apart'     => ["1 FAMC @F1@\n1 FAMC @f1@\n2 PEDI adopted\n", []],
            'birth and event, spelled apart'        => ["1 FAMC @F1@\n1 ADOP\n2 FAMC @f1@\n", []],
            'family with a digit-only XREF'         => ["1 FAMC @77@\n2 PEDI adopted\n", ['I1' => [77 => true]]],
            'same family adopted and fostered'      => ["1 FAMC @F1@\n2 PEDI adopted\n1 FAMC @F1@\n2 PEDI foster\n", $excluded],
        ];
    }

    /**
     * A link counts as no birth link when it states another pedigree than birth or
     * a disproven status. So does a family that is named by an event other than the
     * birth alone. Each statement concerns only the family it names.
     *
     * @param string                                 $facts    The level-1 facts of the child
     * @param array<string, array<int|string, true>> $expected The links that do not count
     */
    #[Test]
    #[DataProvider('links')]
    public function onlyLinksWithoutABirthFamilyAreReported(string $facts, array $expected): void
    {
        $tree = $this->importGedcomTree(
            'non-birth-links',
            "0 HEAD\n1 CHAR UTF-8\n0 @I1@ INDI\n1 NAME Test /Child/\n" . $facts
            . "0 @F1@ FAM\n1 CHIL @I1@\n0 @F10@ FAM\n1 CHIL @I1@\n0 @77@ FAM\n1 CHIL @I1@\n0 TRLR\n",
        );

        self::assertSame($expected, (new NonBirthLinks($tree))->links());
    }

    /**
     * Statements about the link of the child to F1 that only a manager may see.
     *
     * @return array<string, array{0: string}>
     */
    public static function hiddenStatements(): array
    {
        return [
            'restricted link'   => ["1 DEAT Y\n1 FAMC @F1@\n2 PEDI adopted\n2 RESN confidential\n"],
            'restricted event'  => ["1 DEAT Y\n1 ADOP\n2 FAMC @F1@\n2 RESN confidential\n"],
            'restricted record' => ["1 DEAT Y\n1 RESN confidential\n1 FAMC @F1@\n2 PEDI adopted\n"],
        ];
    }

    /**
     * A statement that webtrees hides from the visitor changes no count, because
     * the number would give it away. The administrator sees it, so it counts.
     *
     * @param string $facts The level-1 facts of the child
     */
    #[Test]
    #[DataProvider('hiddenStatements')]
    public function aHiddenStatementIsReportedOnlyToAViewerWhoMaySeeIt(string $facts): void
    {
        $tree = $this->importGedcomTree(
            'non-birth-links-hidden',
            "0 HEAD\n1 CHAR UTF-8\n0 @I1@ INDI\n1 NAME Test /Child/\n" . $facts . "0 @F1@ FAM\n1 CHIL @I1@\n0 TRLR\n",
        );

        self::assertSame(['I1' => ['F1' => true]], (new NonBirthLinks($tree))->links());

        Auth::logout();

        self::assertSame([], (new NonBirthLinks($tree))->links());
    }

    /**
     * One visible statement about a family is enough, whatever stands before it.
     */
    #[Test]
    public function aVisibleStatementCountsBesideAHiddenOne(): void
    {
        $tree = $this->importGedcomTree(
            'non-birth-links-two-statements',
            "0 HEAD\n1 CHAR UTF-8\n0 @I1@ INDI\n1 NAME Test /Child/\n1 DEAT Y\n1 FAMC @F1@\n2 PEDI adopted\n2 RESN confidential\n"
            . "1 FAMC @F1@\n2 PEDI foster\n0 @F1@ FAM\n1 CHIL @I1@\n0 TRLR\n",
        );

        Auth::logout();

        self::assertSame(['I1' => ['F1' => true]], (new NonBirthLinks($tree))->links());
    }

    /**
     * A birth link that webtrees hides from the visitor does not outweigh an
     * adoption the visitor sees. The administrator sees both, so the birth counts.
     */
    #[Test]
    public function aHiddenBirthLinkDoesNotOutweighAVisibleAdoption(): void
    {
        $tree = $this->importGedcomTree(
            'non-birth-links-hidden-birth',
            "0 HEAD\n1 CHAR UTF-8\n0 @I1@ INDI\n1 NAME Test /Child/\n1 DEAT Y\n1 FAMC @F1@\n2 PEDI adopted\n"
            . "1 FAMC @F1@\n2 PEDI birth\n2 RESN confidential\n0 @F1@ FAM\n1 CHIL @I1@\n0 TRLR\n",
        );

        self::assertSame([], (new NonBirthLinks($tree))->links());

        Auth::logout();

        self::assertSame(['I1' => ['F1' => true]], (new NonBirthLinks($tree))->links());
    }

    /**
     * A statement about a family that the visitor may not see counts only when
     * the tree shows private relationships, as on the page of the child.
     */
    #[Test]
    public function aStatementAboutAHiddenFamilyFollowsTheTreePreference(): void
    {
        $tree = $this->importGedcomTree(
            'non-birth-links-hidden-family',
            "0 HEAD\n1 CHAR UTF-8\n0 @I1@ INDI\n1 NAME Test /Child/\n1 DEAT Y\n1 FAMC @F1@\n2 PEDI adopted\n"
            . "0 @F1@ FAM\n1 RESN confidential\n1 CHIL @I1@\n0 TRLR\n",
        );

        $excluded = ['I1' => ['F1' => true]];

        $tree->setPreference('SHOW_PRIVATE_RELATIONSHIPS', '0');

        self::assertSame($excluded, (new NonBirthLinks($tree))->links());

        Auth::logout();

        self::assertSame([], (new NonBirthLinks($tree))->links());

        $tree->setPreference('SHOW_PRIVATE_RELATIONSHIPS', '1');

        self::assertSame($excluded, (new NonBirthLinks($tree))->links());
    }

    /**
     * A record whose first line below the header has the wrong level is read as
     * the host reads it, which ignores that line.
     */
    #[Test]
    public function aFamilyBelowTheHeaderLineIsIgnored(): void
    {
        $tree = $this->importGedcomTree(
            'non-birth-links-header',
            "0 HEAD\n1 CHAR UTF-8\n0 @I1@ INDI\n2 FAMC @F1@\n1 NAME Test /Child/\n1 FAMC @F1@\n0 @F1@ FAM\n1 CHIL @I1@\n0 TRLR\n",
        );

        self::assertSame([], (new NonBirthLinks($tree))->links());
    }

    /**
     * Every card of a request asks the same instance, so only the first question
     * reads the database.
     */
    #[Test]
    public function theRecordsAreReadOnce(): void
    {
        $links = new NonBirthLinks(
            $this->importGedcomTree(
                'non-birth-links-once',
                "0 HEAD\n1 CHAR UTF-8\n0 @I1@ INDI\n1 NAME Test /Child/\n1 FAMC @F1@\n2 PEDI adopted\n0 @F1@ FAM\n1 CHIL @I1@\n0 TRLR\n",
            ),
        );

        self::assertTrue($links->contains('I1', 'F1'));

        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            self::assertTrue($links->contains('I1', 'F1'));
            self::assertFalse($links->contains('I1', 'F2'));
            self::assertFalse($links->contains('I2', 'F1'));
            self::assertSame([], $connection->getQueryLog());
        } finally {
            $connection->disableQueryLog();
        }
    }

    /**
     * An event that names the birth family excludes nothing, so it must not load
     * the records of the child, the family and the members of each such child. The
     * child has no recorded death and private relationships are hidden, so a
     * check of the record or of the family would cost a query.
     */
    #[Test]
    public function anEventThatNamesTheBirthFamilyLoadsNoRecord(): void
    {
        $tree = $this->importGedcomTree(
            'non-birth-links-sealing',
            "0 HEAD\n1 CHAR UTF-8\n0 @I1@ INDI\n1 NAME Test /Child/\n1 SLGC\n2 FAMC @F1@\n1 FAMC @F1@\n"
            . "0 @I2@ INDI\n1 NAME Test /Parent/\n1 DEAT Y\n1 FAMS @F1@\n0 @F1@ FAM\n1 HUSB @I2@\n1 CHIL @I1@\n0 TRLR\n",
        );

        $tree->setPreference('SHOW_PRIVATE_RELATIONSHIPS', '0');
        Auth::logout();
        Registry::cache(new CacheFactory());

        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            self::assertSame([], (new NonBirthLinks($tree))->links());

            $recordQueries = array_filter(
                array_column($connection->getQueryLog(), 'query'),
                static fn (string $query): bool => preg_match('/from ["`]\w*(individuals|families|link)["`]/', $query) === 1,
            );

            self::assertCount(1, $recordQueries, 'only the scan of the child records runs');
        } finally {
            $connection->disableQueryLog();
        }
    }
}
