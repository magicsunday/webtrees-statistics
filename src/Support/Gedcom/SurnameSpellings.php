<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Support\Gedcom;

use Fisharebest\Webtrees\I18N;

use function strcmp;

/**
 * Merges the spellings of a surname the way the surname lists of webtrees do:
 * two spellings are one surname when they agree after the normalisation of the
 * current language, which drops case and most accents.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class SurnameSpellings
{
    /**
     * Prevent instantiation, static-only utility.
     */
    private function __construct()
    {
    }

    /**
     * Normalise a surname the same way as the webtrees surname list.
     *
     * @param string $spelling Recorded surname spelling
     */
    public static function key(string $spelling): string
    {
        return I18N::strtoupper(I18N::language()->normalize($spelling));
    }

    /**
     * The spelling that stands for the surname of each spelling: the most
     * frequent one of its group, and of equally frequent ones the first in byte
     * order.
     *
     * @param array<array-key, int> $counts Spelling => number of occurrences
     *
     * @return array<array-key, string> Spelling => spelling that stands for its surname
     */
    public static function representatives(array $counts): array
    {
        $keys = [];
        $best = [];

        foreach ($counts as $spelling => $count) {
            $spelling        = (string) $spelling;
            $key             = self::key($spelling);
            $keys[$spelling] = $key;

            if (
                !isset($best[$key])
                || ($count > $best[$key][1])
                || (($count === $best[$key][1]) && (strcmp($spelling, $best[$key][0]) < 0))
            ) {
                $best[$key] = [$spelling, $count];
            }
        }

        $representatives = [];

        foreach ($keys as $spelling => $key) {
            $representatives[$spelling] = $best[$key][0] ?? $spelling;
        }

        return $representatives;
    }
}
