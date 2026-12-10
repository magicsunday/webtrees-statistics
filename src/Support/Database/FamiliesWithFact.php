<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Support\Database;

use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Tree;
use Illuminate\Database\Query\Builder;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\GedcomScanner;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\VisibleFamily;

use function array_chunk;

/**
 * The families of a tree whose record carries a level-1 fact that the viewer
 * may see, read from the record text rather than the date index, so a fact
 * without a usable date is found as well.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class FamiliesWithFact
{
    /**
     * Prevent instantiation, static-only utility.
     */
    private function __construct()
    {
    }

    /**
     * The ids of the families that carry the fact as a level-1 line which the
     * viewer may see. The family record has to be visible and the fact must not
     * be restricted for the viewer. A fact that a pending change removes does not
     * count for an editor. When the whole family record awaits deletion, its facts
     * count until the change is approved, because the family stays in the divorce
     * rate, whose cohorts come from the date index. Only families whose accepted
     * record holds the tag are read, so a fact that only a pending change adds to
     * another family is not found. The match is anchored on the whole tag, so `DIV` does
     * not match `DIVF`.
     *
     * @param Tree   $tree The tree whose families to read
     * @param string $tag  The GEDCOM tag of the fact, e.g. `DIV`
     *
     * @return array<array-key, true> The family ids as keys, a digit-only id becomes an int key
     */
    public static function ids(Tree $tree, string $tag): array
    {
        $patterns = GedcomScanner::anchoredLikePatterns($tag);

        $rows = TreeScope::table($tree, 'families')
            ->where(static function (Builder $query) use ($patterns): void {
                foreach ($patterns as $pattern) {
                    $query->orWhere('f_gedcom', 'like', $pattern);
                }
            })
            ->select(['f_id', 'f_gedcom'])
            ->get()
            ->all();

        $out = [];

        foreach (array_chunk($rows, VisibleFamily::CHUNK_SIZE) as $chunk) {
            $out += VisibleFamily::withinScope(
                $tree,
                static function () use ($tree, $tag, $chunk): array {
                    $visible = [];

                    foreach ($chunk as $row) {
                        $id = RowCast::string($row, 'f_id');

                        if ($id === '') {
                            continue;
                        }

                        $family = VisibleFamily::find($tree, $id, RowCast::string($row, 'f_gedcom'));

                        if (($family instanceof Family) && $family->facts([$tag], ignore_deleted: !$family->isPendingDeletion())->isNotEmpty()) {
                            $visible[$id] = true;
                        }
                    }

                    return $visible;
                },
            );
        }

        return $out;
    }
}
