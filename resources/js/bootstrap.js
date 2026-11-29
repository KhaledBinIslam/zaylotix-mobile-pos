import axios from 'axios';
window.axios = axios;

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

// A request that never gets an answer used to wait FOREVER: Inertia forms kept their save button on "..." and disabled
// until a reload, and the raw fetch() screens (POS, search, lookups) had no deadline at all (stability audit 2026-11-28).
// One policy for both, long enough for a slow mobile network and a heavy import, short enough to recover from:
//   - axios (every Inertia visit and form) → the 'exception' handler in app.js shows a timeout message and the form
//     is usable again with what was typed still in it;
//   - fetch() → aborted with a TimeoutError. The POS answers that with its "connection problem — check Sales History before
//     billing again" message (it never blindly re-sends a bill); and every bill carries a client_uuid the server de-duplicates,
//     so even a later retry of a bill that DID go through cannot be billed twice.
// A caller that passes its own `signal` keeps full control of its own deadline.
export const REQUEST_TIMEOUT_MS = 60000;
window.axios.defaults.timeout = REQUEST_TIMEOUT_MS;

if (typeof window.fetch === 'function' && typeof AbortSignal !== 'undefined' && typeof AbortSignal.timeout === 'function') {
    const nativeFetch = window.fetch.bind(window);
    window.fetch = (input, init) => {
        if ((init && init.signal) || (typeof Request !== 'undefined' && input instanceof Request)) {
            return nativeFetch(input, init);
        }
        return nativeFetch(input, { ...(init || {}), signal: AbortSignal.timeout(REQUEST_TIMEOUT_MS) });
    };
}
