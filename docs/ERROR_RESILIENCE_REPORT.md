# Error resilience report — what the person sees when something goes wrong

Date: 2026-11-28/29 · Scope: shop app (Laravel 12 + Inertia 2 + Vue 3) · Environment: **local QA only** (isolated MariaDB `zaylotix_qa`, real Chrome via Playwright, PHPUnit on SQLite). All testing ran locally, nothing was tested against production. The fixes were deployed on 2026-11-29 at the owner's "go" (`4d4bbee3`; see `QA_REPORT.md` §11.8). Companion documents: `WHITE_SCREEN_BUGS.md` (each finding), `RECOVERY_TEST_MATRIX.md` (every scenario), `MASTER_QA_PLAN.md` (what is left).

## 1. What the architecture already did well (inspected first, then confirmed by test)

| Layer | Existing protection | Verified |
|---|---|---|
| Laravel | `withExceptions` → branded Bengali error page (Inertia `Error`) for 403/404/419/429/500/503; JSON callers get JSON with a short **incident reference** that is also logged with user/shop/URL/cause; raw SQL/stack never forwarded; 422 business messages turned into a flash toast | `ErrorHandlingTest`, `IncidentReferenceAndSweepTest`, and now also with the database **down** (no leak, friendly page) |
| Frontend | Inertia `exception` handler (offline vs network), 419 session-expired banner, `unhandledrejection` safety net + server-side client-error log, offline sale queue with `client_uuid` de-duplication, session keep-alive | failure matrix below |
| Money/stock | Database transactions + row locks (Phase 3, D10) | **12 endpoints, last step forced to fail: nothing half-written** (`MidTransactionFailureTest`) |

## 2. What was missing, and is now fixed (all re-tested in a real browser)

| # | Gap | Impact before | Fix |
|---|---|---|---|
| W1 | No Vue error boundary; 81/110 pages wrap their own layout | **51–53 of 82 pages went completely blank** when their data was missing/null; nothing to tap | `AppErrorBoundary.vue` — recovery card or banner |
| W2 | No timeout on any request | Save button `...` and disabled forever; POS checkout no deadline | 60 s deadline for axios + `fetch`, timeout-specific message |
| W3 | Non-Inertia answers (502/503/429/bad JSON) opened Inertia's raw iframe modal | unreadable box, no message | readable toast per status |
| W4 | POS error card below the fold | cashier saw no reason a bill failed | pinned in the cart footer + 7 s toast |
| W5 | No `lang/bn` | "The amount field is required." on Bengali screens | `lang/bn/validation.php` + `SetLocaleFromUser` (translator only) |
| W6 | Stock page overflowed on desktop | +412 px at 1024, +70 px at 1366 | `min-width:0` chain |

## 3. Numbers (before → after)

| Test | Before | After |
|---|---|---|
| Pages blank when page data is **missing** (82 pages) | 51 | **0** (51 recovered by the card, 1 by the banner) |
| Pages blank when page data is **null** (82 pages) | 53 | **0** |
| Uncaught JS errors / browser crashes in the three fuzz modes | — | **0 / 0** |
| Pages clean on a brand-new empty shop (85) | 82 + 3 downloads (not pages) | unchanged, **PASS** |
| Pages clean with all collections emptied (68) | 82/82 (earlier tool version) | **68/68** |
| Form failure kinds with a visible message, no modal, data kept, retry works (9) | 0 of 9 had a message | **9 of 9** (one — 419 — handled by the existing session flow) |
| POS checkout failure kinds with a visible, readable message (9) | 4 of 9 | **9 of 9** |
| Widths with sideways scroll (Stock page, 1024 / 1366 px) | 2 of 5 widths | **0 of 5**, Bengali and English |

## 4. Tests that now exist (all reproducible)

- **PHPUnit** (`tests/Feature/Resilience/`): `MidTransactionFailureTest` (3), `ValidationLanguageTest` (4).
- **Vitest**: `navErrorMessage.test.js` +5 (timeout and invalid-response wording, including "a gateway that lost the server mid-request must not say just try again").
- **Real browser** (`tests/QA/browser/`, local only, refuses non-localhost): `sweep.js` (plain / empty / null / missing, any width, any user), `failures.js` (9 failure kinds × form and POS), `invalid-ids.js`, `session-and-forms.js` (10 checks), `setup-empty-shops.php` (two empty shops, one Bengali one English).
- Full regression after all changes: **PHPUnit 2,111 tests (14,255 assertions); Vitest 407 / 407; parallel-transaction scenarios clean** — exact final-run results and the one timing-gated test that tripped on a busy machine are in `QA_REPORT.md` §11.4.

## 5. Honest limits

- The boundary turns a white screen into a message; it does not make a page that assumes its data exists work without it. The realistic form (empty lists, zero totals) was tested and is clean.
- The 60-second deadline is a policy choice (one constant). A server action that outlives it may still complete: the message says so and tells the person to check before repeating.
- Not tested: real-device WebView/APK, Safari/Firefox, huge reports/dropdowns under load (Phase 7), several simultaneous failing requests, overlapping modals at every width.
- A dependency audit found **39 advisories** (`composer audit`; `npm audit` is clean). The critical Laravel `TokenGuard` one does not apply (the app uses `session` and `sanctum`), but several high ones (PhpSpreadsheet/Excel file import, Guzzle, Symfony) deserve a planned, tested update. **Not changed** — a dependency update is a deploy-affecting change and needs your approval.
- "No white screen" is established for the page set that was opened, in the modes that were fuzzed. It is evidence, not a guarantee that no future change can break a page.
