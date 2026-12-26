<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Model\Ranking;

use Fisharebest\Webtrees\GedcomRecord;

/**
 * One row of a Top-N podium ranking: the entity's XREF, a human-readable
 * `label` and the ranked `value`. Podiums return a LIST of these rows rather
 * than a `label => value` map, which is what keeps two distinct individuals or
 * families that share a display name as separate rows: a name-keyed map
 * collapses them onto one key, where the lower-ranked one overwrites the higher
 * and the rendered list stops descending. The XREF is the row's stable identity
 * — what callers rank and deduplicate on. The label is plain text, and the `url`
 * is the page of the record, which the views link the label to.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class RankingEntry
{
    /**
     * @param string $xref  The XREF of the record
     * @param string $label The name of the record as plain text
     * @param int    $value The ranked number
     * @param string $url   The page of the record, empty for a row without a link
     */
    public function __construct(
        public string $xref,
        public string $label,
        public int $value,
        public string $url = '',
    ) {
    }

    /**
     * The row of a record. A record the viewer may not see gets no link, because
     * its page is closed to the viewer and the URL names the record behind a
     * private label.
     *
     * @param GedcomRecord $record The ranked person or family
     * @param string       $label  The name of the record as plain text
     * @param int          $value  The ranked number
     */
    public static function forRecord(
        GedcomRecord $record,
        string $label,
        int $value,
    ): self {
        return new self($record->xref(), $label, $value, $record->canShow() ? $record->url() : '');
    }
}
