<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Integration;

use DOMDocument;
use DOMElement;
use PHPUnit\Framework\Attributes\Test;

use function array_column;
use function array_sum;
use function json_decode;
use function libxml_clear_errors;
use function libxml_use_internal_errors;

use const JSON_THROW_ON_ERROR;

/**
 * The Places tab passes each caption to its world map without changing the raw counts.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class PlacesMapLegendViewTest extends AbstractIntegrationTestCase
{
    #[Test]
    public function eachMapGetsItsOwnLegendAndResidencesRemainEventCounts(): void
    {
        $html     = $this->renderStatisticTab($this->importFixtureTree('residences.ged'), 'places');
        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument();

        try {
            $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        foreach ([
            'living-geo-map'     => 'Places of birth',
            'residences-geo-map' => 'Recorded residences',
            'deaths-geo-map'     => 'Places of death',
        ] as $id => $label) {
            $map = $document->getElementById($id);
            self::assertInstanceOf(DOMElement::class, $map);

            /** @var array{legendLabel?: string} $options */
            $options = json_decode($map->getAttribute('data-options'), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($label, $options['legendLabel'] ?? null);
        }

        $residences = $document->getElementById('residences-geo-map');
        self::assertInstanceOf(DOMElement::class, $residences);

        /** @var list<array{count: int}> $payload */
        $payload = json_decode($residences->getAttribute('data-payload'), true, 512, JSON_THROW_ON_ERROR);

        // Three recorded events from two people. The map receives events, not a head count.
        self::assertSame(3, array_sum(array_column($payload, 'count')));
    }
}
