<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Support\Gedcom;

use MagicSunday\Webtrees\Statistic\Support\Gedcom\MostFrequentSpelling;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Tests for {@see MostFrequentSpelling}.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class MostFrequentSpellingTest extends TestCase
{
    /**
     * The shown spelling does not depend on the order in which the spellings are
     * counted, and it is a string for a digit-only spelling too.
     *
     * @param array<array-key, int> $counts   Spelling => number of occurrences
     * @param string                $expected The spelling to show
     */
    #[Test]
    #[DataProvider('countedSpellings')]
    public function theMostFrequentSpellingIsShown(array $counts, string $expected): void
    {
        self::assertSame($expected, MostFrequentSpelling::of($counts));
    }

    /**
     * Groups of counted spellings with the spelling to show.
     *
     * @return iterable<string, array{array<array-key, int>, string}> The counts and the expected spelling
     */
    public static function countedSpellings(): iterable
    {
        yield 'most frequent counted last' => [['Jose' => 1, 'José' => 2], 'José'];
        yield 'most frequent counted first' => [['José' => 2, 'Jose' => 1], 'José'];
        yield 'tie, first in byte order counted last' => [['smith' => 3, 'Smith' => 3, 'SMITH' => 3], 'SMITH'];
        yield 'tie, first in byte order counted first' => [['Anna' => 2, 'anna' => 2], 'Anna'];
        yield 'digit-only spelling' => [['2001' => 3], '2001'];
        yield 'no spelling' => [[], ''];
    }
}
