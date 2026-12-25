<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Integration;

use DOMDocument;
use DOMElement;
use PHPUnit\Framework\Attributes\Test;

use function json_decode;

use const JSON_THROW_ON_ERROR;
use const LIBXML_NOERROR;
use const LIBXML_NOWARNING;

/**
 * Pins the chart options delivered by the rendered life span tab.
 */
final class LifeSpanCenturyBarViewTest extends AbstractIntegrationTestCase
{
    /**
     * Only the two century bars need category label thinning; the neighboring
     * age distribution keeps the ordinary bar chart defaults.
     */
    #[Test]
    public function onlyCenturyBarsRequestThinnerCategoryLabels(): void
    {
        $html = $this->renderStatisticTab($this->importFixtureTree('event-heatmap.ged'), 'life-span');

        $document = new DOMDocument();
        self::assertTrue($document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING));

        foreach (['births-century-bars', 'deaths-century-bars', 'age-at-death-bars'] as $identifier) {
            $host = $document->getElementById($identifier);
            self::assertInstanceOf(DOMElement::class, $host, $identifier);
            self::assertSame('bar-chart', $host->getAttribute('data-widget'));

            $options = json_decode($host->getAttribute('data-options'), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($options);

            if ($identifier === 'age-at-death-bars') {
                self::assertArrayNotHasKey('thinCategoryLabels', $options);
            } else {
                self::assertSame(true, $options['thinCategoryLabels'] ?? null, $identifier);
            }
        }
    }
}
