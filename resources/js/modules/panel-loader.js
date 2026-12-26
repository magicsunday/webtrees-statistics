/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

/**
 * Lazy loading of the parts of the page that the server renders on their own:
 * the page header and the tabs. A failed request leaves a message with a
 * bounded number of retries in the panel, which is distinct from the
 * empty-data state of a widget.
 */

/**
 * How long a request may take before it counts as failed, in milliseconds. A
 * large tree needs far longer than an ordinary one.
 */
export const REQUEST_TIMEOUT_MS = 120000;

/**
 * The response header that marks a completely rendered panel, set by
 * `Module::ajaxResponse()`.
 */
const CONTENT_HEADER = "X-Statistics-Content";

/** How often the viewer may retry a failed panel before the retry is withdrawn. */
export const MAX_RETRIES = 3;

/**
 * @typedef {object} LoadMessages
 *
 * @property {string} error     Shown when the panel could not be loaded.
 * @property {string} retry     Label of the retry button.
 * @property {string} exhausted Shown when every retry failed.
 */

/**
 * @typedef {object} LoadOptions
 *
 * @property {LoadMessages}                     messages      Translated failure texts.
 * @property {(panel: HTMLElement) => void}     [onLoaded]    Called with the filled panel.
 * @property {Element|null}                     [failureHost] Element that shows a failure, the panel by default.
 * @property {(url: string) => Promise<string>} [request]     Fetches the markup.
 */

/**
 * Fetch the markup of one panel. Rejects on a network failure, on a timeout and
 * on a response that lacks the mark of the module.
 *
 * The status alone does not tell a failure. A fatal error of PHP can end with
 * status 200, and so does the login page that a redirect leads to.
 *
 * @param {string}       url
 * @param {typeof fetch} [fetchImpl]
 * @param {number}       [timeoutMs]
 *
 * @returns {Promise<string>}
 */
export async function requestMarkup(url, fetchImpl = fetch, timeoutMs = REQUEST_TIMEOUT_MS) {
    const response = await fetchImpl(url, {
        signal: AbortSignal.timeout(timeoutMs),
    });

    if (!response.headers.has(CONTENT_HEADER)) {
        throw new Error(`No content of the module, HTTP status ${response.status}`);
    }

    return response.text();
}

/**
 * Load a panel. A panel that was asked for before is left alone, so showing a
 * tab again never triggers a second request. After a failure only the button of
 * the message does.
 *
 * @param {HTMLElement} panel
 * @param {string}      url
 * @param {LoadOptions} options
 * @param {number}      [attempt] Retries already used, internal.
 *
 * @returns {Promise<void>}
 */
export async function loadPanel(panel, url, options, attempt = 0) {
    if (panel.dataset.state !== undefined) {
        return;
    }

    panel.dataset.state = "loading";
    panel.setAttribute("aria-busy", "true");

    let markup;

    try {
        markup = await (options.request ?? requestMarkup)(url);
    } catch (error) {
        console.error("loadPanel: the request failed", url, error);

        panel.dataset.state = "failed";
        panel.removeAttribute("aria-busy");
        showFailure(options.failureHost ?? panel, options.messages, attempt, () => {
            delete panel.dataset.state;
            void loadPanel(panel, url, options, attempt + 1);
        });

        return;
    }

    panel.innerHTML = markup;
    panel.dataset.state = "loaded";
    panel.removeAttribute("aria-busy");
    options.onLoaded?.(panel);
}

/**
 * Replace the content of an element by the failure message and, while retries
 * are left, a button that puts the content back and starts the next attempt.
 *
 * @param {Element}      host
 * @param {LoadMessages} messages
 * @param {number}       attempt  Retries already used.
 * @param {() => void}   retry
 *
 * @returns {void}
 */
function showFailure(host, messages, attempt, retry) {
    const canRetry = attempt < MAX_RETRIES;
    const content = Array.from(host.childNodes);
    const box = document.createElement("div");
    const text = document.createElement("p");

    box.className = "wt-stat-load-error";
    box.setAttribute("role", "alert");
    text.textContent = canRetry ? messages.error : messages.exhausted;
    box.append(text);

    if (canRetry) {
        const button = document.createElement("button");

        button.type = "button";
        button.className = "btn btn-outline-secondary btn-sm";
        button.textContent = messages.retry;
        button.addEventListener("click", () => {
            host.replaceChildren(...content);
            retry();
        });
        box.append(button);
    }

    host.replaceChildren(box);
}
