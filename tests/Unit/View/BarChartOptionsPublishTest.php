<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Unit\View;

use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\View;
use Fisharebest\Webtrees\Webtrees;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function dirname;
use function html_entity_decode;
use function json_decode;
use function preg_match;
use function view;

use const ENT_QUOTES;
use const JSON_THROW_ON_ERROR;

/**
 * Tests the options that the bar chart partial hands to the BarChart widget of the chart library.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class BarChartOptionsPublishTest extends TestCase
{
    /**
     * The partial renders through the translator and the module's view namespace.
     */
    protected function setUp(): void
    {
        parent::setUp();

        (new Webtrees())->bootstrap();
        I18N::init('en-US', true);
        View::registerNamespace('m', dirname(__DIR__, 3) . '/resources/views/');
    }

    /**
     * Without the option the widget prints a label for every bar, and the labels run into each other in a narrow card.
     */
    #[Test]
    public function theBarChartAsksForLabelsThatDoNotOverlap(): void
    {
        $html = view(
            'm::modules/statistics-chart/widgets/bar-chart',
            [
                'identifier' => 'centuries',
                'data'       => [['label' => '19th cent.', 'value' => 1]],
            ]
        );

        self::assertSame(1, preg_match('/data-options="([^"]*)"/', $html, $match));

        /** @var array{thinCategoryLabels: bool|null} $options */
        $options = json_decode(html_entity_decode($match[1], ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);

        self::assertTrue($options['thinCategoryLabels']);
    }
}
