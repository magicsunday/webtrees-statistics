<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\View;

use Fisharebest\Webtrees\View;
use Fisharebest\Webtrees\Webtrees;
use MagicSunday\Webtrees\Statistic\View\Component;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function realpath;

/**
 * Renders the `scalar` partial with a number and a scale.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class ScalarViewTest extends TestCase
{
    /**
     * Boot the webtrees runtime, so the partial's helpers resolve.
     */
    protected function setUp(): void
    {
        parent::setUp();

        (new Webtrees())->bootstrap();
        View::registerNamespace('m', realpath(__DIR__ . '/../../resources/views/') . '/');
    }

    /**
     * The marker of the scale repeats the formatted number of the readout, here
     * with a decimal comma. Its position is a CSS value and keeps the point.
     */
    #[Test]
    public function theMarkerShowsTheNumberOfTheReadout(): void
    {
        $html = Component::scalar('m')
            ->with('value', '31,7')
            ->with('caption', 'Caption')
            ->with(
                'scale',
                [
                    'label'   => 'Typical range',
                    'min'     => 20.0,
                    'max'     => 40.0,
                    'current' => 31.7,
                    'ticks'   => ['20', '40'],
                ],
            )
            ->render();

        self::assertStringContainsString('<span class="wt-stat-scale-marker-num">31,7</span>', $html);
        self::assertStringContainsString('style="left: 58.5%;"', $html);
    }
}
