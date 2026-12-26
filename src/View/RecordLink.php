<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\View;

use function e;

/**
 * The name of a ranked person or family as markup, linked to the page of the
 * record. The ranking lists share it.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class RecordLink
{
    /**
     * Static-only utility, not constructible.
     */
    private function __construct()
    {
    }

    /**
     * The escaped label, inside a link when there is a page to link to.
     *
     * @param string $label The name as plain text
     * @param string $url   The page of the record, empty for a label without a link
     */
    public static function render(
        string $label,
        string $url,
    ): string {
        if ($url === '') {
            return e($label);
        }

        return '<a class="wt-stat-record-link" href="' . e($url) . '">' . e($label) . '</a>';
    }
}
