<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Aggregator;

use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Webtrees;
use MagicSunday\Webtrees\ModuleBase\Testing\EnglishLocaleFixture;
use MagicSunday\Webtrees\Statistic\Aggregator\ChildMortalityLineMapper;
use MagicSunday\Webtrees\Statistic\Support\Locale\CenturyName;
use MagicSunday\Webtrees\Statistic\Test\Support\Narrowing\PayloadNarrowing;
use MagicSunday\Webtrees\Statistic\View\WidgetJson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function json_decode;
use function sprintf;

use const JSON_THROW_ON_ERROR;

/**
 * The child-mortality timeline keeps a century without enough data on its axis.
 */
final class ChildMortalityLineMapperTest extends TestCase
{
    /**
     * The labels and the tooltips are translated, so the translator needs a language.
     */
    protected function setUp(): void
    {
        parent::setUp();

        (new Webtrees())->bootstrap();
        I18N::init('en-US', true);
    }

    #[Test]
    public function aCenturyBetweenTwoEntriesIsAGapAndNotAZero(): void
    {
        $payload = ChildMortalityLineMapper::toLineChartPayload([
            ['century' => 17, 'total' => 6, 'died' => 2, 'rate' => 100 / 3],
            ['century' => 19, 'total' => 5, 'died' => 0, 'rate' => 0.0],
        ]);

        self::assertSame(['17th cent.', '18th cent.', '19th cent.'], $payload->categories);
        self::assertArrayNotHasKey('axisLabels', $payload->jsonSerialize());

        $series = PayloadNarrowing::firstSeries($payload);

        self::assertSame('Mortality rate', $series->name);
        self::assertSame([100 / 3, null, 0.0], $series->values);
        self::assertSame(
            ['33.3% — 2 of 6 children died before age 5', '', '0% — 0 of 5 children died before age 5'],
            $series->tooltips,
        );
        self::assertSame(['17th Century', '18th Century', '19th Century'], $series->tooltipLabels);
    }

    /**
     * The German and Chinese patterns are from webtrees 2.2.6.
     *
     * @return array<string, array{string, ?string}>
     */
    public static function bceLabelProvider(): array
    {
        return [
            'German postfix'            => ['%s v. u. Z.', "%s\nv. u. Z."],
            'Simplified Chinese prefix' => ['公元前 %s', "公元前\n%s"],
            'text on both sides'        => ['Era %s marker', null],
        ];
    }

    #[Test]
    #[DataProvider('bceLabelProvider')]
    public function aBceCenturyOnlyWrapsTheTranslatedAxisTick(string $singleLine, ?string $twoLines): void
    {
        EnglishLocaleFixture::install(['%s BCE' => $singleLine]);

        try {
            $payload = ChildMortalityLineMapper::toLineChartPayload([
                ['century' => -1, 'total' => 6, 'died' => 2, 'rate' => 100 / 3],
                ['century' => 1, 'total' => 5, 'died' => 1, 'rate' => 20.0],
            ]);

            $century = CenturyName::compactLabel(1);
            $bce     = sprintf($singleLine, $century);

            $wire = json_decode(WidgetJson::encode($payload), true, flags: JSON_THROW_ON_ERROR);

            self::assertIsArray($wire);
            self::assertSame([$bce, $century], $wire['categories'] ?? null);

            if ($twoLines === null) {
                self::assertArrayNotHasKey('axisLabels', $wire);
            } else {
                self::assertSame([$bce => sprintf($twoLines, $century)], $wire['axisLabels'] ?? null);
            }

            self::assertSame(
                [sprintf($singleLine, CenturyName::longLabel(1)), CenturyName::longLabel(1)],
                PayloadNarrowing::firstSeries($payload)->tooltipLabels,
            );
        } finally {
            I18N::init('en-US', true);
        }
    }

    #[Test]
    public function noEntryGivesAnEmptyAxis(): void
    {
        self::assertSame([], ChildMortalityLineMapper::toLineChartPayload([])->categories);
    }
}
