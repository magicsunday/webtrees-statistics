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

/**
 * Renders the life span tab and reads the info texts of the two heatmaps by
 * period and month, which name the period width of their own card.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class LifeSpanHeatmapInfoViewTest extends AbstractIntegrationTestCase
{
    /**
     * The births of event-heatmap-wide.ged span five centuries, so their heatmap
     * widens to 50-year periods and its info text says so. The tree records no
     * death, so the deaths heatmap is empty and its info text names no width.
     */
    #[Test]
    public function eachHeatmapInfoTextNamesThePeriodWidthOfItsOwnCard(): void
    {
        $html = $this->renderStatisticTab($this->importFixtureTree('event-heatmap-wide.ged'), 'life-span');

        self::assertMatchesRegularExpression(
            '#Births by period × month(?:(?!</section>).)*?each period spans 50 years\.#su',
            $html,
        );
        self::assertStringContainsString('Deaths by period × month', $html);
        self::assertDoesNotMatchRegularExpression(
            '#Deaths by period × month(?:(?!</section>).)*?each period spans#su',
            $html,
        );
    }

    /**
     * The deaths of event-heatmap.ged lie within one century, so the deaths
     * heatmap keeps the base period and its info text names that width.
     */
    #[Test]
    public function theDeathsHeatmapInfoTextNamesItsPeriodWidth(): void
    {
        $html = $this->renderStatisticTab($this->importFixtureTree('event-heatmap.ged'), 'life-span');

        self::assertMatchesRegularExpression(
            '#Deaths by period × month(?:(?!</section>).)*?each period spans 25 years\.#su',
            $html,
        );
    }
}
