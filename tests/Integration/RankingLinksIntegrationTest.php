<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

use function date;
use function preg_match_all;

/**
 * Checks that the names in the ranking lists lead to the pages of the records.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class RankingLinksIntegrationTest extends AbstractIntegrationTestCase
{
    /**
     * The tabs with a ranking list and the records that their lists name.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function rankingTabProvider(): iterable
    {
        yield 'the oldest people' => ['life-span', ['H', 'C', 'G', 'L']];
        yield 'the most descendants' => ['tree-health', ['H', 'C']];
        yield 'the largest families and the most grandchildren' => ['family', ['F1', 'F2', 'F1']];
    }

    /**
     * Each name of a ranking list links to the page of its record.
     *
     * @param string       $tab      The tab that shows the list
     * @param list<string> $expected The linked records in the order of the lists
     */
    #[Test]
    #[DataProvider('rankingTabProvider')]
    public function theNamesLinkToTheirRecords(
        string $tab,
        array $expected,
    ): void {
        $tree = $this->importGedcomTree(
            'ranking-links',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @H@ INDI\n1 NAME Hans /Test/\n1 SEX M\n1 BIRT\n2 DATE 1 MAR 1800\n1 DEAT\n2 DATE 1 MAR 1890\n1 FAMS @F1@\n"
            . "0 @C@ INDI\n1 NAME Carl /Test/\n1 SEX M\n1 BIRT\n2 DATE 1 MAR 1830\n1 DEAT\n2 DATE 1 MAR 1900\n1 FAMC @F1@\n1 FAMS @F2@\n"
            . "0 @G@ INDI\n1 NAME Gerd /Test/\n1 SEX M\n1 BIRT\n2 DATE 1 MAR 1860\n1 DEAT\n2 DATE 1 MAR 1910\n1 FAMC @F2@\n"
            . "0 @L@ INDI\n1 NAME Lena /Test/\n1 SEX F\n1 BIRT\n2 DATE 1 MAR " . ((int) date('Y') - 50) . "\n"
            . "0 @F1@ FAM\n1 HUSB @H@\n1 CHIL @C@\n"
            . "0 @F2@ FAM\n1 HUSB @C@\n1 CHIL @G@\n"
            . "0 TRLR\n",
        );

        preg_match_all(
            '~<a class="wt-stat-record-link" href="[^"]*(?:%2F|/)(?:individual|family)(?:%2F|/)([^%/"]+)~',
            $this->renderStatisticTab($tree, $tab),
            $matches,
        );

        self::assertSame($expected, $matches[1]);
    }
}
