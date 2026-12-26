<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\View;

use MagicSunday\Webtrees\Statistic\View\RecordLink;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Checks the markup of a ranked name with and without a page to link to.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class RecordLinkTest extends TestCase
{
    /**
     * A label with a page becomes a link, and both parts are escaped.
     */
    #[Test]
    public function aPageMakesTheLabelALink(): void
    {
        self::assertSame(
            '<a class="wt-stat-record-link" href="/?a=1&amp;b=%22&quot;">A &lt;b&gt; &amp; B</a>',
            RecordLink::render('A <b> & B', '/?a=1&b=%22"'),
        );
    }

    /**
     * A label without a page stays escaped text.
     */
    #[Test]
    public function aLabelWithoutAPageStaysText(): void
    {
        self::assertSame('A &lt;b&gt; &amp; B', RecordLink::render('A <b> & B', ''));
    }
}
