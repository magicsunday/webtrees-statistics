<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Support\Database;

use Generator;

use function count;

/**
 * The deduplicated lower-bound dates of one fact, one entry per record (an
 * individual, or a family for a marriage or divorce), kept as parallel lists so
 * a large tree holds a few integers per record and no object. The entry at one
 * position of every list belongs to the same record. The columns are those that
 * {@see DedupedEventDates::query()} exposes, the month and day are 0 when the
 * date carries none. The year, month and day are stored values that only
 * {@see \MagicSunday\Webtrees\Statistic\Support\Calc\GregorianDate} interprets,
 * because without a Gregorian date they need not belong to the calendar of the
 * type.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class EventDateSet
{
    /**
     * @param list<string> $ids        Record XREFs, individuals or families
     * @param list<string> $types      Calendar type of each date (`@#DGREGORIAN@` and the like)
     * @param list<int>    $years      Stored year of each date
     * @param list<int>    $months     Stored month of each date, 0 when it has none
     * @param list<int>    $days       Stored day of each date, 0 when it has none
     * @param list<int>    $julianDays Lower-bound julian day of each date
     */
    public function __construct(
        public array $ids,
        public array $types,
        public array $years,
        public array $months,
        public array $days,
        public array $julianDays,
    ) {
    }

    /**
     * Collect single dates into a set.
     *
     * @param iterable<EventDate> $dates The dates, one per record
     *
     * @return self The set
     */
    public static function fromDates(iterable $dates): self
    {
        $ids        = [];
        $types      = [];
        $years      = [];
        $months     = [];
        $days       = [];
        $julianDays = [];

        foreach ($dates as $date) {
            $ids[]        = $date->id;
            $types[]      = $date->type;
            $years[]      = $date->year;
            $months[]     = $date->month;
            $days[]       = $date->day;
            $julianDays[] = $date->julianDay;
        }

        return new self($ids, $types, $years, $months, $days, $julianDays);
    }

    /**
     * The dates one after the other, as a short-lived object each, so the lists
     * stay the only thing that a large tree keeps in memory.
     *
     * @return Generator<int, EventDate>
     */
    public function dates(): Generator
    {
        foreach ($this->ids as $position => $id) {
            yield new EventDate(
                $id,
                $this->types[$position] ?? '',
                $this->years[$position] ?? 0,
                $this->months[$position] ?? 0,
                $this->days[$position] ?? 0,
                $this->julianDays[$position] ?? 0,
            );
        }
    }

    /**
     * The number of records with a dated event of the fact.
     */
    public function count(): int
    {
        return count($this->ids);
    }
}
