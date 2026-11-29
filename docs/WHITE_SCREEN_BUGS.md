# White screens, blank pages, hangs and crashes — findings (2026-11-28/29)

Every entry: reproduced in a **real browser** (Chrome via Playwright, mobile 390 px unless stated) against the local QA database, root-caused, fixed, re-tested. Tools: `tests/QA/browser/` (see its README). Nothing here was run against production.

Result key: **FIXED AND RETESTED** · PASS (worked from the start) · BLOCKED (could not be proven either way) · NOT TESTED.

## W1 — Any exception while a page renders leaves a completely blank screen  → FIXED AND RETESTED

| | |
|---|---|
| Modules / routes | every page (82 pages opened in the all-features test shop) |
| Reproduction | `node sweep.js --mode=missing` (the server sends a page without its data props) and `--mode=null` (props arrive as `null`) — what a half-deployed change, a changed API shape or a failed partial load produces |
| Before | **51 of 82 pages BLANK** with missing props, **53 of 82 BLANK** with null props. White screen, no navigation, nothing to tap, no message. Console: `TypeError: Cannot read properties of undefined (reading '0') at setup` |
| Root cause | The app had **no Vue error boundary**. 81 of the 110 pages put `<AppLayout>` inside their *own* template, so a render/setup error in a page took the layout and navigation with it. `app.js` had handlers for failed *requests* (Inertia `exception`, 419, `unhandledrejection`) but nothing for a failed *render* |
| Fix | New `resources/js/Components/AppErrorBoundary.vue` above Inertia's `<App>` (`onErrorCaptured`): if nothing usable is left on screen → full-screen recovery card (reload / home / back); if only a widget failed → slim dismissible banner and the rest of the page stays usable. Logged to the server through the existing `reportClientError`. A *different* page navigation clears it; the failing page's own initial `navigate` does not (this was the first version's bug: the card vanished and the white screen came back — found by the same sweep) |
| Evidence | `docs/qa-evidence/01-white-screen-now-a-recovery-card.png`; sweep logs: before 51/53 BLANK → after **0 BLANK, 0 uncaught JS errors, 0 crashes** (51 + 53 recovered by the card, 1 by the banner) |
| Regression test | `tests/QA/browser/sweep.js` (modes missing / null / empty / plain); unit tests for the message helpers (`navErrorMessage.test.js`, +4) |
| Remaining risk | The boundary hides the *symptom* for pages that cannot cope with a missing prop; the pages themselves still assume their data exists. The realistic form of that (empty lists, zero totals) was tested separately and is clean (see W7). A render error inside the boundary's own fallback is guarded by try/catch but not separately tested |

## W2 — A request that never answers leaves the page stuck forever  → FIXED AND RETESTED

| | |
|---|---|
| Modules / routes | every Inertia form (e.g. `POST /app/expenses`) and every raw `fetch()` screen (POS checkout, search, lookups: 32 call sites) |
| Reproduction | `node failures.js` — intercept the request and never answer it |
| Before | Save button shows `...` and stays disabled; **only a reload recovers** (typed data lost). POS checkout: no message, no deadline |
| Root cause | No timeout anywhere: not on axios (which Inertia uses) and not on `fetch()` |
| Fix | `bootstrap.js`: one 60-second deadline for axios and for `fetch()` (a caller's own `signal` wins). The Inertia `exception` handler recognises a timeout and says *"the server did not answer in time — the action may have gone through, check the list before saving again"* (it may have). POS: the abort lands in its existing "connection problem — check Sales History before billing again" path; every bill carries a `client_uuid` the server de-duplicates (parallel scenario S2 proved this), so a late retry cannot double-bill |
| Evidence | after 66 s: message shown, button usable, typed amount kept, a retry saves exactly once |
| Remaining risk | 60 s is a policy choice: a legitimate request longer than that (a very large import over a slow link) is now cut on the client while the server may finish it. Not observed on real data; easy to raise in one constant (`REQUEST_TIMEOUT_MS`) |

## W3 — A gateway/proxy error page opens as an unreadable iframe  → FIXED AND RETESTED

Before: a 502/503/429/invalid-JSON/empty reply to an Inertia form made Inertia show the raw response in a modal iframe (`modal: true`, no message). Cause: only 419 was handled on `invalid`. Fix: `app.js` `router.on('invalid')` for everything else → a plain-language toast per status (`netErr.*`), page and typed data untouched. Wording is deliberate: only **503** ("temporarily unavailable") says *try again shortly*; **502 and 504** (the gateway lost the server part-way through the request), an empty reply and an unreadable reply say *the action may have gone through — check before repeating it*, because telling someone to just retry a possibly-saved expense invites a duplicate entry (found while re-reading my own first version, which said "try again" for all three). After: 9/9 failure kinds show a message, 0 modals, data kept, retry works (one exception: a 419 on the expense form is handled by the existing session-expired flow, verified in `session-and-forms.js`).

## W4 — POS checkout error is on screen but cannot be seen  → FIXED AND RETESTED

Before: after a failed bill the cart sheet reopened scrolled to the top and the error card sat **below** the bill button — the cashier saw a cart and an active button and no reason. Fix: the card moved into the pinned footer and the error also raises a 7-second toast. Evidence: `docs/qa-evidence/03-pos-checkout-failure-message-pinned-and-toast.png`.

## W5 — Validation errors in English on a Bengali screen  → FIXED AND RETESTED

"The amount field is required." inside a Bengali form. Cause: no `lang/` folder (the configured locale is `bn`, so Laravel fell back to English). Fix: `lang/bn/validation.php` + `SetLocaleFromUser` (the person's own language: `users.lang` → shop language → Bengali; admin panel and token API stay English; **only the translator** is switched so Carbon dates/digits are untouched). Tests: `ValidationLanguageTest` (4).

## W6 — Stock page wider than the screen on a laptop/desktop  → FIXED AND RETESTED

`/app/stock` scrolled sideways: **+412 px at 1024 px, +70 px at 1366 px** (buttons cut off at the edge). Cause: flex items default to `min-width:auto`, so the long no-wrap category tab strip stretched `#phone` and with it the whole page. Fix: `min-width:0` on `#phone`, `#view` and their wrapper at ≥ 1024 px (`app.css`); the strip scrolls on its own, as `overflow-x:auto` always intended. Re-tested at 375/390/768/1024/1366 px, Bengali and English: 13/13 pages clean at each. Evidence: `docs/qa-evidence/02-stock-page-at-1024px-no-sideways-scroll.png`.

## W7 — Empty / "not found" states  → PASS (no fix needed)

A brand-new shop with **no data at all**: 85 pages opened, 0 blank, 0 JS errors, 0 leaked traces. Every collection emptied and every number zeroed on a data-rich shop (`--mode=empty`): **68/68 pages clean** (the 14 JSON endpoints are not pages). Invalid / deleted ids on every id-taking page (`invalid-ids.js`): **24 of 24 answer a branded 404**, none 500, none blank.

## W8 — "Target crashed" while fuzzing  → BLOCKED (not an application bug as far as can be shown)

Early fuzz runs twice reported `Target crashed` from Chrome. The offending URLs turned out to be JSON endpoints (`/app/products/search`, `/app/payment-gateways`) that the first version of the script opened as if they were pages and rewrote through request interception. After excluding JSON endpoints, **three full sweeps in three modes produced no crash**. I could not make a real page crash the tab, and could not prove the original crash was only the harness, so it is recorded as BLOCKED rather than closed.

## Not tested

Very large report renders and very large dropdowns under load (Phase 7), a real device WebView/APK, Safari/Firefox, tab returning from background after a long idle, and the offline queue under repeated reconnects (earlier phases covered the basics).
