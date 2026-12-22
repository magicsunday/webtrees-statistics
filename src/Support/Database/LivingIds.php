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
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;

use function array_keys;
use function array_map;
use function strval;

/**
 * The ids of the living individuals of one tree, read once per request.
 *
 * The definition is the one of {@see LivingIndividuals}. Every card that needs
 * the living individuals takes them from here, so the restriction runs once and
 * not once per card. The container hands one instance to every repository that
 * receives it.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class LivingIds
{
    /**
     * The ids as the keys of the map, or null before the first read.
     *
     * @var array<int|string, true>|null
     */
    private ?array $ids = null;

    /**
     * @param Tree $tree The tree whose living individuals are read
     */
    public function __construct(
        private readonly Tree $tree,
    ) {
    }

    /**
     * The ids of the living individuals as the keys of a map.
     *
     * PHP stores integer-like XREF keys as integers.
     *
     * @return array<int|string, true>
     */
    public function ids(): array
    {
        if ($this->ids === null) {
            $this->ids = [];

            $rows = LivingIndividuals::restrict(TreeScope::table($this->tree, 'individuals'), $this->tree)
                ->select(['i_id'])
                ->cursor();

            foreach ($rows as $row) {
                $this->ids[RowCast::string($row, 'i_id')] = true;
            }
        }

        return $this->ids;
    }

    /**
     * The living XREFs as strings, including digit-only identifiers.
     *
     * @return list<string>
     */
    public function xrefs(): array
    {
        return array_map(strval(...), array_keys($this->ids()));
    }

    /**
     * Whether the individual is living by the shared definition.
     *
     * @param string $xref The id of the individual
     */
    public function contains(string $xref): bool
    {
        return isset($this->ids()[$xref]);
    }
}
