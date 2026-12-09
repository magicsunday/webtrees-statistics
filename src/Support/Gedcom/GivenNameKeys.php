<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Support\Gedcom;

/**
 * Hands out the display tokens of a raw `n_givn` value together with their fold
 * keys and remembers the result per distinct raw value. A tree repeats a small
 * set of given names over many rows, and the split and the ICU fold of
 * {@see GivenNameNormalizer} cost far more than the lookup, so a card that walks
 * every name row pays for each distinct value once.
 *
 * The memo lives in the instance, so it ends with the object that owns it, and
 * it grows with the number of distinct raw values and distinct tokens that the
 * owner has seen.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class GivenNameKeys
{
    /**
     * The keyed tokens of every raw value seen so far, by raw value.
     *
     * @var array<string, list<array{token: string, key: string}>>
     */
    private array $keyedByRawValue = [];

    /**
     * The fold key of every token seen so far, by token.
     *
     * @var array<string, string>
     */
    private array $keyByToken = [];

    /**
     * The display tokens of a raw `n_givn` value in source order, each with its
     * case- and diacritics-folded grouping key. The result is the one of
     * {@see GivenNameNormalizer::tokens()} and {@see GivenNameNormalizer::foldKey()}.
     *
     * @param string $givn The raw `n_givn` column value
     *
     * @return list<array{token: string, key: string}>
     */
    public function keyed(string $givn): array
    {
        if (isset($this->keyedByRawValue[$givn])) {
            return $this->keyedByRawValue[$givn];
        }

        $keyed = [];

        foreach (GivenNameNormalizer::tokens($givn) as $token) {
            $keyed[] = [
                'token' => $token,
                'key'   => $this->keyByToken[$token] ??= GivenNameNormalizer::foldKey($token),
            ];
        }

        return $this->keyedByRawValue[$givn] = $keyed;
    }
}
