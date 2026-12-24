<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Integration;

use Aura\Router\Route;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Module\ModuleThemeInterface;
use Fisharebest\Webtrees\Module\WebtreesTheme;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\ModuleService;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\View;
use Illuminate\Support\Collection;
use MagicSunday\Webtrees\Statistic\Module;
use MagicSunday\Webtrees\Statistic\Normalization\Contract\OccupationNormalizerInterface;
use MagicSunday\Webtrees\Statistic\Test\Support\Normalization\StubOccupationNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;

use function file_get_contents;
use function preg_match_all;
use function preg_quote;
use function realpath;
use function trim;

/**
 * Render-level test of the chart page that hosts the tab navigation. The page
 * hands the front-end the URL of the world-map GeoJSON through the
 * `data-geojson-url` attribute of its root element, and the script reads that
 * attribute with a hard-coded route as the fallback. The two sides meet only in
 * that attribute name, so this test renders the page through the real
 * {@see Module::getChartAction()} and asserts that the attribute reaches the
 * markup with the URL of the world-map asset.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class ModuleChartPageTest extends AbstractIntegrationTestCase
{
    /**
     * The chart root carries the world-map URL exactly as the module resolves it
     * through its asset route, so a renamed attribute in the view or a dropped or
     * altered payload key in the action leaves the front-end on its fallback route
     * unnoticed. The root is selected by its id, which the tab navigation relies
     * on as well.
     */
    #[Test]
    public function chartRootCarriesTheWorldMapAssetUrl(): void
    {
        $module = new Module();
        $module->setName('webtrees-statistics');

        $document  = $this->renderChartDocument($module);
        $chartRoot = $document->getElementById('statistics-tabs');

        self::assertInstanceOf(DOMElement::class, $chartRoot);
        self::assertSame(
            $module->assetUrl('js/world-map.geojson'),
            $chartRoot->getAttribute('data-geojson-url'),
        );
    }

    /**
     * Each rule of the title font loads the file of the subset whose letters its Unicode
     * range names. Letters without a matching file fall back to the font of the theme
     * without an error. The Latin rule also names the general punctuation, because the
     * typographic apostrophe of a French title belongs to it. The weight range includes the
     * weight of the titles, otherwise the browser thickens the letters itself.
     */
    #[Test]
    public function everyTitleFontRuleLoadsTheFileOfItsSubset(): void
    {
        $module = new Module();
        $module->setName('webtrees-statistics');

        preg_match_all(
            "/@font-face \{\s+font-family:\s+'([^']+)';[^}]*font-weight:\s+([^;]+);[^}]*src:\s+url\('([^']+)'\)[^}]*unicode-range:\s+([^;]+);/",
            $this->renderChartPage($module),
            $rules,
        );

        self::assertSame(['Marmelad', 'Marmelad', 'Marmelad'], $rules[1]);
        self::assertSame(
            [
                $module->assetUrl('fonts/Marmelad-Regular-latin.woff2'),
                $module->assetUrl('fonts/Marmelad-Regular-latin-ext.woff2'),
                $module->assetUrl('fonts/Marmelad-Regular-cyrillic.woff2'),
            ],
            $rules[3],
        );
        self::assertSame(['400 700', '400 700', '400 700'], $rules[2]);

        foreach (['U+0000-00FF', 'U+0100-02BA', 'U+0400-045F'] as $index => $letters) {
            self::assertStringContainsString($letters, $rules[4][$index] ?? '');
        }

        self::assertStringContainsString('U+2000-206F', $rules[4][0] ?? '');
    }

    /**
     * The title rules of the stylesheet ask for the family that the font rules of the page
     * declare. With another name the titles lose their font without an error.
     *
     * @param string $selector The selector of the title rule
     */
    #[Test]
    #[DataProvider('titleSelectors')]
    public function titleAsksForTheFamilyOfTheFontRules(string $selector): void
    {
        $css = file_get_contents(__DIR__ . '/../../resources/css/statistics.css');

        self::assertNotFalse($css);
        self::assertMatchesRegularExpression(
            '/' . preg_quote($selector, '/') . "\s*\{[^}]*font-family:\s*'Marmelad'/",
            $css,
        );
    }

    /**
     * The selectors of the rules that set a title in the title font.
     *
     * @return array<string, array{string}>
     */
    public static function titleSelectors(): array
    {
        return [
            'title of the page'  => ['.wt-statistics-chart .wt-stat-hero-title'],
            'title of a section' => ['.wt-statistics-chart .wt-stat-section-title'],
        ];
    }

    /**
     * The tab navigation is a second navigation landmark next to the primary navigation
     * of the host theme. Assistive technology tells landmarks of one role apart by their
     * accessible name, so the tab navigation has to carry one.
     */
    #[Test]
    public function tabNavigationLandmarkHasAnAccessibleName(): void
    {
        $module = new Module();
        $module->setName('webtrees-statistics');

        $document    = $this->renderChartDocument($module);
        $navigations = (new DOMXPath($document))->query('//nav[contains(concat(" ", normalize-space(@class), " "), " wt-stat-nav ")]');

        self::assertNotFalse($navigations);
        self::assertCount(1, $navigations);

        $navigation = $navigations->item(0);

        self::assertInstanceOf(DOMElement::class, $navigation);
        self::assertNotSame('', trim($navigation->getAttribute('aria-label')));
    }

    /**
     * Render the chart page and parse its markup into a document.
     *
     * @param Module $module The module whose chart action renders the page
     *
     * @return DOMDocument The parsed page
     */
    private function renderChartDocument(Module $module): DOMDocument
    {
        return self::parseHtml($this->renderChartPage($module));
    }

    /**
     * Render the page the way the chart route does: bind the tree and the user
     * into the request, register the view namespace of the module and let the
     * action build the response.
     *
     * @param Module $module The module whose chart action renders the page
     *
     * @return string The markup of the page
     */
    private function renderChartPage(Module $module): string
    {
        $tree = $this->importFixtureTree('oldest-ties.ged');

        Registry::container()->set(Tree::class, $tree);
        Registry::container()->set(ModuleThemeInterface::class, new WebtreesTheme());

        // The core layout lists every installed module in its menus and head
        // section. The page under test needs none of them, so the service
        // reports an empty module set.
        $moduleService = self::createStub(ModuleService::class);
        $moduleService->method('findByInterface')->willReturn(new Collection());
        $moduleService->method('findByComponent')->willReturn(new Collection());
        Registry::container()->set(ModuleService::class, $moduleService);
        Registry::container()->set(OccupationNormalizerInterface::class, new StubOccupationNormalizer([]));

        View::registerNamespace(
            'webtrees-statistics',
            realpath(__DIR__ . '/../../resources/views/') . '/'
        );

        $request = Registry::container()->get(ServerRequestInterface::class);
        self::assertInstanceOf(ServerRequestInterface::class, $request);

        $request = $request
            ->withAttribute('tree', $tree)
            ->withAttribute('user', Auth::user())
            ->withAttribute('route', (new Route())->name('module'));

        // The layout reads the request again from the container.
        Registry::container()->set(ServerRequestInterface::class, $request);

        return (string) $module->getChartAction($request)->getBody();
    }
}
