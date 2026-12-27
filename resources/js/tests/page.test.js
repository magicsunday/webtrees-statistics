/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

/**
 * @jest-environment jsdom
 */

import { afterEach, beforeEach, describe, expect, jest, test } from "@jest/globals";

import { startPage } from "../modules/page.js";
import { MAX_RETRIES } from "../modules/panel-loader.js";

/**
 * Let the promise chains of the loader settle.
 *
 * @returns {Promise<void>}
 */
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

/**
 * Take a step in the history and wait until the page has seen it.
 *
 * @param {() => void} go
 *
 * @returns {Promise<void>}
 */
const step = async (go) => {
    const seen = new Promise((resolve) => {
        window.addEventListener("hashchange", resolve, { once: true });
    });

    go();
    await seen;
    await settle();
};

describe("startPage", () => {
    /** @type {HTMLElement} */
    let root;

    /** @type {AbortController} */
    let listeners;

    beforeEach(() => {
        document.body.innerHTML = `
            <div data-load-error="Not loaded." data-load-retry="Try again" data-load-exhausted="Reload.">
                <div data-hero-url="/hero"><h1>Tree</h1><div class="wt-stat-hero-stats">…</div></div>
                <a class="wt-stat-nav-btn" href="#a" data-wt-href="/a"></a>
                <a class="wt-stat-nav-btn" href="#b" data-wt-href="/b"></a>
                <div id="a"><a class="nav-link" href="#inner"></a></div>
                <div id="b"></div>
            </div>`;
        root = /** @type {HTMLElement} */ (document.body.firstElementChild);

        // Stands in for Bootstrap, which announces the tab that a click opens and
        // stays silent on the tab that is already open.
        let active = null;

        for (const link of root.querySelectorAll("a")) {
            link.addEventListener("click", (event) => {
                event.preventDefault();

                if (active !== link) {
                    active = link;
                    link.dispatchEvent(new Event("show.bs.tab", { bubbles: true }));
                }
            });
        }

        // The page of a test must not react to the address of the next test.
        listeners = new AbortController();
        const listen = window.addEventListener.bind(window);

        jest.spyOn(window, "addEventListener").mockImplementation((type, listener) => {
            listen(type, listener, { signal: listeners.signal });
        });

        window.history.replaceState(null, "", "/chart");
        globalThis.fetch = jest.fn(async (url) => ({
            status: 200,
            headers: new Headers({ "X-Statistics-Content": "1" }),
            text: async () => `<p>${url}</p>`,
        }));
    });

    afterEach(() => {
        listeners.abort();
        jest.restoreAllMocks();
    });

    test("loads the header and the first tab", async () => {
        const onLoaded = jest.fn();

        startPage(root, onLoaded);
        await settle();

        expect(root.querySelector("[data-hero-url]")?.innerHTML).toBe("<p>/hero</p>");
        expect(document.getElementById("a")?.innerHTML).toBe("<p>/a</p>");
        expect(document.getElementById("b")?.innerHTML).toBe("");
        expect(onLoaded.mock.calls).toEqual([
            [root.querySelector("[data-hero-url]")],
            [document.getElementById("a")],
        ]);
    });

    test("keeps the title when the figures of the header fail", async () => {
        jest.spyOn(console, "error").mockImplementation(() => {});
        globalThis.fetch.mockResolvedValue({ status: 500, headers: new Headers() });

        startPage(root, jest.fn());
        await settle();

        expect(root.querySelector("h1")?.textContent).toBe("Tree");

        const figures = root.querySelector(".wt-stat-hero-stats");

        expect(figures?.querySelector("[role=alert] p")?.textContent).toBe("Not loaded.");
        expect(figures?.querySelector("[role=alert] button")?.textContent).toBe("Try again");

        for (let retry = 0; retry < MAX_RETRIES; retry += 1) {
            figures?.querySelector("button")?.click();
            await settle();
        }

        expect(figures?.querySelector("[role=alert]")?.textContent).toBe("Reload.");
    });

    test("shows the failure of a tab in the tab", async () => {
        jest.spyOn(console, "error").mockImplementation(() => {});
        globalThis.fetch.mockResolvedValue({ status: 500, headers: new Headers() });

        startPage(root, jest.fn());
        await settle();

        expect(document.querySelector("#a [role=alert] p")?.textContent).toBe("Not loaded.");
        expect(document.querySelector("#a [role=alert] button")?.textContent).toBe("Try again");
    });

    test("opens the tab that the address names", async () => {
        window.history.replaceState(null, "", "/chart#tab-b");

        startPage(root, jest.fn());
        await settle();

        expect(globalThis.fetch.mock.calls.map(([url]) => url)).toEqual(["/hero", "/b"]);
        expect(document.getElementById("b")?.innerHTML).toBe("<p>/b</p>");
    });

    test.each(["#tab-'][x", "#tab-unknown"])(
        "opens the first tab for the address %s",
        async (hash) => {
            window.history.replaceState(null, "", `/chart${hash}`);

            startPage(root, jest.fn());
            await settle();

            expect(document.getElementById("a")?.innerHTML).toBe("<p>/a</p>");
            expect(window.location.hash).toBe("#tab-a");
        },
    );

    test("adds a history entry only for a tab that the reader opens", () => {
        const before = window.history.length;

        startPage(root, jest.fn());

        expect(window.location.hash).toBe("#tab-a");
        expect(window.history.length).toBe(before);

        root.querySelectorAll("a")[1].click();

        expect(window.location.hash).toBe("#tab-b");
        expect(window.history.length).toBe(before + 1);
    });

    test("follows a step back without a new history entry", async () => {
        startPage(root, jest.fn());
        await step(() => root.querySelectorAll("a")[1].click());

        const shown = [];
        root.addEventListener("show.bs.tab", (event) => {
            shown.push(event.target.getAttribute("href"));
        });
        const length = window.history.length;

        await step(() => window.history.back());

        expect(shown).toEqual(["#a"]);
        expect(window.location.hash).toBe("#tab-a");
        expect(window.history.length).toBe(length);

        // An entry added by the step back would have replaced the next one.
        await step(() => window.history.forward());

        expect(shown).toEqual(["#a", "#b"]);
        expect(window.location.hash).toBe("#tab-b");
    });

    test("stays on the tab when the address changes to another place of the page", async () => {
        startPage(root, jest.fn());
        await step(() => root.querySelectorAll("a")[1].click());

        const shown = jest.fn();
        root.addEventListener("show.bs.tab", shown);

        await step(() => {
            window.location.hash = "#content";
        });

        expect(shown).not.toHaveBeenCalled();
    });

    test("ignores a tab inside the content of a tab", () => {
        startPage(root, jest.fn());

        root.querySelector(".nav-link")?.dispatchEvent(new Event("show.bs.tab", { bubbles: true }));

        expect(window.location.hash).toBe("#tab-a");
    });
});
