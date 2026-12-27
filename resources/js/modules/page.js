/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

import { loadPanel } from "./panel-loader.js";

/** Selector of the links in the tab navigation. */
const TAB_LINK_SELECTOR = ".wt-stat-nav-btn";

/**
 * Returns the URL fragment that names a tab. The prefix keeps it different from
 * the id of the pane, otherwise the browser would scroll to the pane.
 *
 * @param {Element} link The link of the tab.
 *
 * @returns {string}
 */
function fragmentOf(link) {
    return `#tab-${(link.getAttribute("href") ?? "").slice(1)}`;
}

/**
 * Find the tab link that the fragment of the address names. The fragment is
 * compared and never becomes part of a selector, so a malformed one cannot
 * throw.
 *
 * @param {HTMLElement[]} links
 *
 * @returns {HTMLElement|undefined}
 */
function linkOfAddress(links) {
    return links.find((link) => fragmentOf(link) === window.location.hash);
}

/**
 * Start the page: load the header, load each tab when it is shown and keep the
 * tab and the address in step. A tab that the reader opens becomes an entry of
 * the browser history, and back and forward open the tab that the address
 * names. The first tab replaces the entry of the page instead, so that back
 * leaves the page.
 *
 * @param {HTMLElement}                  root     The root element of the page.
 * @param {(panel: HTMLElement) => void} onLoaded Called with the filled header and each filled tab pane.
 *
 * @returns {void}
 */
export function startPage(root, onLoaded) {
    const messages = {
        error: root.dataset.loadError ?? "",
        retry: root.dataset.loadRetry ?? "",
        exhausted: root.dataset.loadExhausted ?? "",
    };
    const header = /** @type {HTMLElement|null} */ (root.querySelector("[data-hero-url]"));

    if (header !== null) {
        void loadPanel(header, header.dataset.heroUrl ?? "", {
            messages,
            onLoaded,
            failureHost: header.querySelector(".wt-stat-hero-stats"),
        });
    }

    const links = /** @type {HTMLElement[]} */ (
        Array.from(root.querySelectorAll(TAB_LINK_SELECTOR))
    );

    root.addEventListener("show.bs.tab", (event) => {
        const link = links.find((candidate) => candidate === event.target);

        if (link === undefined) {
            return;
        }

        // Written before the pane fades in. Written after it, a second step back
        // during the fade would find another tab in the address and add an entry.
        // The same fragment again adds none.
        window.location.hash = fragmentOf(link);

        const pane = document.getElementById((link.getAttribute("href") ?? "").slice(1));

        if (pane !== null) {
            void loadPanel(pane, link.dataset.wtHref ?? "", { messages, onLoaded });
        }
    });

    window.addEventListener("hashchange", () => linkOfAddress(links)?.click());

    const first = linkOfAddress(links) ?? links[0];

    if (first !== undefined) {
        window.history.replaceState(window.history.state, "", fragmentOf(first));
        first.click();
    }
}
