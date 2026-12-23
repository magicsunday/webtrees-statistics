<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Support\Database;

use MagicSunday\Webtrees\Statistic\Support\Database\EventDate;
use MagicSunday\Webtrees\Statistic\Support\Database\EventDateSet;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function iterator_to_array;

/**
 * Tests the set of event dates.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class EventDateSetTest extends TestCase
{
    /**
     * A set built from single dates hands out the same dates in the same order.
     */
    #[Test]
    public function aSetFromDatesHandsOutTheSameDates(): void
    {
        $dates = [
            new EventDate('F1', '@#DGREGORIAN@', 1830, 3, 10, 2389522),
            new EventDate('F2', '@#DJULIAN@', 1700, 0, 0, 2341983),
        ];

        $set = EventDateSet::fromDates($dates);

        self::assertSame(2, $set->count());
        self::assertEquals($dates, iterator_to_array($set->dates(), false));
    }
}
