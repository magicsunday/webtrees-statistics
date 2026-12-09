<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Support\Gedcom;

use MagicSunday\Webtrees\Statistic\Support\Gedcom\GivenNameKeys;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\GivenNameNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The keyed tokens of a raw given-name value are exactly the tokens of
 * {@see GivenNameNormalizer::tokens()} paired with their fold keys, for names
 * with diacritics, special letters, compound names, noise segments, the
 * unknown-name placeholder and invalid UTF-8, and a repeated value returns the
 * same result.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class GivenNameKeysTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string}>
     */
    public static function rawValues(): iterable
    {
        yield 'diacritic' => ['José'];
        yield 'special letter' => ['Łukasz'];
        yield 'compound name' => ['Anna Maria'];
        yield 'umlaut and particle' => ['Jürgen von'];
        yield 'apostrophe' => ["O'Brien"];
        yield 'regnal noise' => ['William II (King)'];
        yield 'ordinal and initial' => ['Henry 4th J'];
        yield 'unknown name placeholder' => ['@P.N.'];
        yield 'empty' => [''];
        yield 'blank' => ['   '];
        yield 'invalid utf-8' => ["Ren\xC3\x28e Anna"];
        yield 'decomposed accent' => ["Jose\u{0301} Maria"];
        yield 'non latin' => ['Иван Петрович'];
    }

    #[Test]
    #[DataProvider('rawValues')]
    public function theKeyedTokensEqualTheTokensWithTheirFoldKeys(string $givn): void
    {
        $expected = [];

        foreach (GivenNameNormalizer::tokens($givn) as $token) {
            $expected[] = ['token' => $token, 'key' => GivenNameNormalizer::foldKey($token)];
        }

        $keys = new GivenNameKeys();

        self::assertSame($expected, $keys->keyed($givn));
    }

    #[Test]
    #[DataProvider('rawValues')]
    public function aRepeatedValueGivesTheSameKeyedTokens(string $givn): void
    {
        $keys = new GivenNameKeys();

        $first  = $keys->keyed($givn);
        $second = $keys->keyed($givn);

        self::assertSame($first, $second);
    }

    #[Test]
    public function variantsOfOneNameShareTheirFoldKeyAndKeepTheirSpelling(): void
    {
        $keys = new GivenNameKeys();

        $jose  = $keys->keyed('José');
        $plain = $keys->keyed('Jose');

        self::assertSame([['token' => 'José', 'key' => 'jose']], $jose);
        self::assertSame([['token' => 'Jose', 'key' => 'jose']], $plain);
    }
}
