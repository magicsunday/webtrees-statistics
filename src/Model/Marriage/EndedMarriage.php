<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Model\Marriage;

use MagicSunday\Webtrees\Statistic\Enum\MarriageEndReason;

/**
 * A marriage with a dated wedding and a dated end, as the viewer sees it.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class EndedMarriage
{
    /**
     * @param string            $xref            The XREF of the family
     * @param int               $weddingDay      The Julian day of the wedding
     * @param int               $endDay          The Julian day of the end, always after the wedding
     * @param MarriageEndReason $endReason       How the marriage ended
     * @param bool              $endedBeforeThat Whether the marriage ended on an unknown day before `$endDay`
     */
    public function __construct(
        public string $xref,
        public int $weddingDay,
        public int $endDay,
        public MarriageEndReason $endReason,
        public bool $endedBeforeThat = false,
    ) {
    }
}
