/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file distributed with this source code.
 */

import { readFileSync } from "node:fs";

import { afterEach, beforeEach, describe, expect, jest, test } from "@jest/globals";

const template = readFileSync(
    new URL("../../views/modules/statistics-chart/page.phtml", import.meta.url),
    "utf8",
);
const source = template.match(/<script>\s*('use strict';[\s\S]*?)<\/script>/u)?.[1];

if (source === undefined) {
    throw new Error("The statistics tab script is missing");
}

const runTabScript = new Function("window", "document", "$", source);

/**
 * Drive the actual view script, substituting only the host's Bootstrap tab
 * events and HTTP transport.
 */
function openStatistics(hash = "") {
    document.body.innerHTML = `
        <div id="statistics-tabs"
             data-tab-error-message="Tab unavailable"
             data-tab-retry-message="Retry">
            <a class="nav-link" data-bs-toggle="tab" data-wt-href="/first" href="#tab-first">First</a>
            <a class="nav-link" data-bs-toggle="tab" data-wt-href="/second" href="#tab-second">Second</a>
            <div id="tab-first"></div>
            <div id="tab-second"></div>
        </div>
    `;
    window.history.replaceState(null, "", "#");
    window.history.replaceState(null, "", hash || "#");

    const links = Array.from(document.querySelectorAll(".nav-link"));
    for (const link of links) {
        link.addEventListener("click", (event) => {
            event.preventDefault();
            link.dispatchEvent(new Event("show.bs.tab"));
            link.dispatchEvent(new Event("shown.bs.tab"));
        });
    }

    const disconnect = jest.fn();
    const renderWidgets = jest.fn(() => ({ disconnect }));
    window.WebtreesStatistic = { renderWidgets };
    const requests = [];

    function jQuery(target) {
        const elements = typeof target === "string" ? document.querySelectorAll(target) : [target];
        return {
            on(event, handler) {
                for (const element of elements) {
                    element.addEventListener(event, handler);
                }
            },
            // Emulate the old host path as well, so these assertions can run
            // against the pre-change view and fail on its behavior.
            load(url, callback) {
                const pane = elements[0];
                requests.push({
                    options: { url },
                    resolve(html) {
                        pane.innerHTML = html;
                        callback.call(pane, html, "success", { status: 200 });
                    },
                    reject(code, status) {
                        callback.call(pane, "host error", status, { status: code });
                    },
                });
            },
        };
    }

    jQuery.ajax = (options) => {
        const request = { options };
        requests.push(request);
        return {
            done(callback) {
                request.resolve = callback;
                return this;
            },
            fail(callback) {
                request.reject = (code, status) => callback({ status: code }, status);
                return this;
            },
        };
    };

    runTabScript(window, document, jQuery);

    return {
        requests,
        renderWidgets,
        disconnect,
        links,
        firstPane: document.getElementById("tab-first"),
    };
}

describe("statistics tab loading", () => {
    beforeEach(() => {
        jest.spyOn(console, "error").mockImplementation(() => {});
    });

    afterEach(() => {
        jest.restoreAllMocks();
        delete window.WebtreesStatistic;
        document.body.replaceChildren();
        window.history.replaceState(null, "", "#");
    });

    test.each([
        { code: 403, status: "error" },
        { code: 500, status: "error" },
        { code: 0, status: "timeout" },
        { code: 0, status: "error" },
    ])("handles HTTP $code ($status) locally and recovers on retry", ({ code, status }) => {
        const { requests, firstPane, renderWidgets } = openStatistics();

        requests[0].reject(code, status);

        expect(firstPane.querySelector('[role="alert"]')?.textContent).toBe("Tab unavailableRetry");
        expect(firstPane.textContent).not.toContain("host error");
        expect(firstPane.hasAttribute("aria-busy")).toBe(false);
        expect(renderWidgets).not.toHaveBeenCalled();
        expect(requests[0].options.timeout).toBeGreaterThan(0);

        firstPane.querySelector("button").click();
        expect(requests).toHaveLength(2);
        expect(requests[1].options.url).toBe("/first");
        expect(firstPane.getAttribute("aria-busy")).toBe("true");

        requests[1].resolve("<p>Loaded statistics</p>");

        expect(firstPane.textContent).toBe("Loaded statistics");
        expect(firstPane.querySelector('[role="alert"]')).toBeNull();
        expect(renderWidgets).toHaveBeenCalledWith(firstPane);
    });

    test("exhausts the retry after one failure without retrying on tab navigation", () => {
        const { requests, links, firstPane } = openStatistics();
        requests[0].reject(500, "error");
        firstPane.querySelector("button").click();
        requests[1].reject(500, "error");
        links[0].click();

        expect(requests).toHaveLength(2);
        expect(firstPane.querySelector("button")).toBeNull();
        expect(firstPane.textContent).toBe("Tab unavailable");
    });

    test("falls back to the first tab for a fragment that does not name a tab", () => {
        const { requests } = openStatistics("#unknown-statistics-tab");

        expect(requests).toHaveLength(1);
        expect(requests[0].options.url).toBe("/first");
    });

    test("activates the bookmarked prefixed tab", () => {
        const { requests } = openStatistics("#tab-tab-second");

        expect(requests).toHaveLength(1);
        expect(requests[0].options.url).toBe("/second");
    });

    test("keeps successfully loaded panes and distinguishes an empty response", () => {
        const { requests, firstPane, renderWidgets, disconnect, links } = openStatistics();
        requests[0].resolve("");
        links[1].click();
        requests[1].resolve("<p>Second tab</p>");
        links[0].click();

        expect(firstPane.querySelector('[role="alert"]')).toBeNull();
        expect(requests).toHaveLength(2);
        expect(renderWidgets).toHaveBeenCalledTimes(2);
        expect(disconnect).not.toHaveBeenCalled();
    });
});
