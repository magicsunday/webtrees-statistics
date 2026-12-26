/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file distributed with this source code.
 */

import { json } from "d3-fetch";
import { geoMercator } from "d3-geo";

import {
    BarChart,
    BoxPlot,
    ChordDiagram,
    DivergingBarChart,
    DonutChart,
    EventTimeline,
    GaugeArc,
    Heatmap,
    LineChart,
    MirrorHistogram,
    MonthRadial,
    NameBubbles,
    NameTimeline,
    NetworkGraph,
    SankeyFlow,
    SequenceChain,
    StackedBar,
    StreamGraph,
    Treemap,
    WorldMap,
} from "@magicsunday/webtrees-chart-lib/widgets";

import { startPage as startPageWith } from "./page.js";
import { createRevealController } from "./reveal.js";

// Fallback only. The real URL is resolved server-side and handed over on the
// page root, because the module's route name derives from the installation
// directory — which the admin chooses — and because assetUrl() appends a
// filemtime hash that the one-year cache header otherwise defeats.
const WORLD_GEOJSON_URL_FALLBACK =
    "/index.php?route=%2Fmodule%2F_webtrees-statistics_%2FAsset&asset=js/world-map.geojson";

/** @type {Promise<import("geojson").FeatureCollection> | null} */
let geoJsonPromise = null;

/**
 * Reads the server-resolved GeoJSON URL from the page root.
 *
 * @returns {string} The asset URL, or the hard-coded fallback when the
 *                   attribute is absent.
 */
function worldGeoJsonUrl() {
    const host = document.querySelector("[data-geojson-url]");

    return host?.getAttribute("data-geojson-url") || WORLD_GEOJSON_URL_FALLBACK;
}

/**
 * Lazily load (and cache) the world GeoJSON. The chart-lib WorldMap widget
 * needs the FeatureCollection up-front in its options. The request itself is
 * cached, not its result, so that maps rendered in the same pass share one
 * in-flight request instead of each starting their own. A failed request is
 * dropped from the cache so that a later render can try again.
 *
 * @returns {Promise<import("geojson").FeatureCollection>} The parsed FeatureCollection.
 */
function loadWorldGeoJson() {
    if (geoJsonPromise === null) {
        const request = /** @type {Promise<import("geojson").FeatureCollection>} */ (
            json(worldGeoJsonUrl())
        );

        geoJsonPromise = request;

        request.catch(() => {
            geoJsonPromise = null;
        });
    }

    return geoJsonPromise;
}

/**
 * The renderer options as they cross the PHTML -> JSON -> JS boundary: the
 * partial supplies `width`, `height` and `accent`, the dispatcher adds
 * `emptyMessage` and `animateOnReveal`, and chart-lib's widget constructors
 * declare the receiving end.
 *
 * Spelled out rather than left open: an option renamed on either side crosses
 * three hops that nothing else checks, and a bare `object` — or an index
 * signature — would let the rename through silently.
 *
 * @typedef {object} WidgetOptions
 *
 * @property {number}  [width]
 * @property {number}  [height]
 * @property {string}  [accent]
 * @property {string}  [emptyMessage]
 * @property {boolean} [animateOnReveal]
 */

/**
 * Adapter that turns a chart-lib widget class (`new Widget(node,
 * opts).draw(data)`) into the functional `(node, data, options)` shape the
 * dispatcher uses. Keeps the dispatch table flat.
 *
 * @param {{new (node: HTMLElement, options: WidgetOptions): {draw(data: unknown): unknown}}} Widget Chart-lib widget class.
 *
 * @returns {(node: HTMLElement, data: unknown, options: WidgetOptions) => unknown}
 */
function fromChartLib(Widget) {
    return (node, data, options) => {
        const widget = new Widget(node, options);
        widget.draw(data);
        return widget;
    };
}

/**
 * Asynchronous world-map dispatcher. Fetches (and caches) the geojson, then
 * hands it to the chart-lib WorldMap widget alongside a d3-geo Mercator
 * projection. Same async return shape as the other widgets even though they
 * resolve synchronously, so callers never have to special-case the map.
 *
 * @param {HTMLElement}   node
 * @param {unknown}       data
 * @param {WidgetOptions} options Only `emptyMessage` is read here; the rest is
 *                                spread into the widget untouched.
 *
 * @returns {Promise<unknown>}
 */
async function drawWorldMap(node, data, options) {
    let geojson;

    try {
        geojson = await loadWorldGeoJson();
    } catch (error) {
        // A failed geojson fetch must not surface as an unhandled rejection or
        // leave a blank gap — render the shared empty-state and bow out. (The
        // WorldMap constructor itself throws without geojson, so we render the
        // placeholder directly rather than instantiating it.)
        console.error("renderWidgets: world-map geojson failed to load", error);
        const placeholder = document.createElement("div");
        placeholder.className = "chart-empty-state";
        // A load failure is distinct from "no data": prefer the localised
        // error copy the partial ships, falling back to the empty-state message.
        placeholder.textContent =
            node.dataset.errorMessage ||
            (typeof options.emptyMessage === "string" ? options.emptyMessage : "");
        node.replaceChildren(placeholder);
        return null;
    }

    const widget = new WorldMap(node, {
        ...options,
        geojson,
        projection:
            /** @type {{fitSize: (size: [number, number], object: object) => import("d3-geo").GeoProjection}} */ (
                geoMercator()
            ),
    });
    // The dispatcher carries every widget's payload as `unknown`; the WorldMap
    // draw signature is concrete, so narrow at this boundary the same way the
    // `fromChartLib` adapter treats its `(data: unknown)` draw calls.
    widget.draw(/** @type {Parameters<WorldMap["draw"]>[0]} */ (data));
    return widget;
}

