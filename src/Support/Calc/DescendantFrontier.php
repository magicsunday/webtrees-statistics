<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Support\Calc;

use SplHeap;

use function is_array;
use function is_int;
use function is_string;
use function strcmp;

/**
 * The candidates of {@see DescendantRanking} as a heap. The entry with the most
 * descendants comes out first, and of two entries with the same count the one
 * with the smaller XREF in byte order.
 *
 * @extends SplHeap<array{int, string}>
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class DescendantFrontier extends SplHeap
{
    /**
     * Orders two entries `[descendant count, XREF]`. The heap hands out the
     * largest entry first, so the smaller XREF counts as the larger entry.
     */
    protected function compare(mixed $value1, mixed $value2): int
    {
        if (
            !is_array($value1)
            || !is_array($value2)
        ) {
            return 0;
        }

        $leftCount  = $value1[0] ?? null;
        $leftXref   = $value1[1] ?? null;
        $rightCount = $value2[0] ?? null;
        $rightXref  = $value2[1] ?? null;

        if (
            !is_int($leftCount)
            || !is_string($leftXref)
            || !is_int($rightCount)
            || !is_string($rightXref)
        ) {
            return 0;
        }

        $byCount = $leftCount <=> $rightCount;

        if ($byCount !== 0) {
            return $byCount;
        }

        return strcmp($rightXref, $leftXref);
    }
}
