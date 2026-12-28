/*
 * What the hub tells this browser (docs/architecture.md, "Real time"): one connection for the
 * page, kept across the Turbo visits, which replace the page's body and its controllers. Each
 * signal becomes a "realtime:signal" event of the document, {kind, …}; "realtime:open" says that the
 * connection is there, or is again: what was signalled meanwhile is lost, so whoever listens asks once.
 *
 * Nothing depends on it. While it is down (isConnected()), the controllers ask as often as they
 * would without a hub.
 */
/** A tab nobody looks at gives its connection back after this long. */
const HIDDEN_MS = 60000;
const RETRY_MS = 60000;

let subscribeUrl = null;
let source = null;
let address = null;
let expiresAt = 0;
let starting = false;
let failures = 0;
let retryTimer = null;
let hiddenTimer = null;
let controllers = 0;

export const isConnected = () => source?.readyState === EventSource.OPEN;

/* One controller on each page (realtime_controller.js). */
export function enter(url) {
    controllers += 1;
    if (url !== subscribeUrl) {
        close();
        subscribeUrl = url;
        expiresAt = 0;
    }
    open();
}

export function leave() {
    controllers -= 1;
    // On a Turbo visit the next page enters at once; after signing out, none does.
    window.setTimeout(() => {
        if (0 === controllers) {
            close();
            subscribeUrl = null;
        }
    });
}

async function open() {
    if (null === subscribeUrl || source || starting || document.hidden) {
        return;
    }
    window.clearTimeout(retryTimer);
    starting = true;
    try {
        if (Date.now() >= expiresAt) {
            const response = await fetch(subscribeUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            // Signed out, the answer is the login page.
            if (!response.ok || !response.headers.get('Content-Type')?.startsWith('application/json')) {
                throw new Error(`No subscription (${response.status}).`);
            }
            const subscription = await response.json();
            address = subscription.url;
            expiresAt = Date.now() + (subscription.seconds - 60) * 1000;
        }
        if (null !== subscribeUrl && !document.hidden) {
            listen();
        }
    } catch (error) {
        console.warn('The changes will show within the minute: the page could not subscribe to them.', error);
        retry();
    } finally {
        starting = false;
    }
}

function listen() {
    const mine = new EventSource(address);
    source = mine;
    mine.onopen = () => {
        failures = 0;
        document.dispatchEvent(new CustomEvent('realtime:open'));
    };
    mine.onmessage = (event) => document.dispatchEvent(new CustomEvent('realtime:signal', { detail: JSON.parse(event.data) }));
    mine.onerror = () => {
        // Still "connecting", the browser tries again by itself. Refused, it gives up: the hour is
        // over, or the hub is not there.
        if (mine === source && mine.readyState === EventSource.CLOSED) {
            source = null;
            expiresAt = 0;
            retry();
        }
    };
}

function retry() {
    failures += 1;
    window.clearTimeout(retryTimer);
    // At once the first time, then not all the pages together.
    retryTimer = window.setTimeout(open, 1 === failures ? 1000 : RETRY_MS * (1 + Math.random()));
}

function close() {
    window.clearTimeout(retryTimer);
    source?.close();
    source = null;
}

document.addEventListener('visibilitychange', () => {
    window.clearTimeout(hiddenTimer);
    if (document.hidden) {
        hiddenTimer = window.setTimeout(close, HIDDEN_MS);
    } else {
        open();
    }
});
