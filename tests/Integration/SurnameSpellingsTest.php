<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Integration;

use MagicSunday\Webtrees\Statistic\Support\Gedcom\SurnameSpellings;
use PHPUnit\Framework\Attributes\Test;

/**
 * Tests for {@see SurnameSpellings} in the English (en-US) locale of the test
 * base class, whose normalisation decides which spellings are one surname.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class SurnameSpellingsTest extends AbstractIntegrationTestCase
{
    /**
     * Every spelling of a surname is replaced by the most frequent one, whatever
     * the order in which the spellings are counted.
     */
    #[Test]
    public function theMostFrequentSpellingStandsForTheSurname(): void
    {
        $spellings = SurnameSpellings::fromCounts(['MULLER' => 1, 'Müller' => 3, 'Muller' => 2, 'Smith' => 1]);

        self::assertSame('Müller', $spellings->representative('MULLER'));
        self::assertSame('Müller', $spellings->representative('Müller'));
        self::assertSame('Müller', $spellings->representative('Muller'));
        self::assertSame('Smith', $spellings->representative('Smith'));
    }

    /**
     * The first spelling in byte order wins a tie even when it is visited last.
     */
    #[Test]
    public function equalCountsPreferTheFirstSpellingInByteOrder(): void
    {
        self::assertSame('SMITH', SurnameSpellings::mostFrequent(['smith' => 3, 'Smith' => 3, 'SMITH' => 3]));
    }

    /**
     * PHP turns a digit-only spelling into an int key. The shown spelling stays a
     * string, and a spelling with leading zeros stays a surname of its own.
     */
    #[Test]
    public function numericSpellingsKeepStringValues(): void
    {
        $spellings = SurnameSpellings::fromCounts([123 => 2, '00123' => 1]);

        self::assertSame('123', $spellings->representative('123'));
        self::assertSame('00123', $spellings->representative('00123'));
    }

    /**
     * A spelling that was not counted has no surname to join and stands for
     * itself.
     */
    #[Test]
    public function anUncountedSpellingStandsForItself(): void
    {
        self::assertSame('SMITH', SurnameSpellings::fromCounts(['Smith' => 1])->representative('SMITH'));
    }
}
