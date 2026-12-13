import { Alpine } from '../../vendor/livewire/livewire/dist/livewire.esm';

const PIN_DISTANCE = 80;
const PAGE_SIZE = 50;
const THROTTLE_MS = 1000;
const LIMITED_PAUSE_MS = 5000;
const RESET_SPREAD_MS = 10000;
const BACKSTOP_MS = 5 * 60 * 1000;

// Message IDs go past Number.MAX_SAFE_INTEGER, so they stay strings from data-message-id to the server and back.
const SNOWFLAKE = /^[1-9][0-9]{16,18}$/;

function fragment(html) {
    const template = document.createElement('template');
    template.innerHTML = html;
    return template.content;
}

// Backs the Discord thread panel on mod pages. Signals on the thread's private channel carry message IDs only; the
// panel fetches the HTML through the Livewire component, which checks access again on every call.
Alpine.data('discordThreadPanel', ({ threadId }) => {
    const channelName = `discord-thread.${threadId}`;
    const pending = new Set();
    // Sent with version 0, which the server always renders again.
    const forced = new Set();

    let list = null;
    let observer = null;
    let atStart = true;
    let loadingOlder = false;
    let pinned = true;
    let subscribed = false;
    let dropped = false;
    let newestPage = false;
    let throttle = null;
    let trailing = false;
    let paused = false;
    let reconcilePause = null;
    let olderPause = null;
    let resetTimer = null;
    let backstop = null;
    let connection = null;
    let onStateChange = null;
    let onNavigating = null;
    let stopIntercept = null;

    const find = (id) => (SNOWFLAKE.test(id) ? list?.querySelector(`[data-message-id="${id}"]`) : null);
    // The next message takes its header and day divider from this one, and replies quote it. The server can't work
    // these out for a deleted message, so the panel asks for them by ID.
    const dependants = (id) => {
        if (!SNOWFLAKE.test(id) || !list) {
            return [];
        }

        const next = find(id)?.nextElementSibling;
        return [...(next?.dataset.messageId ? [next] : []), ...list.querySelectorAll(`[data-reply-to="${id}"]`)].map(
            (el) => el.dataset.messageId,
        );
    };
    // A backfill signals every page it stores. A page older than everything loaded matters only to replies quoting it,
    // and the panel renders it fresh from the server when the reader scrolls up to it.
    const beforeLoaded = (id) => {
        const oldest = list?.querySelector('[data-message-id]')?.dataset.messageId;
        return oldest !== undefined && SNOWFLAKE.test(id) && BigInt(id) < BigInt(oldest);
    };
    const nearBottom = () => list.scrollHeight - list.scrollTop - list.clientHeight <= PIN_DISTANCE;
    const replace = (changed) => {
        Object.entries(changed).forEach(([id, html]) => find(id)?.replaceWith(fragment(html)));
    };

    return {
        init() {
            onNavigating = () => window.Echo?.leave(channelName);
            document.addEventListener('livewire:navigating', onNavigating);

            // Livewire answers a failed call with its error overlay or a "page expired" prompt, which background calls
            // nobody clicked must not open. A failed call means the panel can't be served any more, so it closes.
            stopIntercept = this.$wire.$interceptRequest(({ onError }) =>
                onError(({ preventDefault }) => {
                    preventDefault();
                    this.close();
                }),
            );

            backstop = setInterval(() => {
                if (document.visibilityState === 'visible') {
                    this.checkNewestPage();
                }
            }, BACKSTOP_MS);

            if (!window.Echo) {
                return;
            }

            window.Echo.private(channelName)
                .subscribed(() => {
                    // Pusher subscribes again after every reconnect. Those are covered by the spread-out reset below.
                    if (!subscribed) {
                        subscribed = true;
                        this.checkNewestPage();
                    }
                })
                .error(() => this.$wire.$refresh())
                .listen('.changed', (event) => this.queue(Array.isArray(event.ids) ? event.ids : []))
                .listen('.thread', () => this.$wire.$refresh())
                .listen('.resync', () => this.resetSoon());

            connection = window.Echo.connector.pusher.connection;
            onStateChange = ({ previous, current }) => {
                if (previous === 'connected') {
                    dropped = true;
                } else if (current === 'connected' && dropped) {
                    dropped = false;
                    this.resetSoon();
                }
            };
            connection.bind('state_change', onStateChange);
        },

        destroy() {
            window.Echo?.leave(channelName);
            connection?.unbind('state_change', onStateChange);
            document.removeEventListener('livewire:navigating', onNavigating);
            // The remover splices by index, so a second call would drop another interceptor.
            stopIntercept?.();
            stopIntercept = null;
            clearInterval(backstop);
            clearTimeout(throttle);
            clearTimeout(reconcilePause);
            clearTimeout(olderPause);
            clearTimeout(resetTimer);
            observer?.disconnect();
            list = null;
        },

        close() {
            this.destroy();
            this.$wire.$el.hidden = true;
        },

        // Runs for the first list and again for the fresh list every resetList() renders.
        attach(el) {
            list = el;
            atStart = el.dataset.atStart === 'true';
            loadingOlder = false;
            clearTimeout(olderPause);

            el.scrollTop = el.scrollHeight;
            pinned = true;
            el.addEventListener(
                'scroll',
                () => {
                    pinned = nearBottom();
                },
                { passive: true },
            );

            // Images load after the first scroll to the bottom and push the newest message out of view.
            el.addEventListener(
                'load',
                () => {
                    if (pinned) {
                        el.scrollTop = el.scrollHeight;
                    }
                },
                true,
            );

            observer?.disconnect();
            observer = new IntersectionObserver(
                (entries) => {
                    if (entries.some((entry) => entry.isIntersecting)) {
                        this.loadOlder();
                    }
                },
                { root: el, rootMargin: '200px 0px 0px 0px' },
            );
            observer.observe(el.querySelector('[data-sentinel]'));

            // Back/forward restores the list with the older pages it had loaded, which the newest-page checks never
            // look at again.
            if (el.querySelectorAll('[data-message-id]').length > PAGE_SIZE) {
                this.$wire.resetList();
            }
        },

        queue(ids) {
            let relevant = false;
            ids.map(String).forEach((id) => {
                if (find(id)) {
                    pending.add(id);
                }
                const affected = dependants(id);
                affected.forEach((dependant) => forced.add(dependant));
                relevant ||= affected.length > 0 || !beforeLoaded(id);
            });

            if (relevant) {
                this.schedule();
            }
        },

        checkNewestPage() {
            newestPage = true;
            this.schedule();
        },

        schedule() {
            // The timer that ends a limited pause sends everything queued in the meantime.
            if (paused) {
                return;
            }

            if (throttle) {
                trailing = true;
                return;
            }

            this.flush();
        },

        flush() {
            const ids = [...pending];
            const neighbours = [...forced];
            const page = newestPage;
            pending.clear();
            forced.clear();
            newestPage = false;
            this.reconcile(ids, neighbours, page);

            throttle = setTimeout(() => {
                throttle = null;
                if (trailing) {
                    trailing = false;
                    this.schedule();
                }
            }, THROTTLE_MS);
        },

        async reconcile(ids, neighbours, page) {
            const target = list;
            if (!target) {
                return;
            }

            const loaded = [...target.querySelectorAll('[data-message-id]')];
            // An empty list is waiting for the bot's first page, which a reset renders whole.
            if (!loaded.length) {
                this.$wire.resetList();
                return;
            }

            const checked = new Set([
                ...(page ? loaded.slice(-PAGE_SIZE) : []),
                ...[...ids, ...neighbours].map(find).filter(Boolean),
            ]);
            const versions = Object.fromEntries(
                [...checked].map((el) => [
                    el.dataset.messageId,
                    neighbours.includes(el.dataset.messageId) ? 0 : Number(el.dataset.version),
                ]),
            );
            const newestId = loaded.at(-1).dataset.messageId;

            const result = await this.$wire.reconcile(newestId, versions).catch(() => null);
            if (target !== list) {
                return;
            }

            if (!result || result.limited) {
                // Both keep the request for the next call. Only a limited call schedules that call itself: after a
                // failure the next signal or the backstop sends it, so a server that is down isn't asked every 5 s.
                ids.forEach((id) => pending.add(id));
                neighbours.forEach((id) => forced.add(id));
                newestPage ||= page;

                if (result?.limited) {
                    paused = true;
                    clearTimeout(reconcilePause);
                    reconcilePause = setTimeout(() => {
                        paused = false;
                        this.schedule();
                    }, LIMITED_PAUSE_MS);
                }
                return;
            }

            if (result.denied) {
                this.$wire.$refresh();
                return;
            }

            if (result.reset) {
                this.$wire.resetList();
                return;
            }

            const pin = pinned;
            replace(result.changed);
            result.deleted.forEach((id) => {
                // A deletion the newest-page check found, rather than a signal, has neighbours nobody asked for yet.
                dependants(id)
                    .filter((dependant) => !(dependant in result.changed))
                    .forEach((dependant) => forced.add(dependant));
                find(id)?.remove();
            });

            // Two calls in flight can both return the same new message.
            [...fragment(result.newer).children].forEach((el) => {
                if (!find(el.dataset.messageId)) {
                    target.append(el);
                }
            });

            if (pin) {
                target.scrollTop = target.scrollHeight;
            }

            if (forced.size > 0) {
                this.schedule();
            }
        },

        async loadOlder() {
            const target = list;
            const first = target?.querySelector('[data-message-id]');
            if (!first || atStart || loadingOlder) {
                return;
            }

            loadingOlder = true;
            const result = await this.$wire.older(first.dataset.messageId).catch(() => null);
            if (target !== list) {
                return;
            }

            loadingOlder = false;
            if (!result) {
                return;
            }

            if (result.denied) {
                this.$wire.$refresh();
                return;
            }

            if (result.limited) {
                this.pauseOlder(target);
                return;
            }

            const label = target.querySelector('[data-history-loading]');
            const height = target.scrollHeight;
            target.querySelector('[data-sentinel]').after(fragment(result.html));
            replace(result.changed);
            if (!result.loading) {
                label.hidden = true;
            }
            target.scrollTop += target.scrollHeight - height;
            // Shown after the scroll correction, so a reader at the top sees it rather than being kept just below it.
            if (result.loading) {
                label.hidden = false;
            }
            atStart = result.atStart;
            // Back/forward restores the element, not this closure.
            target.dataset.atStart = String(result.atStart);

            // The bot is still loading the history, so ask again while the label stays in view.
            if (result.loading) {
                this.pauseOlder(target);
            }
        },

        pauseOlder(target) {
            loadingOlder = true;
            olderPause = setTimeout(() => {
                loadingOlder = false;
                // Observing again reports the sentinel even if it never left view during the pause.
                const sentinel = target.querySelector('[data-sentinel]');
                observer.unobserve(sentinel);
                observer.observe(sentinel);
            }, LIMITED_PAUSE_MS);
        },

        resetSoon() {
            clearTimeout(resetTimer);
            resetTimer = setTimeout(() => this.$wire.resetList(), Math.random() * RESET_SPREAD_MS);
        },
    };
});
