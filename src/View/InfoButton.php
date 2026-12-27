<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\View;

use Fisharebest\Webtrees\I18N;

use function htmlspecialchars;

use const ENT_QUOTES;

/**
 * Renders the button that opens an explanation in a popover. The cards and the
 * figures of the page header use it.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class InfoButton
{
    /**
     * Hidden, the class holds a single static method.
     */
    private function __construct()
    {
    }

    /**
     * Render the button.
     *
     * @param string $heading The heading of the popover
     * @param string $subject What the text explains. The accessible name of the
     *                        button carries it, so a screen reader can tell the
     *                        buttons of a page apart.
     * @param string $text    The explanation
     */
    public static function render(string $heading, string $subject, string $text): string
    {
        // The separator follows the punctuation of the language.
        $label = ($subject !== '')
            ? I18N::translate('%1$s: %2$s', $heading, $subject)
            : $heading;

        $title     = htmlspecialchars($heading, ENT_QUOTES, 'UTF-8');
        $content   = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $ariaLabel = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');

        return <<<HTML
<button type="button" 
    class="wt-stat-card-info" 
    data-bs-toggle="popover" 
    data-bs-trigger="focus hover" 
    data-bs-placement="top" 
    data-bs-html="true" 
    data-bs-custom-class="wt-stat-popover wt-popover-wide" 
    data-bs-title="{$title}" 
    data-bs-content="{$content}" 
    aria-label="{$ariaLabel}"
>?</button>
HTML;
    }
}
