<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Model\Marriage;

/**
 * A family with a dated marriage, as the viewer sees it.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class VisibleMarriage
{
    /**
     * @param int                $year     The year of the wedding, a Julian one as written
     * @param bool               $divorced Whether the viewer sees a divorce that can follow a visible wedding
     * @param EndedMarriage|null $ended    The days of the marriage, or null when its end is unknown
     */
    public function __construct(
        public int $year,
        public bool $divorced,
        public ?EndedMarriage $ended,
    ) {
    }
}
