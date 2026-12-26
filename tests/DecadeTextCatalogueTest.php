<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test;

use Fisharebest\Localization\Translation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function sprintf;

/**
 * Pins how the compiled catalogues inflect the decade in the labels of a running
 * total. `DecadeName` hands them a bare year, so a translation has to add the
 * word or the ending for the decade itself.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class DecadeTextCatalogueTest extends TestCase
{
    /**
     * The labels of the decades 1660 and 50 BCE per language. The catalogue of British
     * English holds only the texts that differ, so it has no label for 1660.
     *
     * @return array<string, array{string, string, string, string, string}>
     */
    public static function labelProvider(): array
    {
        return [
            'cs' => [
                'cs',
                'Do 1660. let',
                'Do konce 1660. let',
                'Do 50. let př. n. l.',
                'Do konce 50. let př. n. l.',
            ],
            'da' => [
                'da',
                "Op til 1660'erne",
                "Til slutningen af 1660'erne",
                "Op til 50'erne f.v.t.",
                "Til slutningen af 50'erne f.v.t.",
            ],
            'de' => [
                'de',
                'Bis zu den 1660er Jahren',
                'Bis Ende der 1660er Jahre',
                'Bis zu den 50er Jahren v. u. Z.',
                'Bis Ende der 50er Jahre v. u. Z.',
            ],
            'en-GB' => [
                'en-GB',
                '',
                '',
                'Up to the 50s ʙᴄ',
                'Up to the end of the 50s ʙᴄ',
            ],
            'fr' => [
                'fr',
                "Jusqu'aux années 1660",
                "Jusqu'à la fin des années 1660",
                "Jusqu'aux années 50 avant notre ère",
                "Jusqu'à la fin des années 50 avant notre ère",
            ],
            'it' => [
                'it',
                'Fino agli anni 1660',
                'Fino alla fine degli anni 1660',
                'Fino agli anni 50 a.C.',
                'Fino alla fine degli anni 50 a.C.',
            ],
            'nb' => [
                'nb',
                'Opp til 1660-årene',
                'Til slutten av 1660-årene',
                'Opp til 50-årene fvt.',
                'Til slutten av 50-årene fvt.',
            ],
            'nl' => [
                'nl',
                'Tot de jaren 1660',
                'Tot het einde van de jaren 1660',
                'Tot de jaren 50 v.C.',
                'Tot het einde van de jaren 50 v.C.',
            ],
            'pl' => [
                'pl',
                'Do lat 1660.',
                'Do końca lat 1660.',
                'Do lat 50. p.n.e.',
                'Do końca lat 50. p.n.e.',
            ],
            'ru' => [
                'ru',
                'До 1660-х годов',
                'До конца 1660-х годов',
                'До 50-х годов до н. э.',
                'До конца 50-х годов до н. э.',
            ],
            'zh-Hans' => [
                'zh-Hans',
                '至 1660 年代',
                '至 1660 年代末',
                '至公元前 50 年代',
                '至公元前 50 年代末',
            ],
        ];
    }

    /**
     * A bare year completes each label to a correct text.
     *
     * @param string $language     The catalogue directory
     * @param string $upTo         The label of a single decade
     * @param string $upToEndOf    The label of a group of decades
     * @param string $upToBce      The label of a single decade BCE
     * @param string $upToEndOfBce The label of a group of decades BCE
     */
    #[Test]
    #[DataProvider('labelProvider')]
    public function aBareYearCompletesTheLabel(
        string $language,
        string $upTo,
        string $upToEndOf,
        string $upToBce,
        string $upToEndOfBce,
    ): void {
        $entries = (new Translation(__DIR__ . '/../resources/lang/' . $language . '/messages.mo'))->asArray();

        self::assertSame($upTo, sprintf($entries['Up to the %ss'] ?? '', '1660'));
        self::assertSame($upToEndOf, sprintf($entries['Up to the end of the %ss'] ?? '', '1660'));
        self::assertSame($upToBce, sprintf($entries['Up to the %ss BCE'] ?? '', '50'));
        self::assertSame($upToEndOfBce, sprintf($entries['Up to the end of the %ss BCE'] ?? '', '50'));
    }
}
