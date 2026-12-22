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

use function array_keys;

/**
 * Merges the spellings of a surname the way the surname lists of webtrees do:
 * two spellings are one surname when they agree after the normalisation of the
 * current language, which drops case and most accents.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class SurnameSpellings
{
    /**
     * Use {@see fromCounts()} to create an instance.
     *
     * @param array<array-key, string> $representatives Spelling => spelling that stands for its surname
     */
    private function __construct(
        private array $representatives,
    ) {
    }

    /**
     * Group the counted spellings into surnames.
     *
     * @param array<array-key, int> $counts Spelling => number of occurrences
     */
    public static function fromCounts(array $counts): self
    {
        $groups = [];

        foreach ($counts as $spelling => $count) {
            $groups[self::key((string) $spelling)][$spelling] = $count;
        }

        $representatives = [];

        foreach ($groups as $spellings) {
            $representative = MostFrequentSpelling::of($spellings);

            foreach (array_keys($spellings) as $spelling) {
                $representatives[$spelling] = $representative;
            }
        }

        return new self($representatives);
    }

    /**
     * The spelling that stands for the surname of the given one. A spelling that
     * was not counted stands for itself.
     *
     * @param string $spelling Recorded surname spelling
     */
    public function representative(string $spelling): string
    {
        return $this->representatives[$spelling] ?? $spelling;
    }

    /**
     * Two spellings with the same key are one surname, as in the surname list of
     * webtrees.
     *
     * @param string $spelling Recorded surname spelling
     */
    public static function key(string $spelling): string
    {
        return I18N::strtoupper(I18N::language()->normalize($spelling));
    }
}
