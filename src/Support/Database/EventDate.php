<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Support\Database;

/**
 * One lower-bound date of a record, as {@see EventDateSet::dates()} hands
 * it out. The month and day are 0 when the date carries none, and the year and
 * the julian day are the native values of the calendar that the type names.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class EventDate
{
    /**
     * @param string $id        Record XREF, an individual or a family
     * @param string $type      Calendar type of the date (`@#DGREGORIAN@` and the like)
     * @param int    $year      Native year
     * @param int    $month     Native month, 0 when the date has none
     * @param int    $day       Native day, 0 when the date has none
     * @param int    $julianDay Lower-bound julian day
     */
    public function __construct(
        public string $id,
        public string $type,
        public int $year,
        public int $month,
        public int $day,
        public int $julianDay,
    ) {
    }
}
