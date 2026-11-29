# Master QA plan — Zaylotix ERP/POS

One plan that merges every audit prompt so far (Phases 1–9 of the original Master audit, the Phase 3 functional/financial/inventory work, the owner-decision fixes, and the stability / white-screen / missing-data / API-failure / recovery / browser / performance / regression prompt). **Nothing that already passed is repeated here — it is listed with its evidence and left alone.** Living companions: `QA_REPORT.md` (results, bug register D1–D15, production audit), `docs/ERROR_RESILIENCE_REPORT.md`, `docs/WHITE_SCREEN_BUGS.md`, `docs/RECOVERY_TEST_MATRIX.md`.

Rules: no production write, migration or deployment without the owner's explicit approval · nothing destructive on production · an unexecuted test is never marked passed · a business-critical change is proposed first (root cause, fix, risk) and waits for approval · after a fix: rerun the failed test and its neighbours.

Status key: **DONE** (executed, evidence exists) · PARTIAL · **OPEN** (not executed) · DECISION (needs the owner).

## 1. Where we are (2026-11-29)

| Area | Status | Evidence / where to look |
|---|---|---|
| Codebase and architecture audit, risk ranking, scale/storage model, load-balancer question | **DONE** | `QA_REPORT.md` §1–§5 |
| Sales, billing, payments, dues, refunds, exchange | **DONE** | Phase 3 A (`P3SalesMoneyTest`, 14), exchange matrix 33/33 (§4), `P3RefundChannelTest` (11), `P3CustomerAdvanceTest` (7) |
| Purchases, supplier returns/payments, balances | **DONE** | `P3PurchaseSupplierTest` (12); D3 fixed 2026-11-29 |
| Stock movement and reconciliation | **DONE** | `P3StockIdentityTest` (3 seeded random days, transfers); `P3ReconciliationTest` (cash + dues − advance, payables, profit) |
| Supplier-wise valuation (one costing logic) | **DONE** (lots) | `StockValuation`, `P3SupplierValuationTest`; D4/D5/D6 fixed 2026-11-29; batch (expiry) costing = DECISION |
| Variants, barcodes, serials / IMEI | **DONE** | `P3VariantBarcodeSerialTest`, `P3ImeiSaleBlockTest` (12) |
| Tenant and branch isolation (IDOR) | **DONE** | `P3TenantIsolationTest`: 139 route probes, 15 body-id attacks, 0 leaks |
| Concurrency / duplicate requests / deadlocks (real MariaDB processes) | **DONE ≤ 6 parallel** | `tests/QA/concurrency` — 19 scenarios, 76 clean rounds |
| Report and financial reconciliation, voided bills nowhere counted | **DONE** | `P3VoidedBillsEverywhereTest`, production read-only audit (§10.4) |
| **Stability: white screen, empty data, missing/null data, invalid ids** | **DONE (this round)** | `WHITE_SCREEN_BUGS.md` W1, W7; `tests/QA/browser/sweep.js`, `invalid-ids.js` |
| **API / network failure, timeout, slow, session expiry** | **DONE** for the form and POS paths | `RECOVERY_TEST_MATRIX.md` §A–B; `failures.js`, `session-and-forms.js` |
| **Transaction failure half-way, database down** | **DONE** | `MidTransactionFailureTest` (12 endpoints), no-DB server check |
| **Validation messages, forms** | **DONE** | `ValidationLanguageTest`, `session-and-forms.js` |
| **Responsive 375/390/768/1024/1366, Bengali + English** | **DONE** (overflow, blank, nav, console) | W6 |
| Dependency vulnerabilities | **DONE (found)** | 39 composer advisories, npm clean — update = DECISION |
| Performance, load, stress, soak, scale datasets | **OPEN** | §3 P-01…P-05 |
| Security beyond IDOR (auth/CSRF/rate-limit/upload/XSS/SQLi), backup restore, DR | **OPEN** | §3 S-02, B-01…B-04 |
| CI/CD pipeline, regression matrix | **OPEN** | §3 C-01…C-03, G-01 |
| Repo-owned TypeScript Playwright project and full E2E journeys | PARTIAL | plain-JS toolkit in `tests/QA/browser` (local only); TypeScript/CI version OPEN |

## 2. Remaining risks, ranked (what to do next, and why)

