/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file distributed with this source code.
 */

const WIDTH_THRESHOLD = 2;
const RESIZE_DELAY = 80;

/**
 * @typedef {{
 *     layoutWidth: number,
 *     notifiedWidth: number,
 *     relayout: () => void,
 *     timer: number|undefined
 * }} ObservedSankey
 */

/**
 * Use the same host width the widget draws from. A single observer is shared
 * by all compatible Sankeys in the tab; current chart-lib bundles without
 * the relayout capability don't allocate it.
 *
 * @returns {{observe: (node: HTMLElement, widget: unknown) => void, disconnect: () => void}}
 */
export function createSankeyRelayoutController() {
    /** @type {Map<Element, ObservedSankey>} */
    const observed = new Map();
    /** @type {ResizeObserver|undefined} */
    let observer;

    /**
     * @param {Element} node
     * @param {ObservedSankey} state
     */
    const release = (node, state) => {
        window.clearTimeout(state.timer);
        observer?.unobserve(node);
        observed.delete(node);
    };

    /** @param {ResizeObserverEntry[]} entries */
    const onResize = (entries) => {
        for (const { target } of entries) {
            const state = observed.get(target);
            if (state === undefined) {
                continue;
            }

            if (!target.isConnected) {
                release(target, state);
                continue;
            }

            const width = target.clientWidth;
            if (width === state.notifiedWidth) {
                continue;
            }

            state.notifiedWidth = width;
            window.clearTimeout(state.timer);
            state.timer = undefined;
            if (width === 0 || Math.abs(width - state.layoutWidth) < WIDTH_THRESHOLD) {
                continue;
            }

            state.timer = window.setTimeout(() => {
                state.timer = undefined;
                if (!target.isConnected) {
                    release(target, state);
                    return;
                }

                const currentWidth = target.clientWidth;
                if (
                    currentWidth !== 0 &&
                    Math.abs(currentWidth - state.layoutWidth) >= WIDTH_THRESHOLD
                ) {
                    state.layoutWidth = currentWidth;
                    state.relayout();
                }
            }, RESIZE_DELAY);
        }
    };

    return {
        observe(node, widget) {
            if (
                !node.isConnected ||
                typeof window.ResizeObserver !== "function" ||
                widget === null ||
                typeof widget !== "object" ||
                !("relayout" in widget) ||
                typeof widget.relayout !== "function"
            ) {
                return;
            }

            const { relayout } = widget;
            const width = node.clientWidth;
            observed.set(node, {
                layoutWidth: width,
                notifiedWidth: width,
                relayout: () => relayout.call(widget),
                timer: undefined,
            });

            observer ??= new window.ResizeObserver(onResize);
            observer.observe(node);
        },
        disconnect() {
            observer?.disconnect();
            observer = undefined;
            for (const { timer } of observed.values()) {
                window.clearTimeout(timer);
            }
            observed.clear();
        },
    };
}
