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

use function html_entity_decode;
use function preg_match;
use function preg_match_all;

/**
 * Renders tabs and reads the texts that say what a figure counts.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class FigureBasisViewTest extends AbstractIntegrationTestCase
{
    /**
     * Each list of countries names the records it rests on. A place outside the
     * known countries does not count, and a list without a record has no line.
     *
     * @param string       $deaths   The GEDCOM lines of the deaths
     * @param list<string> $expected The lines below the lists
     */
    #[DataProvider('deathsWithTheirLines')]
    #[Test]
    public function eachListOfCountriesNamesTheRecordsItRestsOn(string $deaths, array $expected): void
    {
        $tree = $this->importGedcomTree(
            'figure-basis',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @I1@ INDI\n1 NAME Anna /Test/\n1 BIRT\n2 PLAC Hamburg, Germany\n1 RESI\n2 PLAC Berlin, Germany\n" . $deaths
            . "0 @I2@ INDI\n1 NAME Bert /Test/\n1 BIRT\n2 PLAC Paris, France\n"
            . "0 @I3@ INDI\n1 NAME Carl /Test/\n1 BIRT\n2 PLAC Nowhere, Atlantis\n"
            . "0 TRLR\n",
        );

        preg_match_all(
            '#<p class="wt-stat-places-basis">([^<]*)</p>#',
            $this->renderStatisticTab($tree, 'places'),
            $lines,
        );

        self::assertSame($expected, $lines[1]);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function deathsWithTheirLines(): iterable
    {
        $births     = 'Based on 2 individuals with a place of birth in a known country';
        $residences = 'Based on 1 recorded residence in a known country';

        yield 'no place of death' => ['', [$births, $residences]];
        yield 'a place of death' => [
            "1 DEAT\n2 PLAC Berlin, Germany\n",
            [$births, $residences, 'Based on 1 individual with a place of death in a known country'],
        ];
    }

    /**
     * The card on the children per family counts the families without children
     * as well, and its line says so.
     */
    #[Test]
    public function theChildrenPerFamilyCountFamiliesWithoutChildren(): void
    {
        $tree = $this->importGedcomTree(
            'families-basis',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @I1@ INDI\n1 NAME Anna /Test/\n1 SEX F\n1 FAMS @F1@\n1 FAMS @F2@\n"
            . "0 @I2@ INDI\n1 NAME Bert /Test/\n1 SEX M\n1 FAMC @F1@\n"
            . "0 @F1@ FAM\n1 WIFE @I1@\n1 CHIL @I2@\n"
            . "0 @F2@ FAM\n1 WIFE @I1@\n"
            . "0 TRLR\n",
        );

        self::assertStringContainsString(
            'Average: 0.5 · 2 families, with or without children',
            $this->renderStatisticTab($tree, 'family'),
        );
    }

    /**
     * The chart on the age at divorce sorts the spouses by their role in the
     * family. The husbands are born first in each couple, so they reach a
     * higher age band than the wives.
     */
    #[Test]
    public function theAgeAtDivorceNamesTheRolesInTheFamily(): void
    {
        $tree = $this->importGedcomTree(
            'divorce-roles',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @I1@ INDI\n1 NAME Alf /Test/\n1 SEX M\n1 BIRT\n2 DATE 1 JAN 1900\n1 FAMS @F1@\n"
            . "0 @I2@ INDI\n1 NAME Anna /Test/\n1 SEX F\n1 BIRT\n2 DATE 1 JAN 1920\n1 FAMS @F1@\n"
            . "0 @F1@ FAM\n1 HUSB @I1@\n1 WIFE @I2@\n1 MARR\n2 DATE 1 JAN 1940\n1 DIV\n2 DATE 1 JAN 1945\n"
            . "0 TRLR\n",
        );
        $html = html_entity_decode($this->renderStatisticTab($tree, 'family'));

        self::assertSame(1, preg_match('#Divorces by age band(?:(?!</section>).)*#su', $html, $card));
        self::assertStringContainsString('"topLabel":"Husbands","bottomLabel":"Wives"', $card[0]);
        self::assertMatchesRegularExpression(
            '#"tooltipLabel":"40[^"]*","tooltipBody":"1 husband".*"tooltipLabel":"20[^"]*","tooltipBody":"1 wife"#su',
            $card[0],
        );
    }

    /**
     * The card on the depth of the tree counts the steps between generations.
     *
     * @param string $fixture The fixture file
     * @param string $unit    The unit next to the number
     */
    #[DataProvider('treesWithTheirDepth')]
    #[Test]
    public function theDepthOfTheTreeCountsSteps(string $fixture, string $unit): void
    {
        self::assertMatchesRegularExpression(
            '#Maximum generation depth(?:(?!</section>).)*?>\s*' . $unit . '\s*<#su',
            $this->renderStatisticTab($this->importFixtureTree($fixture), 'tree-health'),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function treesWithTheirDepth(): iterable
    {
        yield 'one step' => ['tree-health.ged', 'step'];
        yield 'several steps' => ['grandchild-families.ged', 'steps'];
    }

    /**
     * A person is not counted among the generations below, so the grandparents of
     * a tree with three generations have two below them.
     */
    #[Test]
    public function theDepthDistributionCountsTheGenerationsBelow(): void
    {
        $tab = html_entity_decode($this->renderStatisticTab(
            $this->importFixtureTree('grandchild-families.ged'),
            'tree-health',
        ));

        self::assertStringContainsString('"0 generations below"', $tab);
        self::assertStringContainsString('"1 generation below"', $tab);
        self::assertStringContainsString('"2 generations below"', $tab);
        self::assertStringNotContainsString('"3 generations below"', $tab);
    }
}