/**
 * Dispatch table mapping a `data-widget` attribute value to its draw function.
 * Every widget is a chart-lib widget; the world map just needs a pre-fetch hop
 * to load the GeoJSON the widget consumes via its constructor.
 *
 * @type {Object<string, (node: HTMLElement, data: unknown, options: WidgetOptions) => unknown>}
 */
const WIDGETS = {
    "donut-chart": fromChartLib(DonutChart),
    "world-map": drawWorldMap,
    "stream-graph": fromChartLib(StreamGraph),
    "sankey-flow": fromChartLib(SankeyFlow),
    "line-chart": fromChartLib(LineChart),
    "bar-chart": fromChartLib(BarChart),
    "stacked-bar": fromChartLib(StackedBar),
    "chord-diagram": fromChartLib(ChordDiagram),
    "name-bubbles": fromChartLib(NameBubbles),
    "name-timeline": fromChartLib(NameTimeline),
    "month-radial": fromChartLib(MonthRadial),
    "gauge-arc": fromChartLib(GaugeArc),
    "event-timeline": fromChartLib(EventTimeline),
    "mirror-histogram": fromChartLib(MirrorHistogram),
    "box-plot": fromChartLib(BoxPlot),
    "population-pyramid": fromChartLib(DivergingBarChart),
    heatmap: fromChartLib(Heatmap),
    treemap: fromChartLib(Treemap),
    "network-graph": fromChartLib(NetworkGraph),
    "sequence-chain": fromChartLib(SequenceChain),
};

/**
 * Render every `[data-widget]` element inside `root` by dispatching to the
 * registered draw function. Each node carries its widget type in `data-widget`,
 * its serialised payload in `data-payload`, and its renderer options in
 * `data-options` (both JSON).
 *
 * Bootstrap popovers attached to chart-header info buttons are initialised in
 * the same pass so the consumer doesn't need a second hook.
 *
 * @param {ParentNode} root Document fragment to scan.
 *
 * @returns {{widgets: Array<object>, disconnect: () => void}}
 *          The rendered widget instances and a teardown that disconnects the
 *          reveal observer and drops the reduced-motion listener.
 */
export function renderWidgets(root) {
    const nodes = /** @type {NodeListOf<HTMLElement>} */ (root.querySelectorAll("[data-widget]"));
    /** @type {Array<object>} */
    const widgets = [];

    // Created before the draw pass, which asks it whether to hold the entrances and
    // hands it the drawn widgets.
    const reveal = createRevealController();

    /**
     * Draw a single widget node and collect its rendered instance.
     *
     * @param {HTMLElement} node
     *
     * @returns {void}
     */
    const renderNode = (node) => {
        const widget = WIDGETS[node.dataset.widget ?? ""];

        if (widget === undefined) {
            return;
        }

        const data = parseJsonAttribute(node.dataset.payload, null);
        const options = parseJsonAttribute(node.dataset.options, {});

        // The chart partials emit the translated empty-state copy as
        // a `data-empty-message` attribute alongside the widget
        // marker. Hoist it into options so widgets pick up the
        // localised string instead of the built-in English fallback
        // ("No data available").
        if (
            typeof node.dataset.emptyMessage === "string" &&
            node.dataset.emptyMessage !== "" &&
            options.emptyMessage === undefined
        ) {
            options.emptyMessage = node.dataset.emptyMessage;
        }

        // Hold the entrance until the card is revealed.
        if (reveal.enabled) {
            options.animateOnReveal = true;
        }

        let instance;

        try {
            instance = widget(node, data, options);
        } catch (error) {
            // One failing widget must not stop the ones after it.
            showWidgetFailure(node, error);

            return;
        }

        // Async widgets (world-map) return a Promise instead of the widget
        // instance. Collect the instance and arm the reveal inside the .then so
        // the instance is known before it is observed (no unobserve-before-resolve
        // race).
        if (instance instanceof Promise) {
            // Async widgets resolve in their own microtask, after the draw pass
            // has flushed layout, so they can reveal directly.
            instance
                .then((resolved) => {
                    // The node can have left the document before the async widget
                    // resolves. Touching it then would only leak a held reference.
                    if (!node.isConnected) {
                        return;
                    }

                    if (resolved === null || resolved === undefined) {
                        return;
                    }

                    widgets.push(resolved);
                    reveal.revealLate(node, resolved);
                })
                .catch((error) => showWidgetFailure(node, error));
        } else if (instance !== null && instance !== undefined) {
            widgets.push(instance);
            reveal.queue(node, instance);
        }
    };

    // Pass 1: draw every widget (layout-affecting writes batch together).
    nodes.forEach((node) => {
        renderNode(node);
    });

    // Pass 2: arm the reveals, after all draws are done.
    reveal.flush();

    initPopovers(root);
    initPlacesPanelTabs(root);

    return { widgets, disconnect: reveal.disconnect };
}

