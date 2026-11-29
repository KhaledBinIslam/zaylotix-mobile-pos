import { describe, expect, it } from 'vitest';
import { navErrorMessage } from '../navErrorMessage.js';

// Phase 12 (docs/FIX_PLAN.md) — a failed Inertia navigation while offline
// used to show a generic "something went wrong" toast instead of a clear,
// actionable one. This covers the message-selection logic app.js's
// router 'exception' handler delegates to.
describe('navErrorMessage', () => {
    it('shows the offline-specific message when offline', () => {
        expect(navErrorMessage(false)).toBe('offlineNav.needsInternet');
    });

    it('shows a generic network-issue message when online (a flaky/transient failure)', () => {
        expect(navErrorMessage(true)).toBe('offlineNav.genericError');
    });
});

import { invalidResponseMessage } from '../navErrorMessage.js';

describe('navErrorMessage with an exception (timeout deadline)', () => {
    it('a timed-out request gets the "may have gone through" message, online or not', () => {
        expect(navErrorMessage(true, { code: 'ECONNABORTED', message: 'timeout of 60000ms exceeded' })).toBe('netErr.timeout');
        expect(navErrorMessage(false, { code: 'ETIMEDOUT' })).toBe('netErr.timeout');
        expect(navErrorMessage(true, new Error('timeout of 60000ms exceeded'))).toBe('netErr.timeout');
    });

    it('any other exception keeps the old online/offline wording', () => {
        expect(navErrorMessage(true, { code: 'ERR_NETWORK', message: 'Network Error' })).toBe('offlineNav.genericError');
        expect(navErrorMessage(false, { code: 'ERR_NETWORK' })).toBe('offlineNav.needsInternet');
    });
});

describe('invalidResponseMessage (a non-Inertia answer: gateway page, throttle, broken body)', () => {
    it('maps the statuses to specific, readable messages', () => {
        expect(invalidResponseMessage(429)).toBe('netErr.throttled');
        expect(invalidResponseMessage(503)).toBe('netErr.unavailable');
        expect(invalidResponseMessage(404)).toBe('netErr.notFound');
        expect(invalidResponseMessage(403)).toBe('netErr.forbidden');
    });

    it('a gateway that lost the server mid-request (502, 504) must NOT say "just try again" — the work may have been saved', () => {
        expect(invalidResponseMessage(502)).toBe('netErr.badResponse');
        expect(invalidResponseMessage(504)).toBe('netErr.badResponse');
    });

    it('anything else (500, an empty 200, invalid JSON) says the server answered oddly and the action may have happened', () => {
        expect(invalidResponseMessage(500)).toBe('netErr.badResponse');
        expect(invalidResponseMessage(200)).toBe('netErr.badResponse');
        expect(invalidResponseMessage(undefined)).toBe('netErr.badResponse');
    });
});
