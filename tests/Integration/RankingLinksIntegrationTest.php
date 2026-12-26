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

use function array_map;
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
     * The tabs with a ranking list and the records that their lists link to, for an
     * administrator and for a visitor who does not see living people.
     *
     * @return iterable<string, array{string, bool, list<string>}>
     */
    public static function rankingTabProvider(): iterable
    {
        $people    = ['H Hans Test', 'C Carl Test', 'G Gerd Test'];
        $ancestors = ['H Hans Test', 'C Carl Test'];
        $families  = ['F1 Hans Test + … …', 'F2 Carl Test + … …', 'F1 Hans Test + … …'];

        yield 'the oldest people' => ['life-span', false, [...$people, 'L Lena Test']];
        yield 'the oldest people for a visitor' => ['life-span', true, $people];
        yield 'the most descendants' => ['tree-health', false, $ancestors];
        yield 'the most descendants for a visitor' => ['tree-health', true, $ancestors];
        yield 'the largest families and the most grandchildren' => ['family', false, $families];
        yield 'the largest families and the most grandchildren for a visitor' => ['family', true, $families];
    }

    /**
     * Each name of a ranking list links to the page of its record when the viewer may
     * see the record.
     *
     * @param string       $tab       The tab that shows the list
     * @param bool         $asVisitor Whether a visitor reads the tab instead of an administrator
     * @param list<string> $expected  The linked records with their names in the order of the lists
     */
    #[Test]
    #[DataProvider('rankingTabProvider')]
    public function theNamesLinkToTheirRecords(
        string $tab,
        bool $asVisitor,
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

        if ($asVisitor) {
            $this->actAsVisitorWithLivingHidden($tree);
        }

        preg_match_all(
            '~<a class="wt-stat-record-link" href="[^"]*(?:%2F|/)(?:individual|family)(?:%2F|/)([^%/"]+)[^>]*>([^<]*)</a>~',
            $this->renderStatisticTab($tree, $tab),
            $matches,
        );

        self::assertSame(
            $expected,
            array_map(static fn (string $xref, string $name): string => $xref . ' ' . $name, $matches[1], $matches[2]),
        );
    }
}
