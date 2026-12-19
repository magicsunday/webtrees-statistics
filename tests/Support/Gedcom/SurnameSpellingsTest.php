<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Support\Gedcom;

use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Webtrees;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\SurnameSpellings;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Pins the selected display spelling for merged surnames in the English locale.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class SurnameSpellingsTest extends TestCase
{
    /**
     * Boot the host and pin the locale that defines which spellings are equal.
     */
    protected function setUp(): void
    {
        parent::setUp();

        (new Webtrees())->bootstrap();
        I18N::init('en-US', true);
    }

    /**
     * The first spelling in byte order wins a tie even when it is visited last.
     */
    #[Test]
    public function equalCountsPreferTheFirstSpellingInByteOrder(): void
    {
        self::assertSame(
            ['smith' => 'SMITH', 'Smith' => 'SMITH', 'SMITH' => 'SMITH'],
            SurnameSpellings::representatives(['smith' => 3, 'Smith' => 3, 'SMITH' => 3]),
        );
    }

    /**
     * PHP coerces a digit-only spelling key to int, but the display spelling
     * stays a string and a spelling with leading zeros remains distinct.
     */
    #[Test]
    public function numericSpellingsKeepStringValues(): void
    {
        self::assertSame(
            [123 => '123', '00123' => '00123'],
            SurnameSpellings::representatives([123 => 2, '00123' => 1]),
        );
    }
}
