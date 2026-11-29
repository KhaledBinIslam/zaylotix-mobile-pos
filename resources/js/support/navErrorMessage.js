// Pure decision logic for app.js's router 'exception' and 'invalid' handlers — split out
// so it's unit-testable the same way offlineQueue.js's functions are,
// without needing to mock Inertia's router/DOM event machinery.
export function navErrorMessage(isOnline, exception = null) {
    // A request that got no answer within the deadline (bootstrap.js sets one): the work MAY have been done on the
    // server — say so, and tell the person to look before pressing save again.
    if (exception && (exception.code === 'ECONNABORTED' || exception.code === 'ETIMEDOUT' || /timeout/i.test(exception.message || ''))) {
        return 'netErr.timeout';
    }
    // Offline: the actual, fixable cause almost always IS connectivity (a
    // failed Inertia visit has no HTTP response at all in that case — see
    // docs/FIX_PLAN.md) — tell the cashier plainly, and reassure them
    // selling still works (the one thing they actually came here to do).
    return isOnline ? 'offlineNav.genericError' : 'offlineNav.needsInternet';
}

/**
 * What to tell the person when the server answered with something that is NOT an Inertia page: a proxy/gateway error
 * page (502/503/504), a throttle (429), an empty or broken body. Inertia's default for these is a modal that renders
 * the raw response in an iframe — an unreadable "502 Bad Gateway" box, or worse. Returns an i18n key.
 * 419 is NOT handled here (AppLayout owns the expired-session notice) and a 422 validation answer never reaches this.
 *
 * Only 503 ("temporarily unavailable", e.g. maintenance mode or an overloaded server that refused the request) says
 * "try again shortly". A 502 or 504 means the gateway LOST the server part-way through the request — the work may well
 * have been finished — so those fall through to the "may have gone through, check before repeating" wording, the same
 * as an empty or unreadable answer. Telling someone to just retry a possibly-saved expense invites a duplicate entry.
 */
export function invalidResponseMessage(status) {
    if (status === 429) return 'netErr.throttled';
    if (status === 503) return 'netErr.unavailable';
    if (status === 404) return 'netErr.notFound';
    if (status === 403) return 'netErr.forbidden';
    return 'netErr.badResponse';
}
