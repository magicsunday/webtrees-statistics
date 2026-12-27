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
use Fisharebest\Webtrees\DB;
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
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use function array_column;
use function array_map;
use function array_unique;
use function file_get_contents;
use function preg_grep;
use function preg_match_all;
use function preg_quote;
use function realpath;
use function route;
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
     * The page appears before any figure of the tree is computed. It shows a placeholder
     * for each figure and names the action that delivers them.
     */
    #[Test]
    public function pageLeavesTheFiguresOfTheHeaderToTheirOwnRequest(): void
    {
        $module = new Module();
        $module->setName('webtrees-statistics');

        $request = $this->chartRequest();

        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();
        $document = self::parseHtml((string) $module->getChartAction($request)->getBody());
        $queries  = array_column(DB::connection()->getQueryLog(), 'query');
        DB::connection()->disableQueryLog();

        self::assertNotSame([], $queries);
        self::assertSame([], preg_grep('/count\\(|families|dates|link/i', $queries));
        self::assertSame(['…', '…', '…', '…', '…', '…'], self::textsOf($document, 'wt-stat-hero-stat-num'));
        self::assertSame([], self::elementsOf($document, '//*[@class="wt-stat-hero-stat-lab"]/button'));

        $host = self::elementsOf($document, '//*[@data-hero-url]')[0] ?? null;

        self::assertSame(
            self::actionAddress('Hero'),
            $host?->getAttribute('data-hero-url'),
        );
    }

    /**
     * The script of the page finds in the markup what it reads: the texts of a failure on
     * the root, the figures of the header as the place of its failure, the address of each
     * tab and the pane that its link names. The page loads the script and then starts it with
     * its root.
     */
    #[Test]
    public function pageCarriesWhatItsScriptReads(): void
    {
        $module = new Module();
        $module->setName('webtrees-statistics');

        $document = $this->renderChartDocument($module);
        $root     = $document->getElementById('statistics-tabs');

        self::assertInstanceOf(DOMElement::class, $root);

        $attributes = [
            'data-load-error'     => 'This content could not be loaded.',
            'data-load-retry'     => 'Try again',
            'data-load-exhausted' => 'This content still could not be loaded. Reload the page to try again.',
            'data-widget-error'   => 'This chart could not be drawn.',
        ];

        foreach ($attributes as $attribute => $text) {
            self::assertSame($text, $root->getAttribute($attribute));
        }

        self::assertCount(1, self::elementsOf($document, '//*[@data-hero-url]//*[@class="wt-stat-hero-stats"]'));

        $links = self::elementsOf(
            $document,
            '//a[@data-bs-toggle="tab"][contains(@class, "wt-stat-nav-btn")]',
        );

        self::assertSame(
            array_map(
                self::actionAddress(...),
                ['Overview', 'Names', 'LifeSpan', 'Family', 'Places', 'TreeHealth'],
            ),
            array_map(
                static fn (DOMElement $link): string => $link->getAttribute('data-wt-href'),
                $links,
            ),
        );

        $paneAddresses = array_map(
            static fn (DOMElement $pane): string => '#' . $pane->getAttribute('id'),
            self::elementsOf($document, '//*[@role="tabpanel"]'),
        );

        self::assertCount(6, array_unique($paneAddresses));
        self::assertSame(
            $paneAddresses,
            array_map(
                static fn (DOMElement $link): string => $link->getAttribute('href'),
                $links,
            ),
        );

        $script = $module->assetUrl('js/statistics-' . Module::CUSTOM_VERSION . '.min.js');
        $start  = "WebtreesStatistic.startPage(document.getElementById('statistics-tabs'));";

        self::assertCount(
            1,
            self::elementsOf(
                $document,
                '//script[normalize-space(.)="' . $start . '"]/preceding::script[@src="' . $script . '"]',
            ),
        );
    }

    /**
     * The header action delivers each figure with its own label and value.
     *
     * @param string       $fixture The GEDCOM file of the tree
     * @param list<string> $figures The figures in the order of the header
     */
    #[Test]
    #[DataProvider('headerFigures')]
    public function headerActionDeliversTheFigures(
        string $fixture,
        array $figures,
    ): void {
        $module = new Module();
        $module->setName('webtrees-statistics');

        $document = self::parseHtml((string) $module->getHeroAction($this->chartRequest($fixture))->getBody());

        self::assertSame($figures, self::textsOf($document, 'wt-stat-hero-stat-num'));
        self::assertSame(
            ['Individuals', 'Families', 'Generations', 'Avg. generation length', 'Completeness', 'Sourced'],
            array_map(
                static fn (DOMElement $label): string => trim($label->firstChild->textContent ?? ''),
                self::elementsOf($document, '//*[@class="wt-stat-hero-stat-lab"]'),
            ),
        );
        self::assertCount(
            6,
            self::elementsOf(
                $document,
                '//*[contains(@class, "wt-stat-hero-stat-num")]/following-sibling::*[@class="wt-stat-hero-stat-lab"]',
            ),
            'Each figure stands above its label',
        );
        self::assertSame(
            ['About this figure: Generations', 'About this figure: Completeness'],
            array_map(
                static fn (DOMElement $button): string => $button->getAttribute('aria-label'),
                self::elementsOf($document, '//*[@class="wt-stat-hero-stat-lab"]/button[@data-bs-toggle="popover"]'),
            ),
        );
        self::assertStringContainsString(
            'Grandparents, parents and child are three generations.',
            (self::elementsOf($document, '//*[@class="wt-stat-hero-stat-lab"]/button')[0] ?? null)?->getAttribute('data-bs-content') ?? '',
        );
    }

    /**
     * Trees that together tell every figure from the others, so that a figure in the wrong
     * place is noticed. Without a parent and a child who are both dated the average
     * generation length has no value and shows a dash.
     *
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function headerFigures(): array
    {
        return [
            'average and shares with a value'    => ['tree-health.ged', ['6', '1', '2', '27yr', '8.3%', '33.3%']],
            'average with a fraction'            => ['age-at-first-child.ged', ['9', '3', '2', '28.3yr', '8.3%', '0%']],
            'grandparents, parents and children' => ['grandchild-families.ged', ['30', '9', '3', '—', '19.2%', '0%']],
            'nobody'                             => ['empty.ged', ['0', '0', '0', '—', '0%', '0%']],
            'people without a family'            => ['oldest-ties.ged', ['5', '0', '1', '—', '0%', '0%']],
        ];
    }

    /**
     * The script of the page takes only an answer with this header as content.
     *
     * @param string $action The method of the action
     */
    #[Test]
    #[DataProvider('contentActions')]
    public function actionMarksItsAnswerAsContent(string $action): void
    {
        $module = new Module();
        $module->setName('webtrees-statistics');

        /** @var callable(ServerRequestInterface): ResponseInterface $handler */
        $handler = [$module, $action];

        self::assertTrue($handler($this->chartRequest())->hasHeader('X-Statistics-Content'));
    }

    /**
     * The actions whose answers the script of the page loads.
     *
     * @return array<string, array{0: string}>
     */
    public static function contentActions(): array
    {
        return [
            'page header' => ['getHeroAction'],
            'overview'    => ['getOverviewAction'],
            'names'       => ['getNamesAction'],
            'life span'   => ['getLifeSpanAction'],
            'family'      => ['getFamilyAction'],
            'places'      => ['getPlacesAction'],
            'tree health' => ['getTreeHealthAction'],
        ];
    }

    /**
     * The header names the decades of the first and of the last birth and the number of
     * centuries between them.
     *
     * @param string $fixture The GEDCOM file of the tree
     * @param string $period  The expected text after the title of the tree
     * @param string $span    The expected span in the text below the title
     */
    #[Test]
    #[DataProvider('headerPeriods')]
    public function headerActionNamesThePeriodOfTheTree(
        string $fixture,
        string $period,
        string $span,
    ): void {
        $module = new Module();
        $module->setName('webtrees-statistics');

        $document = self::parseHtml((string) $module->getHeroAction($this->chartRequest($fixture))->getBody());
        $tree     = Registry::container()->get(Tree::class);

        self::assertInstanceOf(Tree::class, $tree);
        self::assertSame([$tree->title() . $period], self::textsOf($document, 'wt-stat-hero-eyebrow'));
        self::assertStringContainsString($span, self::textsOf($document, 'wt-stat-hero-deck')[0] ?? '');
    }

    /**
     * A tree within one century, one across several and one without a dated birth.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function headerPeriods(): array
    {
        return [
            'one century'       => ['oldest-ties.ged', ' · 1900s – 1930s', 'overview of a single century:'],
            'several centuries' => ['event-heatmap-wide.ged', ' · 1500s – 2000s', 'overview of six centuries:'],
            'no dated birth'    => ['kinship.ged', '', 'A statistical overview: births'],
        ];
    }

    /**
     * Returns the address of an action for the tree of the last request.
     *
     * @param string $action The name of the action
     */
    private static function actionAddress(string $action): string
    {
        $tree = Registry::container()->get(Tree::class);
        self::assertInstanceOf(Tree::class, $tree);

        return route(
            'module',
            [
                'module' => 'webtrees-statistics',
                'action' => $action,
                'tree'   => $tree->name(),
            ],
        );
    }

    /**
     * Returns the trimmed text of every element with the given class.
     *
     * @param DOMDocument $document The document to search
     * @param string      $class    The class name
     *
     * @return list<string>
     */
    private static function textsOf(
        DOMDocument $document,
        string $class,
    ): array {
        return array_map(
            static fn (DOMElement $element): string => trim($element->textContent),
            self::elementsOf(
                $document,
                '//*[contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")]',
            ),
        );
    }

    /**
     * Returns the elements that a path selects.
     *
     * @param DOMDocument $document The document to search
     * @param string      $path     The XPath expression
     *
     * @return list<DOMElement>
     */
    private static function elementsOf(
        DOMDocument $document,
        string $path,
    ): array {
        $nodes = (new DOMXPath($document))->query($path);
        self::assertNotFalse($nodes);

        $elements = [];

        foreach ($nodes as $node) {
            self::assertInstanceOf(DOMElement::class, $node);
            $elements[] = $node;
        }

        return $elements;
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
     * Render the page the way the chart route does.
     *
     * @param Module $module The module whose chart action renders the page
     *
     * @return string The markup of the page
     */
    private function renderChartPage(Module $module): string
    {
        return (string) $module->getChartAction($this->chartRequest())->getBody();
    }

    /**
     * Prepares what an action of the chart needs: bind the tree and the user into
     * the request and register the view namespace of the module.
     *
     * @param string $fixture The GEDCOM file of the tree
     *
     * @return ServerRequestInterface The request of the action
     */
    private function chartRequest(string $fixture = 'oldest-ties.ged'): ServerRequestInterface
    {
        $tree = $this->importFixtureTree($fixture);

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

        return $request;
    }
}
