<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Model\Family;

use MagicSunday\Webtrees\Statistic\Support\Database\EventDate;

/**
 * The children of a family that the viewer may see. A date that the viewer may
 * not see is missing.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class VisibleChildren
{
    /**
     * @param string          $family     The XREF of the family
     * @param int             $count      The number of visible children or the first visible recorded number, whichever is larger
     * @param EventDate|null  $wedding    The earliest wedding of the couple
     * @param EventDate|null  $firstBirth The earliest birth with a month among the children
     * @param list<EventDate> $births     The earliest birth with a day of each child, with the XREF of the child as its id, without a child whose link names no birth family
     * @param int             $sons       The number of children whose visible sex is male, without a child whose link names no birth family
     * @param int             $daughters  The number of children whose visible sex is female, without a child whose link names no birth family
     */
    public function __construct(
        public string $family,
        public int $count,
        public ?EventDate $wedding,
        public ?EventDate $firstBirth,
        public array $births,
        public int $sons,
        public int $daughters,
    ) {
    }
}