| # | Risk | Severity | Next action | Needs approval? |
|---|---|---|---|---|
| 1 | **Cron (R1)** — nightly backups, alerts, subscription expiry, owner notifications, queue run only if the hosting cron exists | High (operational) | owner adds the hPanel cron | owner action |
| 2 | **39 dependency advisories** (high: PhpSpreadsheet/Excel import, Guzzle, Symfony; the critical Laravel TokenGuard one does not apply) | Medium–High | planned `composer update` within the current majors, full suite, parallel scenarios, deploy (vendor on Hostinger needs the no-`proc_open` procedure) | **yes** |
| 3 | **No restore test (B-01)** — a backup nobody has restored is unproven | High | restore the newest dump into an empty local database, run self-check | no (local, read-only on prod) |
| 4 | **No CI** — nothing stops a regression reaching `main` | High | GitHub Actions: PHPUnit (SQLite + MariaDB service), Vitest, build, composer/npm audit, browser sweep | no |
| 5 | ~~Open defects D1, D3, D4, D5, D6~~ | — | **Fixed 2026-11-29** (`QA_REPORT.md` §12) with a wider shop-first lock rule; committed, deploy waits for the owner's "go" | deploy = **yes** |
| 6 | Performance never measured above the current load (largest shop ~11 bills/day) | Medium | P-01…P-03 on a scale dataset, targets agreed first | targets = owner |
| 7 | Security probes beyond IDOR (S-02) | Medium | authenticated scan + upload/XSS/SQLi probes on local | no |
| 8 | Stability not yet covered: several failures at once, huge reports/dropdowns under load, real-device WebView, Safari/Firefox, overlapping modals | Low–Medium | extend `failures.js`; Phase 7 for the load part | no |
| 9 | Batch (expiry) cost not used in valuation/profit | Low (no paid shop uses it) | DECISION | **yes** |
| 10 | Costing for non-lot shops = latest cost (unchanged) | — | confirm with the owner if a different method is wanted | DECISION |

## 3. The remaining test roadmap (only what is not done)

| ID | Test | Tool | Auto in CI | Pri |
|---|---|---|---|---|
| T-INV-03b | bulk create 1,000+ variants, uniqueness and speed | PHPUnit/MariaDB | yes | P1 |
| T-INV-04 | lot expiry/FEFO and batch tracking | PHPUnit | yes | P2 |
| T-INV-05b | online-order delivery vs POS on the last piece, parallel transfers, stock count vs sale, > 6 parallel, MariaDB 11.8 | harness | partly | P1 |
| F-01/F-02b | oversell flag, wrong-shop pin, return-window expiry and owner override, `apply-advance`, transfer accept/reject | PHPUnit | yes | P1 |
| F-07 | generated property tests: discount, VAT, service charge, loyalty, coupons never negative or above total | PHPUnit | yes | P1 |
| E-01/E-04 | repo-owned TypeScript Playwright journeys (product→purchase→stock→sale, due→payment, return, branch, report→PDF/Excel, offline sync) with `data-testid` | Playwright TS | yes | P0 |
| E-05 | Chrome Android / WebView real device, Safari, Firefox | manual + projects | partly | P2 |
| P-01…P-05 | scale dataset (10k products, 100k–1M variants), p50/p95/p99 per endpoint, 10/50/100 users, spike/soak, `EXPLAIN`, N+1 | k6, slow log | partly | P1 (targets first) |
| S-02/S-03 | auth/session/CSRF/rate-limit/reset, upload type/size, XSS/SQLi on free text, export authorisation, staff-permission matrix | ZAP baseline + PHPUnit | partly | P1 |
| S-04b | act on the 39 advisories | composer | yes | P1 |
| B-01…B-04 | restore test, failed-deploy rollback rehearsal, cron/queue liveness alarm, retention policy | local drills | partly | P0/P1 |
| C-01…C-03 | CI, staging smoke + `zaylotix:self-check --sweep` gate, release checklist | GitHub Actions | — | P0 |
| ST-x | stability extensions: several simultaneous failing requests, slow-but-alive server, modal/dropdown behaviour at all widths, tab returning from background | Playwright | yes | P2 |

## 4. How to run what exists (no repetition: pick by symptom)

| You changed… | Run |
|---|---|
| anything | `php artisan test` (2,111) · `npm test` (407) — run them on a machine that is not busy: `ZaylotixSelfCheckTest` has wall-clock limits |
| money, stock, void, return, purchase | `php artisan test --filter=Phase3` · `php tests/QA/concurrency/run.php --rounds=3` (needs local MariaDB + `zaylotix_qa`) |
| a page, layout, CSS, JS | `npm run build`, start the QA server (`DB_DATABASE=zaylotix_qa APP_DEBUG=false php -S 127.0.0.1:8765 …` — see `tests/QA/browser/lib.js`), then `node tests/QA/browser/sweep.js --mode=plain` and `--mode=missing` |
| error handling, timeouts, messages | `node failures.js`, `node session-and-forms.js`, `php artisan test --filter=Resilience` |
| a dependency | `composer audit`, `npm audit`, then everything above |

## 5. Approvals / decisions waiting for the owner

1. Dependency update (risk 2) — go / no-go and when.
2. ~~Fix the open defects D1, D3, D4, D5, D6~~ — **done 2026-11-29** (§12); only their deploy ("go") is waiting.
3. Performance targets (p95, error rate) before Phase 7 runs.
4. Costing for batch (expiry) products and for non-lot shops.
5. The 60-second request deadline (one constant) — keep, raise or lower.
6. ~~Deploying this round's stability fixes~~ — **done 2026-11-29** on the owner's "go" (commit `4d4bbee3`, backup first, no migration; self-check --sweep 0 FAIL / 0 SLOW afterwards).