/**
 * Start the statistics page. Each tab is handed to {@link renderWidgets} once
 * its markup has arrived.
 *
 * @param {HTMLElement} root The root element of the page.
 *
 * @returns {void}
 */
export function startPage(root) {
    startPageWith(root, renderWidgets);
}

/**
 * Show in a widget host that the widget could not be drawn and log the cause.
 * The message differs from the one of a widget without data.
 *
 * @param {HTMLElement} node  The widget host.
 * @param {unknown}     error The cause.
 *
 * @returns {void}
 */
function showWidgetFailure(node, error) {
    console.error("renderWidgets: a widget failed to draw", node.dataset.widget, error);

    const root = /** @type {HTMLElement|null} */ (node.closest("[data-widget-error]"));
    const message = document.createElement("div");

    message.className = "chart-empty-state";
    message.setAttribute("role", "alert");
    message.textContent = root?.dataset.widgetError ?? "";
    node.replaceChildren(message);
}

/**
 * Wire up the Place-of-birth / Recorded-residences / Place-of-death
 * tab-switcher rendered by the PlacesPanel partial. The server ships ALL three
 * panels in the DOM with `.is-active` toggled on the default; a click on a tab
 * swaps that flag + the wrapper's `data-view` attribute (which CSS reads to
 * recolour the accent). No widget re-instantiation — switching is purely a
 * class toggle.
 *
 * @param {ParentNode} root Document fragment to scan.
 */
function initPlacesPanelTabs(root) {
    const wraps = /** @type {NodeListOf<HTMLElement>} */ (
        root.querySelectorAll("[data-wt-stat-places]")
    );

    wraps.forEach((wrap) => {
        const tabs = /** @type {NodeListOf<HTMLElement>} */ (
            wrap.querySelectorAll(".wt-stat-places-tab")
        );
        const panels = /** @type {NodeListOf<HTMLElement>} */ (
            wrap.querySelectorAll(".wt-stat-places-panel")
        );
        tabs.forEach((tab) => {
            tab.addEventListener("click", () => {
                const targetView = tab.dataset.view;
                if (typeof targetView !== "string" || targetView === "") {
                    return;
                }
                tabs.forEach((other) => {
                    const isActive = other === tab;
                    other.classList.toggle("is-active", isActive);
                    other.setAttribute("aria-selected", isActive ? "true" : "false");
                });
                panels.forEach((panel) => {
                    panel.classList.toggle("is-active", panel.dataset.view === targetView);
                });
                wrap.dataset.view = targetView;
            });
        });
    });
}

/**
 * Parse a JSON-encoded dataset attribute, returning the fallback on missing or
 * unparsable input. Logs the parse error to the console so a corrupt payload is
 * debuggable but never breaks the render loop for sibling widgets.
 *
 * @param {string|undefined} raw      The serialised JSON string.
 * @param {*}                fallback Value returned when parse fails / input is empty.
 *
 * @returns {*}
 */
function parseJsonAttribute(raw, fallback) {
    if (raw === undefined || raw === "") {
        return fallback;
    }

    try {
        return JSON.parse(raw);
    } catch (error) {
        console.error("renderWidgets: unable to parse widget payload", error);
        return fallback;
    }
}

/**
 * Initialise Bootstrap popovers used by the "About this chart" info buttons.
 * Bootstrap ships with the webtrees vendor bundle and exposes itself on
 * `window.bootstrap`. getOrCreateInstance keeps the call idempotent across
 * re-renders.
 *
 * @param {ParentNode} root Document fragment to scan.
 */
function initPopovers(root) {
    // Bootstrap is not part of the page's typed globals — it rides in on the
    // webtrees vendor bundle and self-registers on `window.bootstrap`. Read it
    // through a cast rather than annotating the global Window type. (Bracket
    // access `window["bootstrap"]` would trip biome's useLiteralKeys, whose
    // auto-fix to `window.bootstrap` then fails tsc — the cast satisfies both.)
    const bootstrap = /** @type {{ Popover?: { getOrCreateInstance: Function } } | undefined } */ (
        /** @type {{ bootstrap?: unknown }} */ (window).bootstrap
    );

    // Optional-chain truthiness guard: skip cleanly when bootstrap is absent
    // (undefined OR null) or ships no Popover, rather than throwing — a plain
    // `bootstrap === undefined` first clause would still dereference a `null`
    // bootstrap in the second clause and throw.
    if (!bootstrap?.Popover) {
        return;
    }

    const { Popover } = bootstrap;

    root.querySelectorAll('.wt-statistics-chart [data-bs-toggle="popover"]').forEach((element) => {
        Popover.getOrCreateInstance(element, { container: "body" });
    });
}
