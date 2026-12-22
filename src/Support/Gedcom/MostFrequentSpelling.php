<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Support\Gedcom;

use function strcmp;

/**
 * Picks the spelling that is shown for a group of spellings of one name.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class MostFrequentSpelling
{
    /**
     * Prevent instantiation, this is a static-only utility.
     */
    private function __construct()
    {
    }

    /**
     * The most frequent spelling, and of equally frequent ones the first in byte
     * order, so the choice does not depend on the order in which the database
     * returns the names.
     *
     * @param array<array-key, int> $counts Spelling => number of occurrences, a digit-only spelling is an int key
     *
     * @return string The spelling, empty for an empty group
     */
    public static function of(array $counts): string
    {
        $best      = '';
        $bestCount = 0;

        foreach ($counts as $spelling => $count) {
            $spelling = (string) $spelling;

            if (
                ($count > $bestCount)
                || (($count === $bestCount) && (strcmp($spelling, $best) < 0))
            ) {
                $best      = $spelling;
                $bestCount = $count;
            }
        }

        return $best;
    }
}
