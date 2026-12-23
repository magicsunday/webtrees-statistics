<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Support\Database;

use Fisharebest\Webtrees\Tree;
use MagicSunday\Webtrees\Statistic\Support\Calc\GregorianDate;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;

use function array_filter;

/**
 * Reads the deduplicated lower-bound dates of a fact once per request and hands
 * the same set to every card that needs it. The Life Span and Names tabs ask for
 * the birth set and the death set in many cards, and each read is a grouped
 * query over the whole date table, so a card that asks again would pay for it
 * again on a large tree.
 *
 * The set does not depend on the viewer, because the query applies no privacy
 * filter, so one read serves every consumer of a request. The container creates
 * one instance per request and hands it to every repository that receives it,
 * so the repositories of a request share the sets. The sets stay in memory for
 * the rest of the request.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class DatedEvents
{
    /**
     * The sets read so far, by fact.
     *
     * @var array<string, EventDateSet>
     */
    private array $sets = [];

    /**
     * The year of each individual read so far, by fact.
     *
     * @var array<string, array<string, int>>
     */
    private array $years = [];

    /**
     * @param Tree $tree The tree whose events to read
     */
    public function __construct(
        private readonly Tree $tree,
    ) {
    }

    /**
     * The dated events of a fact, one lower-bound entry per record.
     *
     * @param string $fact The GEDCOM fact tag (`BIRT`, `DEAT`, `MARR`, `DIV`)
     */
    public function forFact(string $fact): EventDateSet
    {
        return $this->sets[$fact] ??= $this->read($fact);
    }

    /**
     * The year of the lower-bound date of each individual for a fact, keyed by
     * individual XREF. An imprecise date counts with its lower bound. A Julian year
     * stays as written and a date of another calendar is converted through
     * {@see GregorianDate::year()}.
     * A year before the common era is kept, see {@see commonEraYears()} for a
     * consumer that has no use for it. A digit-only XREF becomes an integer key, as
     * every PHP array does.
     *
     * @param string $fact The GEDCOM fact tag (`BIRT`, `DEAT`, ...)
     *
     * @return array<string, int>
     */
    public function gregorianYears(string $fact): array
    {
        return $this->years[$fact] ??= $this->convertYears($this->forFact($fact));
    }

    /**
     * The years of {@see gregorianYears()} from the year 1 of the common era on, for
     * a card that shows single calendar years.
     *
     * @param string $fact The GEDCOM fact tag (`BIRT`, `DEAT`, ...)
     *
     * @return array<string, int>
     */
    public function commonEraYears(string $fact): array
    {
        return array_filter(
            $this->gregorianYears($fact),
            static fn (int $year): bool => $year > 0,
        );
    }

    /**
     * Read the set of a fact from the database.
     *
     * @param string $fact The GEDCOM fact tag
     */
    private function read(string $fact): EventDateSet
    {
        $rows = DedupedEventDates::query($this->tree, $fact)
            ->select(['d_gid', 'd_type', 'd_year', 'd_mon', 'd_day', 'd_julianday1'])
            ->cursor();

        $ids        = [];
        $types      = [];
        $years      = [];
        $months     = [];
        $days       = [];
        $julianDays = [];

        foreach ($rows as $row) {
            $ids[]        = RowCast::string($row, 'd_gid');
            $types[]      = RowCast::string($row, 'd_type');
            $years[]      = RowCast::int($row, 'd_year');
            $months[]     = RowCast::int($row, 'd_mon');
            $days[]       = RowCast::int($row, 'd_day');
            $julianDays[] = RowCast::int($row, 'd_julianday1');
        }

        return new EventDateSet($ids, $types, $years, $months, $days, $julianDays);
    }

    /**
     * Convert the dates of a set to years, see {@see gregorianYears()}.
     *
     * @return array<string, int>
     */
    private function convertYears(EventDateSet $set): array
    {
        $years = [];

        foreach ($set->dates() as $date) {
            $years[$date->id] = GregorianDate::year($date->type, $date->year, $date->julianDay);
        }

        return $years;
    }
}
