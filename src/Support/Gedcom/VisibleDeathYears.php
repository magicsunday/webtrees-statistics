<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Support\Gedcom;

use Fisharebest\Webtrees\Tree;
use MagicSunday\Webtrees\Statistic\Support\Database\DatedEvents;
use MagicSunday\Webtrees\Statistic\Support\Database\GedcomByXref;

use function array_chunk;

/**
 * The year in which each individual died, as far as the current viewer may see
 * the death. The date index holds no privacy check, so it only names the people
 * to read. The years are read once per request, because the container hands one
 * instance to every repository that receives it.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class VisibleDeathYears
{
    /**
     * Number of records whose text is held in memory at once.
     */
    private const int CHUNK_SIZE = 1000;

    /**
     * The years, null until they are read.
     *
     * @var array<array-key, int>|null
     */
    private ?array $years = null;

    /**
     * @param Tree        $tree        The tree whose deaths to read
     * @param DatedEvents $datedEvents The dated events of the tree, read once per request
     */
    public function __construct(
        private readonly Tree $tree,
        private readonly DatedEvents $datedEvents,
    ) {
    }

    /**
     * The year of the earliest visible death of each individual from the year 1 of
     * the common era on, keyed by XREF. An imprecise date counts with its lower
     * bound, which is the date written first, and a range with a bound that the host
     * cannot read counts as undated, see {@see EarliestFact::date()}. A Julian year
     * stays as written and a date of another calendar is converted, see
     * {@see EarliestFact::year()}. The records are read without pending changes.
     *
     * @return array<array-key, int> The years, a digit-only XREF is an integer key
     */
    public function all(): array
    {
        return $this->years ??= $this->read();
    }

    /**
     * Read the years from the facts that the viewer may see.
     *
     * @return array<array-key, int>
     */
    private function read(): array
    {
        $years = [];

        foreach (array_chunk($this->datedEvents->forFact('DEAT')->ids, self::CHUNK_SIZE) as $chunk) {
            foreach (GedcomByXref::fetch($this->tree, $chunk) as $xref => $gedcom) {
                $year = EarliestFact::year(
                    VisibleGedcomRow::facts($this->tree, (string) $xref, $gedcom, ['DEAT']),
                );

                if (
                    ($year !== null)
                    && ($year > 0)
                ) {
                    $years[$xref] = $year;
                }
            }
        }

        return $years;
    }
}
