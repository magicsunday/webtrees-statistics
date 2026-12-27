<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

use function html_entity_decode;

/**
 * Pins the tooltip labels of the cumulative population chart on the overview tab.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class OverviewRunningTotalViewTest extends AbstractIntegrationTestCase
{
    /**
     * The last point can stand for fewer decades than the others. It names the last decade with data.
     */
    #[Test]
    public function theLastPointNamesNoDecadeAfterTheData(): void
    {
        $tree = $this->importGedcomTree(
            'overview-last-group',
            "0 HEAD\n1 CHAR UTF-8\n"
                . "0 @I1@ INDI\n1 BIRT\n2 DATE 1000\n"
                . "0 @I2@ INDI\n1 BIRT\n2 DATE 1900\n"
                . "0 TRLR\n",
        );

        $tab = html_entity_decode($this->renderStatisticTab($tree, 'overview'));

        self::assertStringContainsString('"Up to the end of the 1900s"', $tab);
        self::assertStringNotContainsString('Up to the end of the 1910s', $tab);
    }

    /**
     * A point names its decade, and a point that stands for several decades names
     * the last one of them.
     *
     * @param int    $firstYear The year of the earliest birth
     * @param int    $lastYear  The year of the latest birth
     * @param string $label     The tooltip label that the chart holds
     * @param string $absent    The label of the other form
     */
    #[Test]
    #[TestWith([1660, 1690, 'Up to the 1660s', 'Up to the end of'], 'a point per decade')]
    #[TestWith([1000, 1900, 'Up to the end of the 1010s', 'Up to the 1'], 'a point per group of decades')]
    public function theTooltipNamesTheLastDecadeOfAPoint(
        int $firstYear,
        int $lastYear,
        string $label,
        string $absent,
    ): void {
        $tree = $this->importGedcomTree(
            'overview-running-total',
            "0 HEAD\n1 CHAR UTF-8\n"
                . "0 @I1@ INDI\n1 BIRT\n2 DATE {$firstYear}\n"
                . "0 @I2@ INDI\n1 BIRT\n2 DATE {$lastYear}\n"
                . "0 TRLR\n",
        );

        $tab = html_entity_decode($this->renderStatisticTab($tree, 'overview'));

        // The quotes make sure that nothing follows the decade, such as a second ending.
        self::assertStringContainsString('"' . $label . '"', $tab);
        self::assertStringNotContainsString($absent, $tab);
    }
}
