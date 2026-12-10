/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file distributed with this source code.
 */

/**
 * @typedef {{playEntry?: () => void}|null|undefined} Revealable
 */

/**
 * @typedef {object} RevealController
 *
 * @property {boolean}                                      enabled    Whether entrances are held until the card is seen.
 * @property {(node: Element, instance: Revealable) => void} queue      Collect a widget drawn in the synchronous pass.
 * @property {() => void}                                    flush      Reveal or arm every queued widget.
 * @property {(node: Element, instance: Revealable) => void} revealLate Reveal or arm a widget that resolved later.
 * @property {() => void}                                    disconnect Drop the observer and the reduced-motion listener.
 */

/**
 * Play a widget's held entrance if it exposes one. Idempotent, because
 * BaseWidget clears the stored entry after the first call.
 *
 * @param {Revealable} instance
 *
 * @returns {void}
 */
function playEntry(instance) {
    if (instance !== null && instance !== undefined && typeof instance.playEntry === "function") {
        instance.playEntry();
    }
}

/**
 * Reveal-on-scroll for the widgets of one render pass. Every widget is drawn up
 * front, in the DOM immediately (print, in-page search), with animated
 * entrances held at their initial keyframe. A card already within the viewport
 * plays its entrance right away, an off-screen card waits for an
 * IntersectionObserver to reveal it once it scrolls a quarter into view. Eager
 * draw keeps the layout stable, because each chart sizes itself on draw. The
 * gating is off under reduced motion (no entrance to gate) and without
 * IntersectionObserver (older browser, jsdom), where the entrance plays inline
 * on draw.
 *
 * @returns {RevealController}
 */
export function createRevealController() {
    const motionQuery =
        typeof window.matchMedia === "function"
            ? window.matchMedia("(prefers-reduced-motion: reduce)")
            : null;

    if (motionQuery?.matches === true || typeof IntersectionObserver === "undefined") {
        return {
            enabled: false,
            queue: () => {},
            flush: () => {},
            revealLate: () => {},
            disconnect: () => {},
        };
    }

    // node -> instance for cards whose entrance is held. A Map (not a WeakMap)
    // so a late reduced-motion toggle can fast-forward the still-held entries.
    /** @type {Map<Element, Revealable>} */
    const held = new Map();
    /** @type {Array<{node: Element, instance: Revealable}>} */
    const pending = [];
    const observer = new IntersectionObserver(
        (entries, obs) => {
            entries.forEach((entry) => {
                if (entry.isIntersecting === false) {
                    return;
                }

                // One-shot per node: stop watching, then play (no re-draw).
                obs.unobserve(entry.target);
                playEntry(held.get(entry.target));
                held.delete(entry.target);
            });
        },
        // Negative bottom margin pulls the trigger line a quarter up from the
        // viewport bottom, so an off-screen card animates once its top edge is a
        // quarter of the way up, not at the first sliver.
        { rootMargin: "0px 0px -25% 0px", threshold: 0 },
    );
    // Latched once the machinery is retired, by a late reduced-motion switch or
    // by disconnect(). The async world-map resolves after the render returned,
    // so it must check this before touching the disconnected observer.
    let retired = false;

    /**
     * Play the entrance now if the card is already visible, above the fold or
     * sitting in the bottom band of a short page that cannot scroll the trigger
     * line into reach (it would stay invisible forever), else defer to the
     * observer.
     *
     * @param {Element}    node
     * @param {Revealable} instance
     *
     * @returns {void}
     */
    const revealWhenSeen = (node, instance) => {
        const rect = node.getBoundingClientRect();
        if (rect.top < window.innerHeight && rect.bottom > 0) {
            playEntry(instance);
            return;
        }

        held.set(node, instance);
        observer.observe(node);
    };

    /**
     * A reduced-motion preference that arrives after render fast-forwards every
     * held entrance and stops arming new reveals, so the setting takes effect
     * without a navigation. Turning it back off is ignored, since drawn cards
     * keep the path they were assigned.
     *
     * @param {MediaQueryListEvent} event
     *
     * @returns {void}
     */
    const onMotionPreferenceChange = (event) => {
        if (event.matches !== true) {
            return;
        }

        retired = true;
        held.forEach((instance) => {
            playEntry(instance);
        });
        held.clear();
        observer.disconnect();

        // One-shot: drop this listener so its closure can be collected.
        if (motionQuery !== null && typeof motionQuery.removeEventListener === "function") {
            motionQuery.removeEventListener("change", onMotionPreferenceChange);
        }
    };

    if (motionQuery !== null && typeof motionQuery.addEventListener === "function") {
        motionQuery.addEventListener("change", onMotionPreferenceChange);
    }

    return {
        enabled: true,
        queue: (node, instance) => {
            pending.push({ node, instance });
        },
        // Run after all draws, so the getBoundingClientRect reads batch into a
        // single layout flush instead of forcing a reflow per widget.
        flush: () => {
            pending.forEach(({ node, instance }) => {
                revealWhenSeen(node, instance);
            });
        },
        revealLate: (node, instance) => {
            // A retired machinery would resurface the card through the animated
            // path and leak a held reference, so the entrance plays inline.
            if (retired) {
                playEntry(instance);
                return;
            }

            revealWhenSeen(node, instance);
        },
        disconnect: () => {
            retired = true;
            observer.disconnect();
            held.clear();

            if (motionQuery !== null && typeof motionQuery.removeEventListener === "function") {
                motionQuery.removeEventListener("change", onMotionPreferenceChange);
            }
        },
    };
}
