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

import { loadPanel, requestMarkup } from "../modules/panel-loader.js";

const messages = { error: "Not loaded.", retry: "Try again", exhausted: "Reload the page." };

/**
 * Let the promise chains of the loader settle.
 *
 * @returns {Promise<void>}
 */
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

describe("requestMarkup", () => {
    test("returns the markup of a response with the mark of the module", async () => {
        const fetchImpl = jest.fn(async () => ({
            status: 200,
            headers: new Headers({ "X-Statistics-Content": "1" }),
            text: async () => "<p>tab</p>",
        }));

        await expect(requestMarkup("/tab", fetchImpl)).resolves.toBe("<p>tab</p>");
        expect(fetchImpl.mock.calls[0][0]).toBe("/tab");
    });

    test.each([
        ["an error page", 500],
        ["a refused access", 403],
        ["the output of a fatal error or a login page", 200],
    ])("rejects %s", async (_name, status) => {
        const fetchImpl = async () => ({
            ok: status === 200,
            status,
            headers: new Headers(),
            text: async () => "<p>error</p>",
        });

        await expect(requestMarkup("/tab", fetchImpl)).rejects.toThrow(String(status));
    });

    test("rejects when the network fails", async () => {
        const fetchImpl = async () => {
            throw new TypeError("network failure");
        };

        await expect(requestMarkup("/tab", fetchImpl)).rejects.toThrow("network failure");
    });

    test("waits two minutes", async () => {
        const timeout = jest.spyOn(AbortSignal, "timeout");
        const fetchImpl = async () => ({
            status: 200,
            headers: new Headers({ "X-Statistics-Content": "1" }),
            text: async () => "",
        });

        await requestMarkup("/tab", fetchImpl);

        expect(timeout.mock.calls).toEqual([[120000]]);
        timeout.mockRestore();
    });

    test("rejects when the response outlasts the time limit", async () => {
        const fetchImpl = (_url, init) =>
            new Promise((_resolve, reject) => {
                init.signal.addEventListener("abort", () => reject(new Error("aborted")));
            });

        await expect(requestMarkup("/tab", fetchImpl, 10)).rejects.toThrow("aborted");
    });

    test("rejects when the body outlasts the time limit", async () => {
        const fetchImpl = async (_url, init) => ({
            status: 200,
            headers: new Headers({ "X-Statistics-Content": "1" }),
            text: () =>
                new Promise((_resolve, reject) => {
                    init.signal.addEventListener("abort", () => reject(new Error("aborted")));
                }),
        });

        await expect(requestMarkup("/tab", fetchImpl, 10)).rejects.toThrow("aborted");
    });
});

describe("loadPanel", () => {
    /** @type {HTMLElement} */
    let panel;

    beforeEach(() => {
        panel = document.createElement("div");
        document.body.append(panel);
        jest.spyOn(console, "error").mockImplementation(() => {});
    });

    afterEach(() => {
        jest.restoreAllMocks();
        document.body.replaceChildren();
    });

    test("fills the panel and hands it over", async () => {
        const onLoaded = jest.fn();

        await loadPanel(panel, "/tab", { messages, onLoaded, request: async () => "<p>tab</p>" });

        expect(panel.innerHTML).toBe("<p>tab</p>");
        expect(onLoaded).toHaveBeenCalledWith(panel);
    });

    test("is busy only while the request runs", async () => {
        const loading = loadPanel(panel, "/tab", { messages, request: async () => "" });

        expect(panel.getAttribute("aria-busy")).toBe("true");
        await loading;
        expect(panel.hasAttribute("aria-busy")).toBe(false);
    });

    test("requests the content once, also when it is asked for again", async () => {
        const request = jest.fn(async () => "<p>tab</p>");
        const options = { messages, request };
        const first = loadPanel(panel, "/tab", options);

        await loadPanel(panel, "/tab", options);
        await first;
        await loadPanel(panel, "/tab", options);

        expect(request).toHaveBeenCalledTimes(1);
    });

    test("shows a failure with a retry that recovers", async () => {
        const request = jest
            .fn()
            .mockRejectedValueOnce(new Error("HTTP 500"))
            .mockResolvedValueOnce("<p>tab</p>");
        const onLoaded = jest.fn();

        await loadPanel(panel, "/tab", { messages, onLoaded, request });

        expect(panel.querySelector("[role=alert] p")?.textContent).toBe(messages.error);
        expect(panel.hasAttribute("aria-busy")).toBe(false);
        expect(onLoaded).not.toHaveBeenCalled();

        panel.querySelector("button")?.click();
        expect(panel.getAttribute("aria-busy")).toBe("true");
        await settle();

        expect(panel.innerHTML).toBe("<p>tab</p>");
        expect(panel.hasAttribute("aria-busy")).toBe(false);
        expect(onLoaded.mock.calls).toEqual([[panel]]);
        expect(request.mock.calls).toEqual([["/tab"], ["/tab"]]);
    });

    test("keeps the message of a failed panel when it is asked for again", async () => {
        const request = jest.fn().mockRejectedValue(new Error("HTTP 500"));
        const options = { messages, request };

        await loadPanel(panel, "/tab", options);
        panel.querySelector("button")?.click();
        await settle();

        const message = panel.innerHTML;

        await loadPanel(panel, "/tab", options);

        expect(request).toHaveBeenCalledTimes(2);
        expect(panel.innerHTML).toBe(message);
    });

    test("withdraws the retry after the third one failed", async () => {
        const request = jest.fn().mockRejectedValue(new Error("HTTP 500"));

        await loadPanel(panel, "/tab", { messages, request });

        for (let retry = 0; retry < 3; retry += 1) {
            expect(panel.querySelector("[role=alert]")?.textContent).toBe(
                messages.error + messages.retry,
            );
            panel.querySelector("button")?.click();
            await settle();
        }

        expect(request).toHaveBeenCalledTimes(4);
        expect(panel.querySelector("button")).toBeNull();
        expect(panel.querySelector("[role=alert]")?.textContent).toBe(messages.exhausted);
    });

    test("puts the placeholder back while a retry runs", async () => {
        panel.innerHTML = "<h1>Title</h1><p>…</p>";

        const failureHost = /** @type {HTMLElement} */ (panel.querySelector("p"));
        const request = jest
            .fn()
            .mockRejectedValueOnce(new Error("HTTP 500"))
            .mockReturnValueOnce(new Promise(() => {}));

        await loadPanel(panel, "/hero", { messages, failureHost, request });

        expect(panel.querySelector("h1")?.textContent).toBe("Title");
        expect(failureHost.querySelector("[role=alert]")).not.toBeNull();

        failureHost.querySelector("button")?.click();

        expect(panel.innerHTML).toBe("<h1>Title</h1><p>…</p>");
    });
});
