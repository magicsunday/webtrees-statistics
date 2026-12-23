<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Model\Marriage;

use MagicSunday\Webtrees\Statistic\Enum\Sex;
use MagicSunday\Webtrees\Statistic\Support\Database\EventDate;

/**
 * A family as the viewer sees it, with the dates that the marriage and divorce
 * cards read. A partner is null when the family names none or when the viewer may
 * not see the person or the link to the person.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class VisibleCouple
{
    /**
     * @param VisiblePartner|null  $husband        The partner that the family names as husband
     * @param VisiblePartner|null  $wife           The partner that the family names as wife
     * @param EventDate|null       $wedding        The earliest wedding
     * @param int|null             $lastWeddingDay The last Julian day that a date of a wedding names
     * @param EventDate|null       $divorce        The earliest divorce
     * @param VisibleMarriage|null $marriage       The course of the marriage, null without a dated wedding
     */
    public function __construct(
        public ?VisiblePartner $husband,
        public ?VisiblePartner $wife,
        public ?EventDate $wedding,
        public ?int $lastWeddingDay,
        public ?EventDate $divorce,
        public ?VisibleMarriage $marriage,
    ) {
    }

    /**
     * The partner on the side of the family that a sex stands for.
     *
     * @param Sex $sex The sex
     *
     * @return VisiblePartner|null The partner
     */
    public function partner(Sex $sex): ?VisiblePartner
    {
        return $sex === Sex::Female ? $this->wife : $this->husband;
    }
}
