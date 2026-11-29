# Recovery test matrix — what happens when something goes wrong

Scenario → what the person sees → result. All rows executed (not assumed) unless marked NOT TESTED. "Before/after" is shown only where something was fixed. Environment: local QA database, real Chrome, mobile 390 px unless noted; PHPUnit where noted.

**PASS** worked as is · **FIXED AND RETESTED** broken, fixed, verified · **BLOCKED** could not be settled · **NOT TESTED**

## A. Missing / empty / invalid data

| Scenario | Result | Evidence |
|---|---|---|
| Brand-new shop, no records anywhere (85 pages) | **PASS** — 0 blank, 0 JS errors | `sweep.js --mode=plain` |
| Every list empty and every number 0 on a data-rich shop (68 pages) | **PASS** — 68/68 clean | `--mode=empty` |
| Backend sends `null` for a page's data (82 pages) | **FIXED AND RETESTED** — 53 white screens → 0; recovery card | `--mode=null` |
| Backend omits a page's data (82 pages) | **FIXED AND RETESTED** — 51 white screens → 0 | `--mode=missing` |
| Deleted / non-existent id on every id page (25) | **PASS** — 24 branded 404, 1 JSON endpoint | `invalid-ids.js` |
| Logged-out visit to a private page | **PASS** — one redirect to login, no loop | `session-and-forms.js` |
| Session expires while a form is open | **PASS** — told / sent to login | same |
| Deleted product stocked-in a moment earlier, double delete, over-collection, duplicate phone, damage > stock | **PASS** — field errors, no crash (existing `ErrorHandlingTest`) | PHPUnit |

## B. Request / network failure (Inertia form, expense) and POS checkout (raw fetch)

| Scenario | Form | POS checkout |
|---|---|---|
| Proxy 502 / 503 (HTML body) | **FIXED AND RETESTED** (iframe modal → message; 503 says "try again shortly", 502/504 say "may have gone through — check before repeating") | **FIXED AND RETESTED** (message was hidden → pinned + toast) |
| JSON 500 | **FIXED AND RETESTED** | **FIXED AND RETESTED** |
| 419 expired | **PASS** (existing session-expired flow) | **PASS** (message, cart saved, reloads) |
| 429 throttled | **FIXED AND RETESTED** | **PASS** (message) |
| Invalid JSON / empty 200 | **FIXED AND RETESTED** | **FIXED AND RETESTED** ("check Sales History before billing again") |
| Connection dropped | **PASS** (toast, retry works) | **PASS** (sale saved offline, auto-sent later) |
| Never answers | **FIXED AND RETESTED** (stuck `...` forever → timeout message at 60 s, button usable, data kept, one record on retry) | **FIXED AND RETESTED** |
| Several requests failing at once | NOT TESTED (each failure is handled per request; no shared state) | NOT TESTED |
| Slow (not dead) server | NOT TESTED beyond the 60 s deadline | NOT TESTED |

## C. Rendering failures and layout

| Scenario | Result |
|---|---|
| A page component throws while rendering | **FIXED AND RETESTED** — recovery card (blank screen) or banner (one widget) |
| Failed navigation clears on next page; same page's own `navigate` does not | **FIXED AND RETESTED** |
| Pages at 375 / 390 / 768 / 1024 / 1366 px, Bengali and English | **FIXED AND RETESTED** — Stock page overflow (+412 / +70 px) fixed; 13/13 clean at every width, both languages |
| Raw trace / SQL / file path shown to the user | **PASS** — none in any scenario, including database down |
| Overlapping modals, hidden action buttons, dropdowns, mobile-nav crash at all widths | NOT TESTED (only overflow, blank, nav presence and console errors are checked automatically) |

## D. Validation and forms

| Scenario | Result |
|---|---|
| Empty required field, negative amount, invalid phone, duplicate phone | **PASS** — error shown beside the field, typed data kept |
| Standard rule messages for a Bengali user | **FIXED AND RETESTED** (were English) |
| Double submit / refresh during submit | **PASS** — client_uuid de-duplication (parallel scenario S2: 6 simultaneous identical bills → 1) |
| Extremely large quantity / price, invalid date, invalid discount | PASS for money paths in Phase 3 PHPUnit (refused-checkout matrix, purchases, returns); not re-run in the browser |

## E. Database and transaction failures (server side)

| Scenario | Result |
|---|---|
| The last step of any of 12 money/stock endpoints throws (as a timeout/deadlock would) | **PASS** — plain 500 with incident reference, **nothing half-written**: balances, stock, dues, payables and every ledger table identical; no SQL/path in the answer (`MidTransactionFailureTest`) |
| Same request repeated once the failure is gone | **PASS** — exactly one record |
| Database unreachable | **PASS** — branded Bengali "server problem, try again shortly" page, HTTP 500, no leak, 0 JS errors; `/up` still answers; recovers when the database returns (the same server on the right port serves normally) |
| Deadlock between simultaneous requests | **FIXED earlier (D10)**; 19 parallel scenarios clean |
| Table missing / migration incomplete, foreign-key and unique violations | PASS for unique/FK on the paths covered by Phase 3 (duplicate IMEI/phone/barcode refused with a message); missing table / half migration NOT TESTED (would need a destructive local setup) |
| Production | **NOT TESTED by design** — no destructive failure test is ever run there |

## F. Security and reliability add-ons

| Check | Result |
|---|---|
| Cross-shop access (139 route probes + 15 body-id attacks) | **PASS**, 0 leaks (Phase 3) |
| `npm audit` (production deps) | **PASS** — 0 vulnerabilities |
| `composer audit` | **39 advisories** (1 critical in Laravel's `TokenGuard`, **not applicable**: the app uses `session` and `sanctum` guards only; several high ones in PhpSpreadsheet/Excel (file import), Guzzle, Symfony, commonmark). Needs a planned dependency update — not done here |
