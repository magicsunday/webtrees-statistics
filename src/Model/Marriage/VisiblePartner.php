<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Model\Marriage;

/**
 * A partner of a family with the days that the viewer may see.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class VisiblePartner
{
    /**
     * @param string   $xref         The XREF of the person
     * @param int|null $birthDay     The first Julian day of the earliest birth
     * @param int|null $lastDeathDay The last Julian day that a date of the death names
     */
    public function __construct(
        public string $xref,
        public ?int $birthDay,
        public ?int $lastDeathDay,
    ) {
    }
}
