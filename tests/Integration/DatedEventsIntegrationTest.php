<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Integration;

use Fisharebest\Webtrees\DB;
use MagicSunday\Webtrees\Statistic\Support\Database\DatedEvents;
use PHPUnit\Framework\Attributes\Test;

use function count;
use function ksort;

/**
 * Integration test of the per-request read of the deduplicated dates, against
 * the fixture of the deduplication test (`deduped-event-dates.ged`). Seven
 * individuals carry a dated birth, one of them a Hebrew date and several a range
 * or a partial date, and one individual carries a dated death.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class DatedEventsIntegrationTest extends AbstractIntegrationTestCase
{
    /**
     * The Gregorian year of each individual's lower-bound date, keyed by XREF. An
     * imprecise range counts with its lower bound (`BET 1850 AND 1855` gives 1850,
     * `BET DEC 1880 AND JAN 1881` gives 1880), and the Hebrew birth `1 TSH 5661`
     * is converted to the Gregorian year 1900 instead of its native 5661. The
     * year-less individual gives nothing, and a fact scopes the result to its own
     * rows.
     */
    #[Test]
    public function gregorianYearsGiveTheLowerBoundYearOfEveryCalendar(): void
    {
        $events = new DatedEvents($this->importFixtureTree('deduped-event-dates.ged'));

        $births = $events->gregorianYears('BIRT');
        ksort($births);

        self::assertSame(
            ['I1' => 1900, 'I2' => 1850, 'I3' => 1870, 'I4' => 1880, 'I5' => 1900, 'I6' => 1910, 'I7' => 1900],
            $births,
        );
        self::assertSame(['I6' => 1980], $events->gregorianYears('DEAT'));
    }

    /**
     * The set of a fact has one entry per individual, with the native columns of
     * its lower-bound row. The precise birth `1 JAN 1900` keeps its month and day,
     * the year-only birth `1870` has neither, and the Hebrew birth keeps its
     * native year and its calendar type.
     */
    #[Test]
    public function theSetKeepsTheNativeColumnsOfTheLowerBoundRow(): void
    {
        $set = (new DatedEvents($this->importFixtureTree('deduped-event-dates.ged')))->forFact('BIRT');

        self::assertSame(7, $set->count());

        $byId = [];

        foreach ($set->dates() as $date) {
            $byId[$date->id] = [$date->year, $date->month, $date->day];
        }

        self::assertSame([1900, 1, 1], $byId['I1'] ?? null);
        self::assertSame([1870, 0, 0], $byId['I3'] ?? null);
        self::assertSame(5661, ($byId['I7'] ?? [])[0] ?? null);
    }

    /**
     * A fact is read from the database once. The second read of the set, the
     * years derived from it and the same fact asked for by another card cost no
     * query, while another fact costs one query of its own.
     */
    #[Test]
    public function aFactIsReadFromTheDatabaseOnlyOnce(): void
    {
        $events = new DatedEvents($this->importFixtureTree('deduped-event-dates.ged'));

        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();

        $first = $events->forFact('BIRT');
        $events->gregorianYears('BIRT');
        $second = $events->forFact('BIRT');
        $events->gregorianYears('BIRT');

        $birthQueries = count(DB::connection()->getQueryLog());

        $events->forFact('DEAT');
        $deathQueries = count(DB::connection()->getQueryLog());

        DB::connection()->disableQueryLog();

        self::assertSame(1, $birthQueries);
        self::assertSame($first, $second);
        self::assertSame(2, $deathQueries);
    }
}
