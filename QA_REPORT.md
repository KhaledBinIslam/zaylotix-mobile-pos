# QA REPORT — Zaylotix ERP/POS

Living document. **Only tests that were actually executed are marked as passed.** Anything not run is listed as *NOT EXECUTED*.
No production data was modified by any test. Production was touched read-only (counts, sizes, configuration names) and, for deploys, with a database backup first. No secrets, passwords or customer details are recorded here.

Last updated: 2026-11-29 · **Production commit: `4d4bbee3`** (deployed on the owner's explicit "gp go" on 2026-11-29, after a database backup; previous deploy `bba9d586` on 2026-11-28, see §10.6). Everything in §9, §10 and §11 marked fixed is live (§11.8). The merged plan for everything still to do is `docs/MASTER_QA_PLAN.md`.

---

## 0. Status at a glance

| Phase | State |
|---|---|
| 1. Codebase and architecture audit | **Done** (this document, §1–§3) |
| 2. Test planning / roadmap | **Done** (§6) |
| 3. Critical functional testing | **Executed 2026-11-27 — results, bug register and open approvals in §9.** 15 defects/decisions registered (D1–D15); **D2, D7, D8, D9, D10, D12, D13, D14, D15 fixed on the owner's approval and live in production (2026-11-27/28, §10)**; **D1, D3, D4, D5, D6 fixed and D11 closed 2026-11-29 (§12 — committed, NOT yet deployed)**; no defect of the register is open |
| 3b. Stability, white screens, API failure, recovery | **Executed 2026-11-28/29 — §11.** 6 defects found and fixed (W1–W6: white screen on any render error, requests that never time out, unreadable gateway-error modal, hidden POS error, English validation text on Bengali screens, sideways scroll on the Stock page), 1 blocked (W8). **Deployed to production 2026-11-29 (`4d4bbee3`).** |
| 4. Database and data integrity | Partly executed (stock identity, supplier valuation, variants/serials, reconciliation, concurrency up to 6 parallel — §9); transfers/online-order races, lots/expiry, restore test still open |
| 5. Playwright E2E | A real-browser toolkit is now in the repository (`tests/QA/browser`, plain JavaScript, local only — §11): every-page sweep in four data modes, five widths, two languages; request-failure matrix; invalid ids; session/forms. Full business-journey E2E as a repo-owned **TypeScript** project and in CI: **not yet** |
| 6. Regression | Executed per change (§4, §10.3, §11.4); full suite 2,111 PHP + 406 JS; **no matrix/CI yet** |
| 7. Performance and scale | **NOT EXECUTED** (only a storage model, §5) |
| 8. Security and reliability | Tenant isolation: generated route probe + body-id attacks executed, **0 leaks** (§9, F). **Dependency audit executed 2026-11-29: `npm audit` clean, `composer audit` 39 advisories (§11.5) — update waits for approval.** Auth/CSRF/rate-limit/XSS/SQLi/upload probes and the restore test: **NOT EXECUTED** |
| 9. CI/CD and production readiness | **NOT STARTED** — there is no CI in the repository |

**Provisional recommendation: *Ready for limited production*, which is what it already is** (4 paying shops, ~11 bills/day at the busiest shop). **Not ready** to be sold as "scales to 100k+ variants / many concurrent users" until Phases 7–9 are executed. One operational defect (R1 below) should be fixed first, regardless of testing.

---

## 1. Phase 1 — what the system is (measured, not assumed)

| Item | Finding | How it was measured |
|---|---|---|
| Backend | Laravel 12, PHP 8.2.12 locally, **PHP 8.3.37 in production** (version mismatch) | `composer.json`, `php -v`, production runtime |
| Frontend | Inertia 2 + Vue 3 + Vite + Tailwind; PWA service worker; Android WebView/TWA wrapper; separate Kotlin "Zaylotix Printer" helper app | `package.json`, repo tree |
| Size | 95 models · 121 controllers · 217 migrations · 70 console commands · 23 policies · 110 Vue pages · 432 routes (336 under `/app`, 71 admin, 9 api) | `route:list`, file counts |
| Database | MariaDB 11.8.9 in production; MariaDB 10.4 locally; **PHPUnit runs on SQLite in-memory** | `phpunit.xml`, `SELECT version()` |
| Tenancy | `shop_id` global scope (`BelongsToTenant`), business-root grouping for branches, owner can switch branch, staff are fixed to one shop | code + tests |
| Stock model | Product + variant stock; optional **shared stock pool** between a main shop and branches (rows are *copied per branch*, written together by `applyStockDelta`); lot/"source line" tracking for suppliers; serials; batches/expiry | code |
| Costing | Not FIFO. Variant/product cost is the current cost; a sale line **snapshots the cost at sale time**; supplier stock value = stock × cost, or per lot where lot tracking is on. Needs verification against the ledger (T-INV-02). | code reading — **to be verified by test** |
| Background work | `schedule:run` (9 daily tasks + a per-minute `queue:work --stop-when-empty`), `queue=database`, `cache=database`, `session=database` — i.e. one cron hit drives *everything* | `routes/console.php`, `.env` drivers |
| Exports | maatwebsite/excel, dompdf, mpdf, mysqldump-php | `composer.json` |
| Existing tests | **287 PHP test files, 1,992 tests, 11,875 assertions** (all passing, SQLite) · **44 JS files, 402 tests** (all passing) | executed 2026-11-27 |
| CI/CD | **None in the repository** (no `.github`, no GitLab/Jenkins file). Deploy is manual over SSH with a pre-deploy backup | `ls -a`, deploy practice |
| Tooling gaps | No coverage driver installed (no Xdebug/PCOV), no static analysis (PHPStan/Larastan), no code style gate, no Playwright project in the repo, no load-test tool in the repo | `php -m`, repo tree |

### Production facts (read-only, 2026-11-27)

* Database: 104 tables, **17.4 MB** (data 8.6 + index 8.8); 47 tables empty. 9,985 variant rows (9,613 live), 1,185 product rows (8.4 variants/product). Images: **15 files, 4.5 MB, average 306 KB**; only 20 rows carry a photo.
* Traffic actually seen: 772 bills in 189 days across all shops; busiest shop ≈ 10.6 bills/day; busiest single day 42 bills.
* Shared MariaDB server: `max_connections = 2000`, **`Max_used_connections = 2020` since its last restart 41 days ago** (server-wide, other tenants included). One burst of 13 failed requests in ~1 s ("[2002] Operation not permitted") was logged on 2026-11-26.
* Backups: 33 files / 144 MB in `storage/app/private/backups`; **no retention code** (`BackupDatabase` never deletes old files).
* `shell_exec` is disabled on the host, so CPU/RAM/crontab cannot be read from inside the app (capacity must be read from hPanel).

---

## 2. Highest-risk areas (ranked)

Status: **CONFIRMED** = reproduced/measured · **SUSPECTED** = strong indication, not yet proven.

| # | Risk | Severity | Status | Evidence |
|---|---|---|---|---|
| R1 | **The scheduler and queue worker have not run since the cloud migration (2026-11-14).** One missing cron entry stops: nightly backups, low-stock alerts, daily owner summary, payment reminders, **subscription expiry**, installment late fees, online-order reconciliation, owner sale notifications and shop self-service backups. | **Critical (operational)** | **CONFIRMED** | Nightly 02:00 backups exist for 8–14 Nov and **none after**; last notification of any kind 2026-11-14 09:00:05 while sales continue to 2026-11-27; 2 `SaleMade` jobs queued 2026-11-14 17:37 are still unprocessed (attempts 0); `schedule:list` shows the schedule is registered, so the code is fine — the cron call is missing. **Needs a hPanel cron (user action).** |
| R2 | **Tests cannot see database-engine problems.** All PHPUnit tests run on SQLite. Real production defects this engagement that SQLite could not catch: `sale_payments.method` silently lost `'gateway'` for 5 weeks (MySQL ENUM), a `GROUP BY` that MariaDB 10.4/MySQL 8 reject, `DATE_FORMAT`. Row locking and deadlock behaviour are not testable at all in the suite. | High | **CONFIRMED** | incidents `U6QFBH`/`W7SJ5W`, local MariaDB 10.4 run |
| R3 | **No CI quality gate.** Nothing runs tests before a deploy; production runs PHP 8.3, tests run on 8.2. | High | **CONFIRMED** | no pipeline file; version check |
| R4 | **Duplicate billing.** A page remount after the confirm sheet closed left an already-billed cart on screen ("press bill again"). Fixed and deployed. Production still holds 17 pairs of identical bills by the same cashier within 3 minutes (5 of them 2–7 s apart) that need owner review. | High | **CONFIRMED (cause)** · **SUSPECTED (how many real duplicates)** | browser reproduction; production read-only query |
| R5 | **Cross-branch accounting.** Three reporting bugs found in the branch/pool logic (voided bills counted in branch reports; a refund taken at the sibling counter missing from the product table; returns booked in the wrong branch). Policy now changed to "return at the selling shop" (committed, **not deployed**). | High | **CONFIRMED** (fixed) | tests + production data |
| R6 | **Unbounded growth.** Low-stock alerts create one notification row per low item × owner × day, never pruned: 3,351 rows in 18 days at today's size (the largest table, 22% of the DB). Backups also unbounded. The de-dup query for the alert job reads `data->product_id` (JSON path, no index) once per product → quadratic as the table grows. | Medium–High | **CONFIRMED** (growth) · **SUSPECTED** (job slowdown at scale) | table sizes; `SendLowStockAlerts` |
| R7 | **Sessions, cache and queue share the business database; the shared server has hit its connection ceiling.** | Medium | **CONFIRMED** (facts) · **SUSPECTED** (user impact) | `Max_used_connections`; incident burst |
| R8 | **Tenant isolation** relies on a global scope plus hand-written `withoutGlobalScopes()` in many controllers (it caused R5). 11 cross-shop probes passed; the other ~330 `/app` routes are untested for IDOR. | Medium | **SUSPECTED** | spot checks only |
| R9 | **Costing/valuation semantics unproven.** Supplier stock value is not FIFO; the expected values in the brief (e.g. 100 bought, 40 sold, 5 returned) have not been asserted against the ledger. An over-count (৳25,000 at one shop) was found and fixed earlier. | High | **SUSPECTED** | T-INV-02 |
| R10 | **Restore never tested.** Backups exist, but no restore into a clean database has been run. | High | **NOT TESTED** | — |
| R11 | **Scale behaviour unmeasured.** Full-catalogue POS mode switches to search mode above 1,500 products; stock-value, exports and several reports aggregate in PHP. No load or soak test has ever been run. | Unknown | **NOT TESTED** | — |

---

## 3. Load balancing — is it needed?

**Not on current evidence.** Load testing (how much one node can take) and load balancing (spreading traffic over several nodes) are different things.

* The measured real traffic is tiny (busiest day 42 bills). The application and database sit on one hosted node; there is nothing to balance *between*.
* The observed pressure points are not CPU-bound web traffic: they are the shared database's connection ceiling (R7), the single cron entry (R1) and per-request query counts (currently 13–31 queries for the main screens, measured).
* A load balancer would not help with R1, R6 or R7.
* **Decision rule for later (to be filled by Phase 7 measurements):** consider horizontal scaling only if sustained PHP-worker saturation or p95 latency above target is *measured* at the traffic level the business expects. Until then the work is: measure, fix queries, bound growth.

---

## 4. Tests actually executed so far (with results)

Environment key: **PHPUnit** = SQLite in-memory, PHP 8.2 · **QA-DB** = isolated local MariaDB 10.4 database `zaylotix_qa`, real browser (Chrome via Playwright, mobile viewport) against `php artisan serve` · **PROD-RO** = production, read-only.

| Suite | Env | Result |
|---|---|---|
| Full PHP test suite | PHPUnit | **2,061 passed**, 0 failed (13,826 assertions) — includes the 64 Phase 3 tests, §9 |
| Full JS suite | Vitest | **402 passed**, 0 failed |
| Full migration chain from empty database | QA-DB | passed (28 s) |
| Self-check + every parameterless `/app` page, 4 paid shops | PROD-RO | 79 pages × 4 shops, **0 FAIL**; 1 SLOW (`serial-settings`, 135 queries, 63 ms) — fixed locally, not deployed |
| Real-browser page sweep | QA-DB | 78 pages: 50 OK, 27 feature-gated 403 (expected), 1 HTTP 500 (`/app/online-orders`, MariaDB 10.4 `GROUP BY`) → fixed, deployed |
| Checkout via UI, DB verified (stock, pool, payment rows, stock value) | QA-DB | 9/9 |
| Void + return via UI, DB verified | QA-DB | 11/11 |
| First action after login (CSRF) | QA-DB | 3/3 (after fix) |
| Receipt shown after billing, billed cart does not return | QA-DB | 6/6 (after fix) |
| Double-tap / triple-click billing, offline sale then sync | QA-DB | 8/8 |
| Cross-shop isolation (anonymous, other shop, admin panel) | QA-DB | 11/11 + 3/3 |
| Hardware-scanner input path | QA-DB | 4/4 |
| Branch 2: sales, one invoice series, 10 concurrent sales, last-unit race, staff lock | QA-DB | 17/17 |
| Branch 2: catalogue sync, price sync, damage/purchase/stock-count at the branch, return, wrong-shop pin, shared customer, final parity | QA-DB | 25/26 — the one FAIL is a QA-fixture artefact (demo articles have no manufacturer/cost code, so a later-added size gets no barcode) |
| Search-box barcode typing | QA-DB | 7/8 — the FAIL is a test-semantics mistake (a human typing in the search box searches by name; scanners use a separate path, covered above) |
| Receipt QR (default off, shop QR on, no rating QR) | QA-DB | 10/10 |
| Online order discount (line + overall), invoice, COD, stock | QA-DB | 16/16 |
| Exchange money: costlier, cheaper, equal, line discount, bill discount, new-item discount, bKash, credit sale refund, online order, double submit | QA-DB | 33/33 (after fixing two test-side mistakes) |
| Online lifecycle: cancel, deliver, return; profit page vs raw rows vs P&L | QA-DB | 21/21 |
| Return/exchange only at the selling shop (screen + server + normal path) | QA-DB | 17/17 |
| Offline + online + total profit equals the P&L gross profit | PROD-RO | identical for all 4 paid shops, today / this month / 30 days (difference 0.00); product-table reconciliation showed a ৳350 gap at one shop → traced and fixed (not yet deployed) |

**Defects found and fixed during this engagement:** billed cart returning after checkout (R4); stale CSRF token after login; `/app/online-orders` 500 on stricter SQL; voided sales counted in branch reports; refund at the sibling counter missing from the product table; `gateway` payment method missing from the ENUM; colour case mismatch (`Pink`/`PINK`) breaking branch sync; `/app/returns` 1,400 queries; serial-settings N+1; Bluetooth bill print hanging forever.

**Limits of the above (be honest):** the Playwright scripts are plain JavaScript kept outside the repository (not yet in CI); they ran against a local MariaDB 10.4 and a seeded footwear/two-branch dataset, not against production data volumes; no run used more than 10 simultaneous requests.

---

## 5. Storage and scale model

Built **only from production measurements** (`information_schema`, 2026-11-27). Sizes are *table data + index*; the database's real on-disk footprint can be larger (the engine reports 12 MB of reserved free space inside the tables today).

Measured ratios per `product_variants` row: products 0.119 · stock intakes 0.292 · label prints 0.379 · supplier lots 0.136 · colour barcodes 0.133. Bytes per row (data + index): variant 311 · product 677 · intake 343 · label print 302 · lot 398 · colour barcode 247.
Bytes per bill (sale + lines + payments + activity rows): **≈ 1.7 KB**. Low-stock alert row ≈ 1.2 KB. Image average 306 KB.

Assumptions: (1) tiers count **rows in `product_variants`** — a pooled branch holds its own copy of every variant, so a two-branch business is ×2 of its catalogue; (2) 8.4 variants per product (measured); (3) the "high" column adds 30% to index bytes for random-key indexes (barcodes) — an estimate, not a measurement; (4) alert rows scale with the share of variants that are low on stock (1.9% of variants per day, measured while cron ran) and are never pruned; (5) the dump is ≈ 34% of table size (5.9 MB / 17.4 MB), catalogue-only here; (6) bill volumes are *scenarios*, not forecasts.

| tier | variants | products | catalogue, DB (low – high) | one year of bills at 100 / 1,000 / 5,000 per day | low-stock alerts per year (unpruned) | one nightly dump (catalogue) | images if **every** product had 1 photo |
|---|---:|---:|---|---|---|---|---|
| today (measured) | 9,985 | 1,189 | 7 – 8 MB | 58 MB / 584 MB / 2.85 GB | 82 MB | ~3 MB | 356 MB |
| 10,000 products | 84,000 | 10,000 | 56 – 65 MB | same | 691 MB | ~22 MB | 2.9 GB |
| 100,000 variants | 100,000 | 11,905 | 66 – 78 MB | same | 822 MB | ~26 MB | 3.5 GB |
| 500,000 variants | 500,000 | 59,524 | 330 – 389 MB | same | 4.0 GB | ~132 MB | 17.4 GB |
| 1,000,000 variants | 1,000,000 | 119,048 | 661 – 777 MB | same | 8.0 GB | ~264 MB | 34.8 GB |

Reading it: **storage is not the constraint.** The catalogue itself is under 1 GB even at a million variants. What actually grows fastest is *bills* (at 5,000/day, 2.9 GB/year) and *unpruned alert rows* (already larger per year than the whole catalogue). Images are a policy question: today 0.2% of rows have a photo. Backup storage is unbounded because nothing deletes old dumps (30 daily dumps of a 1M-variant database ≈ 8 GB before transactions).
Query time, not bytes, is the open question at scale — that is Phase 7.

---

## 6. Phase 2 — the testing roadmap

Priority: P0 = before anything else · P1 · P2. Risk = business impact if the scenario fails. "Auto" = can run unattended in CI.

### Phase 3 — critical functional (P0)

| ID | Category | Module | Scenario | Expected result | Risk | Tool | Auto | Pri | Depends | Pass / fail |
|---|---|---|---|---|---|---|---|---|---|---|
| F-01 | Blackbox/Functional | POS checkout | valid, empty cart, qty 0/negative/huge, oversell flag, split tender, credit sale, wrong shop pin, duplicate client UUID | totals, stock, cash, due, payment rows consistent; invalid input → 422 with message | Critical | PHPUnit + Playwright | Yes | P0 | seeded shop | every assertion holds; no 5xx |
| F-02 | Functional | Returns/Exchange | all exchange permutations (done manually, 33 cases) + partial returns, damaged/lost, window expiry, owner override | money/stock/ledger/reports agree | Critical | PHPUnit | Yes | P0 | F-01 | cash delta = documented formula |
| F-03 | Functional | Purchases & returns to supplier | cash/bank/credit, receive, partial receive, supplier return, cost change | payable, cash, stock, lot rows consistent | Critical | PHPUnit | Yes | P0 | — | ledger = stock |
| F-04 | Functional | Customer dues | partial payment → due → full payment → advance → void payment | customer balance, cash, per-invoice view | High | PHPUnit | Yes | P0 | F-01 | balances equal sum of entries |
| F-05 | Functional | Online orders | create, discount, cancel, deliver, RTO, COD settle | stock and profit move only at the documented states | High | PHPUnit + Playwright | Yes | P0 | — | as §4 |
| F-06 | Functional | Branch/pool | sale/return/transfer/damage/count at either branch | pooled stock identical; books separate | Critical | PHPUnit + MariaDB | Yes | P0 | MariaDB job | zero parity mismatches |
| F-07 | Whitebox | Money maths | every `round()/min()/max()` on discounts, VAT, service charge, loyalty, coupons | boundary values never go negative or exceed total | High | PHPUnit (+ property tests) | Yes | P1 | — | invariants hold for generated inputs |

### Phase 4 — stock, supplier, variant, serial integrity (P0)

| ID | Category | Module | Scenario | Expected | Risk | Tool | Auto | Pri | Depends | Pass / fail |
|---|---|---|---|---|---|---|---|---|---|---|
| T-INV-01 | Integrity | Stock ledger | Opening + in − out = closing after every movement type (sale, void, return, exchange, damage, count, transfer, purchase, supplier return) | identity holds per variant, per branch | Critical | PHPUnit + SQL invariant command | Yes | P0 | — | 0 violations |
| T-INV-02 | Integrity | Supplier valuation | the brief's example (100 @ ৳100, sold 40, returned 5 → 55 left) under single supplier, many suppliers, many cost levels, lot-tracked and untracked shops; supplier change | value = ledger; costing method documented | Critical | PHPUnit | Yes | P0 | confirm method with owner | matches hand-computed values |
| T-INV-03 | Integrity | Variants/barcodes | duplicate cell, case/space variants (found `Pink`/`PINK`), unique barcode per shop, delete with history, bulk create 1,000+ | no duplicates; history intact | High | PHPUnit | Yes | P0 | — | 0 duplicates |
| T-INV-04 | Integrity | Serial/lot/expiry | duplicate rejection, sale/return/transfer of a serial, lot FEFO, expired stock blocked | one owner per serial; expired never sold | High | PHPUnit (MariaDB) | Yes | P1 | — | no double-allocation |
| T-INV-05 | Concurrency | Pool writers | N parallel sales/purchases/returns/transfers on one variant, last-unit race, deadlock retry | no negative stock, no lost update, exactly-once | Critical | Playwright/HTTP workers vs MariaDB; PHP parallel | Partly | P0 | MariaDB service | final stock = initial − Σ accepted |
| T-INV-06 | Integrity | Reports ↔ ledger | stock value, supplier report, profit by channel, product profit, branch compare | each equals an independent SQL computation | High | SQL oracle + PHPUnit | Yes | P0 | — | difference 0.00 |

### Phase 5 — Playwright E2E (P0/P1)

| ID | Category | Module | Scenario | Expected | Risk | Tool | Auto | Pri | Depends | Pass / fail |
|---|---|---|---|---|---|---|---|---|---|---|
| E-01 | E2E | Journeys 1–7 of the brief | product→purchase→stock→sale; supplier valuation; variant→barcode→billing; partial pay→due→full pay; sale→return→reconcile; branch transfer; report→filter→PDF/Excel | each ends with DB-verified state | Critical | Playwright (TypeScript) + `data-testid` | Yes | P0 | repo-owned project, seed command | green; no console errors; no failed critical request |
| E-02 | E2E | UI hygiene | dead links, stuck spinners, horizontal overflow at 360–414 px, overlapping sheets, missing validation, double submit | none | Medium | Playwright | Yes | P1 | — | zero findings |
| E-03 | E2E | Exports/imports | PDF/CSV/Excel content equals screen; CSV/XLSX import with bad rows | file totals = DB; bad rows rejected with reason | High | Playwright + file parsing | Yes | P1 | — | totals identical |
| E-04 | E2E | Offline | sell offline, reconnect, branch switch while queued | exactly-once sync; wrong-shop 409 | High | Playwright network control | Yes | P0 | — | as §4 |
| E-05 | Compat | Browsers/devices | Chrome Android (primary), Samsung Internet, Safari iOS, desktop Chrome/Edge/Firefox; WebView | core journeys work or fail gracefully | Medium | Playwright projects + real-device spot check | Partly | P2 | — | matrix filled |

### Phase 6 — regression (P0)

| ID | Category | Scenario | Expected | Risk | Tool | Auto | Pri | Depends | Pass / fail |
|---|---|---|---|---|---|---|---|---|---|
| G-01 | Regression | Change→module dependency matrix (variants, billing, schema, reports) and the test sets each triggers | matrix in repo; every PR runs its set | High | script + CI | Yes | P0 | CI | matrix enforced |
| G-02 | Regression | Baseline comparison before blaming a change | failures reproduced on the previous commit | Medium | CI matrix | Yes | P1 | CI | — |

### Phase 7 — performance and scale (P1; **not executed**)

| ID | Category | Scenario | Expected | Risk | Tool | Auto | Pri | Depends | Pass / fail |
|---|---|---|---|---|---|---|---|---|---|
| P-01 | Scale data | factory/seeder generates 10k products, 100k/500k/1M variants with intakes, labels, lots, serials, sales, notifications in an isolated MariaDB | reproducible dataset | — | Laravel factories/chunked inserts | Yes | P1 | MariaDB 11.8 container | dataset loads |
| P-02 | Performance | login, dashboard, product/variant search, barcode lookup, POS open, stock page, supplier valuation, accounts, reports, PDF/Excel export | p50/p95/p99, query count, memory per endpoint at each tier | High | k6 + query log + `EXPLAIN` | Yes | P1 | P-01 | thresholds agreed *before* running |
| P-03 | Load | 10/50/100/(500 if the box allows) mixed-behaviour users: billing, search, stock, reports | error rate, p95 vs target; first bottleneck named | High | k6 | Yes | P1 | P-01 | targets agreed first |
| P-04 | Stress/spike/soak | ramp to failure, 10× spike, 8–12 h soak; recovery; connection exhaustion; queue backlog; memory growth | no data corruption after overload; recovery without manual steps | High | k6 + monitoring | Partly | P2 | P-03 | none lost/duplicated |
| P-05 | Optimisation | missing indexes, N+1, unbounded queries, PHP-side aggregation (stock value, exports), the low-stock de-dup query | each fix justified by a measurement | Medium | `EXPLAIN ANALYZE`, slow log | No | P1 | P-02 | measured gain |

### Phase 8 — security and reliability (P1; mostly **not executed**)

| ID | Category | Scenario | Expected | Risk | Tool | Auto | Pri | Depends | Pass / fail |
|---|---|---|---|---|---|---|---|---|---|
| S-01 | Security | IDOR sweep over all ~336 `/app` routes: every id-taking route probed with another shop's / branch's ids and as cashier | 403/404, nothing readable or writable | Critical | generated probe from `route:list` | Yes | P0 | two seeded shops | 0 leaks |
| S-02 | Security | auth/session/CSRF/rate-limit/password reset; cookie flags; mass assignment; file upload types/size; SQLi/XSS on every free-text input | refused or escaped | High | Playwright + ZAP baseline (local) | Partly | P1 | — | no confirmed finding |
| S-03 | Security | exports contain only authorised data; staff permission matrix enforced server-side | as stated | High | PHPUnit | Yes | P1 | — | matrix verified |
| S-04 | Security | `composer audit`, `npm audit` | no critical advisory | Medium | CLI | Yes | P1 | — | none critical |
| B-01 | Recovery | restore the newest dump into an empty database, run self-check + a business journey | restored system works | Critical | mysql + self-check | Yes | P0 | — | self-check passes |
| B-02 | Recovery | failed deploy / migration rollback rehearsal | previous state recoverable | High | local rehearsal | Partly | P1 | — | documented and timed |
| B-03 | Reliability | cron/queue liveness: alert if no scheduled run for 24 h; failed jobs; retry; duplicate execution; DB-down behaviour | silent failure impossible | High | health endpoint + external check | Yes | P0 | R1 fixed | alarm fires in a drill |
| B-04 | Reliability | retention for backups, notifications, activity logs | bounded growth | Medium | command + test | Yes | P1 | decision | size stays flat |

### Phase 9 — CI/CD and production readiness (P0 for the pipeline itself)

| ID | Category | Scenario | Expected | Risk | Tool | Auto | Pri | Depends | Pass / fail |
|---|---|---|---|---|---|---|---|---|---|
| C-01 | CI | GitHub Actions: PHP 8.3, MariaDB 11.8 service, `composer audit`, syntax, PHPUnit **on SQLite and on MariaDB**, Vitest, build, Playwright critical set, artifacts | stops on any failure | High | GitHub Actions | Yes | P0 | repo on GitHub (it is) | red blocks merge |
| C-02 | CI | staging smoke + `zaylotix:self-check --sweep` after deploy; manual approval before production; secrets only in the secret store | no unapproved deploy | High | Actions environments | Yes | P1 | staging target | gate observed |
| C-03 | Readiness | pre-deploy backup, migration compatibility, rollback note, cache/queue restart, health check | checklist enforced | High | script | Yes | P1 | — | checklist green |

---

## 7. Decisions / approvals needed (updated 2026-11-29 — Phase 3 and the stability round are done; the merged to-do list is `docs/MASTER_QA_PLAN.md` §5)

0. **From Phase 3:** the owner decided D2, D7, D8, D12 and D14 on 2026-11-28 and they are live (§10). The remaining ones (**D1, D3, D4, D5, D6, D11**) were handed to the engineer's judgement by the owner on 2026-11-29 ("understand the shops' situation and decide") and are done — §12. Their deploy still waits for the owner's "go".
0b. **From the stability round (§11):** (a) ~~deploy the stability fixes~~ — **done 2026-11-29 (§11.8)**; (b) update the 39 vulnerable PHP dependencies — **needs approval** (§11.5); (c) keep, raise or lower the 60-second request deadline (one constant); (d) performance targets before Phase 7 (item 5 below).
1. **Cron (R1)** — add one Hostinger cron entry that calls `php artisan schedule:run` every minute for the production app. Everything in R1 resumes (including nightly backups and subscription expiry). *Owner action; nothing in the code needs to change.*
2. **Environment for MariaDB-backed tests** — a local/CI MariaDB 11.8 matching production (the local server is 10.4).
3. **Costing method** — confirm how supplier stock value must be computed for non-lot shops (current cost vs lot cost) so T-INV-02 asserts the right thing.
4. **Retention policy** — how long to keep backups, alert notifications and activity logs (R6).
5. **Performance targets** — agreed p95 / error-rate numbers *before* Phase 7 is run.
6. ~~Deploy of `d7705fba` (ZV-sticker resolver recursion fix)~~ — **done:** it is an ancestor of `bba9d586` and went live in the 2026-11-28 deploy (`1a6a0fb9` → `bba9d586`, §10.6).
7. Any code change to business-critical logic will be proposed first (root cause, modules, fix, regression risk) and **will not be made without approval**.

## 8. NOT EXECUTED (explicitly)

Load, stress, spike and soak tests · any run above 6 simultaneous requests (Phase 3 raced up to 6; the earlier branch test used 10) · scale datasets (10k–1M variants) · restore test · XSS/SQLi/upload/rate-limit probes · browsers other than Chrome · real-device WebView · import/export file-content tests · CI pipeline (none exists) · coverage measurement (no driver installed) · MariaDB 11.8 (all local MariaDB runs are 10.4) · several failing requests at once, very large reports/dropdowns under load, overlapping modals at every width, a tab returning from a long background idle (§11.7) · see §9.5 for the Phase 3 items that were planned but not run. (*Dependency audits* were executed on 2026-11-29 and are no longer on this list — §11.5.)

---

## 9. Phase 3 — critical functional testing (executed 2026-11-27)

Rules followed: nothing was run against production; PHPUnit uses an in-memory SQLite database; the concurrency harness refuses to start on any database but `zaylotix_qa`; **no business-critical code was changed** — every defect below is a *proposal waiting for approval*. Every figure in a test is read straight from the tables (independent oracle), never from the application's own report code, unless the report *is* what is being tested.

### 9.1 What was executed

| Area | File(s) | Method | Passed | Defect reproductions (fail by design) |
|---|---|---|---|---|
| A. Sales, billing, payments, dues, refunds | `tests/Feature/Phase3/P3SalesMoneyTest.php` | sale→void round trip for 5 bill shapes (plain, decimals+line discount, bill discount, split cash+bKash, credit); full return; partial return then void; credit-sale due/cash split; 10 refused-checkout shapes with zero side effects; last pieces; replayed `client_uuid`; customer payment + void + overpayment; loyalty points earn/return/void | 14 | 2 (D1, D2) |
| B. Purchases, supplier returns, balances | `P3PurchaseSupplierTest.php` | cash/credit purchase ↔ supplier return round trips; payable arithmetic to the cent; overpaying a supplier refused; pending purchase received once; weighted-average blend; latest-cost overwrite; past bills keep their cost snapshot; refused purchases; supplier delete/merge | 12 | 1 (D3) |
| C. Stock movement and reconciliation | `P3StockIdentityTest.php` | **seeded random days** (3 seeds × 45 steps of sell/void/return/purchase/supplier-return/damage/count) checked after every step against an independent model, *size stock and article stock*; damage beyond stock refused; count absolute; transfers conserve stock; transfer outside the business refused | 7 | 0 |
| D. Supplier-wise valuation | `P3SupplierValuationTest.php` | the brief's example (100 @ ৳100, sold 40, 5 returned to the supplier → 55 × 100 = **৳5,500** for that supplier, card = report = hand value); two suppliers at two prices; lot depletion order; return into the exact lot; damaged return; stock count FIFO; supplier-return lot priority | 9 | 3 (D4, D5, D6) + 1 pinned decision (D7) |
| E. Variants, barcodes, serials | `P3VariantBarcodeSerialTest.php` | colour×size grid; double/re-cased submits never duplicate a size+colour; barcode unique per shop but reusable across shops; delete releases the barcode and keeps history; serial sold→returned→sold, void restores the unit, damaged return does not | 9 | 1 (D9) + 1 pinned decision (D8) |
| F. Tenant and branch isolation | `P3TenantIsolationTest.php` | static audit of every model with `shop_id`; **generated probe** of every `/app` route that binds a model, all verbs, aimed at another shop's rows (**139 requests, 40 model classes, 0 leaks**, one route answered 422 = inconclusive); positive control (the owner reaches real pages with the same probe); **15 valid-payload attacks with another shop's ids in the body** (checkout, return, void, payments, purchase, damage, count, transfer…) → books unchanged; sibling branch cannot void/edit/stock-in | 5 | 0 |
| G. Concurrency (real parallel processes on MariaDB) | `tests/QA/concurrency/run.php` + `worker.php` | 14 scenarios against `zaylotix_qa` (Baby Park main + pooled branch): last piece (same shop, across both branches), same bill ×6, void ×5, return ×5, return-vs-void, purchases ×6, expenses ×6, supplier returns ×6, supplier payments ×4, paid stock-in ×4, due collection (same customer ×6, different customers ×4 and ×2), **every cash-moving screen at once**, **POS checkout vs supplier return of the same article** | first run (11 scenarios × 3 rounds): 8 clean · **after the D10 fix: all 14 × 5 rounds = 70 rounds clean** | before the fix 5 scenarios failed (S6, S8, S10, S12 paid stock-in, S13 mixed, S14 POS vs supplier return) → all D10, now fixed |
| H. Report and financial reconciliation | `P3ReconciliationTest.php` | **seeded random days** (3 seeds × 40 steps through 10 money screens): *cash + customer dues* and *supplier payables* rebuilt from raw ledgers after every step; stored bill profit = arithmetic of its lines; profit report = stored profit − refunds + returned cost (live bills); **10 reports against a returned-then-voided bill next to a live one (D13 fix)**; live-bill return control | 8 | 2 (D12, D14) |

**Totals.** New PHPUnit tests: **64 executed and passed** (default run: 61 from the first pass + 3 added with the D13 fix), **9 executable defect reproductions** still open (D1, D2, D3, D4, D5, D6, D9, D12, D14 — run with `php artisan test --group=phase3_defect`; they fail today and are excluded from the default run in `phpunit.xml`). Harness: first run 33 race rounds (24 clean, 9 with deadlock errors); **after the D10 fix 70 rounds, all clean**. **Full PHP regression after the D13 and D10 fixes: 2,061 passed, 0 failed (13,826 assertions)** — before Phase 3 it was 1,997 (11,883), the difference is exactly the 64 new tests; the 9 defect reproductions are excluded from that run by design. The JS suite was not re-run (no JS file changed; 402 passing at its last run). Blocked: none. Not executed: §9.5.

### 9.2 Confirmed working (evidence, not assumption)

- A sale followed by its void restores cash, bank, size stock, article stock, customer due and loyalty points exactly, for plain, decimal, discounted, split-tender and credit bills.
- A refused checkout (over/under-payment, quantity beyond stock, fractional/zero/negative quantity, negative discount, unknown product, empty cart, unknown payment method) changes nothing at all and answers a clean 4xx, never a 5xx.
- The same bill sent six times at the same instant creates **one** bill, takes the stock and cash **once**.
- One piece left, six cashiers (same shop) or three at each of the two pooled branches: **exactly one sale**, stock ends at 0, never negative, cash moves once.
- The same bill voided by five tabs: reversed once. The same piece returned by five tabs: refunded once. A return racing a void: books whole either way.
- Stock = independent model after every applied step of 3 seeded random days (45 steps each, size and article); article stock = sum of its sizes at every step.
- Cash + customer dues and supplier payables equal the ledgers after every applied step of 3 seeded random days (40 steps each; a step is skipped when it does not apply, e.g. nothing to void yet).
- Supplier valuation: the brief's example gives ৳5,500; lots follow sales, returns, counts and supplier returns exactly.
- A stranger shop gets 403/404 from every probed route and cannot move money or stock with another shop's ids in the body; the other shop's tables were byte-identical afterwards.

### 9.3 Bug register (fixed on the owner's approval: D13, D10 on 2026-11-27 and D2, D7, D8, D9, D12, D14, D15 on 2026-11-28 — details in §10; D1, D3, D4, D5, D6 fixed and D11 closed on 2026-11-29 on the owner's "decide yourself" — details in §12; **none open**)

Severity = business impact. "Approval" = I will not touch this until you say so.

| ID | Sev | What happens (reproduced) | Root cause | Proposed fix | Regression risk | Re-test after fix |
|---|---|---|---|---|---|---|
| **D13** ✅ **FIXED 2026-11-27** | **Medium** | A bill with a return is later **voided**: the profit report keeps subtracting the refund. Example: sale 200, return 1 piece (100), void → sales 0 but *returns 100* → gross profit **−40** on a day with no real sale. Cash is correct; only the report is wrong. | `Reports::rangeStats()` sums `returns` by date without checking that the bill still counts (bills do — `voided_at IS NULL`). Voiding after a return is allowed since Phase 39. | **Done (approved):** new `SalesReturn::onLiveBills()` scope — a return counts only while its bill is not voided/not-counted (legacy returns without a bill are kept; cross-branch returns are judged by the bill they point at). Applied to every report that sums `returns`: `rangeStats`, `combinedRangeStats`, `cashierCashBreakdown`, `productStats`, `categoryReport`, `salespersonProfitReport`, `branchSaleLines`, `variantProfitReport`, `profitByChannel`, `productProfitByChannel` and the Accounts "total returns" figure. Cash, stock and the void logic are untouched. | Low-medium (report arithmetic only). | **Verified:** the former defect test now passes in the default run; a new test builds a returned-then-voided bill next to a live bill of the same products and checks 10 reports show only the live bill; a control proves a return on a live bill still reduces every figure; full suite green. Deployed 2026-11-28; production re-checked read-only afterwards (§10.4, §10.6). |
| **D10** ✅ **FIXED 2026-11-27** | **Medium** (availability, no data loss) | Two or more people entering a **purchase**, an **expense**, or collecting **dues from different customers** within the same few milliseconds: one request fails with the "সার্ভারে সাময়িক সমস্যা হয়েছে… (রেফারেন্স …)" screen (HTTP 500, MariaDB deadlock 1213). Measured: purchases ×6 → 4 failed; expenses ×6 → 2–5 failed; dues ×4 → 3 failed; dues ×2 → 1 failed (10/10 rounds). **The books stayed exact in every round** (stock, cash, due all matched the accepted requests). | A child row (`purchases`, `expenses`, `payments` …) is inserted first (MariaDB takes a *shared* lock on the parent `shops` row for the foreign key), then `UPDATE shops SET cash_balance` needs an *exclusive* lock — two such requests wait on each other. Paths that lock the shop row first (POS checkout, returns, void, loans, salary, partners, rentals) are immune — S1–S5 and S9 are clean. | **Done (approved):** one rule, one helper — `App\Support\ShopLock` (`acquire()` / `acquireIfPaid($method)`) takes the shop row as the **first** statement of the transaction, before any customer/supplier/product lock, exactly as POS already does (order: shop → customer/supplier → product). Added to: `ExpenseController`, `PurchaseController` (store + receive), `PaymentController` (collect, collect-full, void), `AdSpendController`, `PurchaseOrderController` (receive), `SupplierReturnController` (cash/bank settlement), and the five paid stock-in paths (`ProductController`, `ProductVariantController` ×2, `ProductSourceController` ×2, `OpeningStockController`). The lock is only taken when money really moves (cash/bank + a payee), so credit and unpaid stock-ins are not serialised. Untouched by design: `SupplierPaymentController` (its first statement already is the shop update; harness S11 was clean). | Medium — lock order must stay shop → customer/supplier → product everywhere. | **Verified on MariaDB 10.4 with real parallel processes:** before → purchases ×6: 4 failed, expenses ×6: 2–5 failed, dues ×4: 3 failed, paid stock-in ×4: 1–3 failed, **POS checkout vs supplier return of the same article: all 3 checkouts failed (S14)**, mixed screens at once: 3–5 of 7 failed (S13; even POS checkouts crashed). After → all 14 scenarios × 5 rounds = **70 rounds, 0 violations, 0 server errors**; every accepted request is reflected exactly in stock and cash. Full suite green. |
| **D14** ✅ **FIXED 2026-11-28 — see §10** | **Medium** (found while fixing D13) | The **multi-branch combined report** (Reports page for an owner with branches, and the company dashboard's per-branch table) counts **voided bills** as sales and profit. Reproduced: one live bill 200 + one voided bill 500 → combined sales **700** (single-shop report says 200), 2 bills instead of 1. Applies to any business with a branch (Baby Park, Liberty) whenever that owner opens the combined view; not yet measured on production. | `Reports::combinedRangeStats()` (and `companyBranchBreakdown()` through it) builds its sales query with `withoutGlobalScopes()` to reach sibling shops, which also removes `Sale`'s own "active" scope (`voided_at IS NULL AND counted_in_reports`). The branch product/variant reports were fixed for this on 2026-11-26; this one was missed. | Add the two conditions back to the combined sale query (`whereNull('voided_at')->where('counted_in_reports', true)`), as `branchSaleLines()` already does. | Low-medium (report arithmetic; the numbers the owner sees will drop by the voided bills). | defect test D14 (reproduces today); company-dashboard and branch-report tests; compare combined vs the sum of each shop's own report on production (read-only) |
| **D15** ✅ **FIXED 2026-11-28 — see §10** | Low-medium (found while building D2) | Voiding an **exchange bill** took its "trade credit" tender off the **bank balance** as if it were bank money (bank 500 → 400 in the test). | `SaleReversal` reverses every tender line that is not cash/COD into `bank_balance`; `trade_credit` — the credit of the goods the customer handed back — is not money. | Skip `trade_credit` in the reversal, like `cod`. | Low. | `P3RefundChannelTest` |
| **D4** ✅ **FIXED 2026-11-29 — see §12** | **Medium** (lot-tracked shops, e.g. SEAMAN) | Voiding a bill gives the pieces back to the size and the article but **not to the supplier lot** they came from → lots add up to less than the shelf; the supplier report moves the difference to the article's supplier/"unknown"; scanning that lot's sticker says "out of stock". | `SaleReversal::reverse()` has no `product_source_id` handling (the return path has it). | Restore the not-yet-returned quantity into `sale_items.product_source_id`'s lot, as `ReturnController` already does. | Low-medium. | defect test D4; `SupplierStockValueTest`; sale→void→lots round trip |
| **D5** ✅ **FIXED 2026-11-29 — see §12** | **Medium** (lot-tracked shops) | A damage write-off lowers the size/article stock but **no lot** → lots run *ahead* of the shelf. With D4 this is the likely source of the 2026-11-25 SEAMAN case (46 in lots, 22 on the shelf). | `DamageController` never touches `product_sources`, although `damages.product_source_id` exists. | Same FIFO decrement `StockCountController` uses (or the lot named on the damage). | Low-medium. | defect test D5 |
| **D12** ✅ **FIXED 2026-11-28 — see §10** | **Medium** (owner decision made) | Credit bill 150 (10 paid). Customer pays 100 at the due screen *without choosing an invoice*. Bill is voided. Due → 0, but the 100 stays in the drawer and is **recorded nowhere as the customer's** (advance stays 0). Collections that *are* linked to the invoice do become advance (Phase 39). | `SaleReversal` deliberately ignores unlinked collections ("can't be attributed to this bill"), and clamps due at 0. | Decide: turn the excess into advance/store credit (recommended), or refund, or leave. | Low if advance. | defect test D12; reconciliation random day with voids enabled |
| **D3** ✅ **FIXED 2026-11-29 — see §12** | **Medium** | Goods received through the **Purchases** screen never reach the intake ledger (the Stock page's stock-in does) → "how much came in" per supplier is understated. | `PurchaseController::applyEffects()` never calls `IntakeLedger::record`. | Record in both the variant and plain paths. | Low. | defect test D3; `SupplierFlowReportTest` |
| **D2** ✅ **FIXED 2026-11-28 — see §10** | **Medium** (owner decision made) | A bill paid by **bKash** is refunded: the bank balance keeps the money, the cash drawer pays it (bank +100 too high, cash −100). | Refunds always debit `cash_balance`, the tender credited `bank_balance`. | Decide: refund through the original channel, or keep "from cash" but move the same amount bank→cash in the books. | Medium (money). | defect test D2; exchange matrix (33 cases) |
| **D6** ✅ **FIXED 2026-11-29 — see §12** | Medium-low | Supplier report: *received* is attributed by the lot's supplier, *sold* by the **article's** supplier → for an article bought from several suppliers the per-supplier "ever received/sold" figures are wrong, and sold pieces can show as "supplier unknown". | `AccountsController::supplierFlows()` uses `COALESCE(m.supplier_id, p.supplier_id)` for sales. | Resolve sold lines through `sale_items.product_source_id → product_sources.supplier_id` first. | Low (report only). | defect test D6; `SupplierFlowReportTest` |
| **D9** ✅ **FIXED 2026-11-28 with D8 — see §10** | Low-medium | Registering an IMEI that already exists (or twice in one pasted list) → crash screen (HTTP 500). Nothing is corrupted (rolled back, verified). | Only the database unique index stops it; no validation. | Validate the list (duplicates inside it, and against the shop's serials) and return an `imeis` error. | Low. | defect test D9; `SerialTrackingTest` |
| **D1** ✅ **FIXED 2026-11-29 — see §12** | Low | Three one-piece returns of one ৳290 bill refund ৳290.01 in total (1 paisa). | `lineRefundAndCost` rounds each unit's proportional share separately. | Let the last return of a line take the remainder (`paid − already refunded`). | Medium-low (central money formula). | defect test D1; exchange matrix |
| **D11** ✅ **CLOSED 2026-11-29 — see §12** | Low (audit trail) | `returns.applied_to_due` is yes/no: **how much of a refund reduced the due vs left the drawer is not stored**, so cash cannot be rebuilt from the ledger and the void's netting has to re-derive the split proportionally. | column design | add `due_applied` / `cash_paid` amounts (additive migration; history cannot be back-filled exactly). | Low. | reconciliation test can then check cash and dues separately |
| **D7** ✅ **FIXED 2026-11-28 — see §10** | Decision (made) | In a lot-tracked shop the stock-value card values every piece at the size's **latest** cost while the supplier report values lots at their own cost; the gap is shown as "supplier unknown" although all suppliers are known (example: card ৳1,600, lots ৳1,300, "unknown" ৳300). | documented latest-cost overwrite | Decide the valuation basis for lot shops (lot cost recommended). | — | pinned by `P3SupplierValuationTest` |
| **D8** ✅ **FIXED 2026-11-28 — see §10** | Decision (made) | A serial that is **already sold** (or unknown) can be rung up again without a warning: stock goes down, the serial stays "sold"; shelf count 1 vs serial list 2 in stock. Documented as "never block a sale". | by design | Decide: keep / warn / block. | — | pinned by `P3VariantBarcodeSerialTest` |

### 9.4 How to re-run

- Default suite (everything above that passes): `php artisan test`.
- Defect reproductions: `php artisan test --group=phase3_defect` — the group is **empty since 2026-11-29** (D1, D3, D4, D5, D6 were fixed and their tests joined the default run, §12). A new reproduction is added the same way: write the failing test with `#[Group('phase3_defect')]`, fix, remove the attribute.
- Concurrency: `php tests/QA/concurrency/run.php [S1_ S6_ …] --rounds=3` (needs the local MariaDB and the `zaylotix_qa` database from `rebuild.sh`; refuses any other database).
- Isolation coverage detail is written to `storage/logs/p3_idor_coverage.json` on each run (not committed).

### 9.5 Planned in Phase 3 but **not** executed (be honest)

F-01: oversell flag, wrong-shop pin and huge quantities were not re-run in Phase 3 (earlier QA §4 only) · F-02: return-window expiry and owner override; exchange permutations were not re-run (33 cases ran earlier) · F-04: advance application (`apply-advance`), per-invoice view · F-05: online orders not re-run (§4) · F-06: transfer confirmation flow (accept/reject), branch comparison report oracle · F-07: generated property tests over discount/VAT/service-charge/loyalty/coupon boundaries · T-INV-03: bulk create of 1,000+ variants · T-INV-04: lot expiry/FEFO and batch tracking · T-INV-05: online-order delivery vs POS on the last piece, transfers in parallel, stock count vs sale, parallel serial sale, anything above 6 parallel, MariaDB 11.8 (all MariaDB runs are 10.4) · T-INV-06: branch comparison, accounts net-worth oracle · S-01: 13 routes whose parameters are plain strings (barcodes, provider names, export kinds), 1 route with no victim row, 1 inconclusive, and the admin (71) and api (9) routes · production: no read-only re-check was made in Phase 3.

### 9.6 Verdict and next step

**Not a production-readiness claim.** These are automated and scripted results on SQLite and a local MariaDB 10.4; they show the money, stock and isolation logic is sound under the scenarios listed, and they found 15 concrete items (D1–D15). The provisional recommendation in §0 stands (*ready for limited production*, which is what it is). The two items flagged first — **D13** (wrong profit figure after a void) and **D10** (crash screen under simultaneous entries, which turned out to include POS checkouts crashing against supplier returns and other screens) — were fixed on the owner's approval, together with **D14** (combined multi-branch report counted voided bills) and the owner's decisions D2/D7/D8/D9/D12/D15, and **all went live on 2026-11-28** (§10). The cron (R1) is still the most important operational item.

Suggested order for the rest if you approve: D4+D5 → D3 → D6 → D1 → D11 (D2, D7, D8, D9, D12, D14, D15 were decided and fixed on 2026-11-28, §10). **Next QA phase:** finish Phase 4 (the §9.5 items, on MariaDB 11.8), then B-01 restore test and S-02 security probes, then the repo-owned Playwright project and CI.

---

## 10. Owner decisions of 2026-11-28 — D2, D7, D8, D12, D14 (fixed, tested and **deployed to production on 2026-11-28** — §10.6)

Rules followed: nothing reached production before the owner's explicit "go" (then: backup first, one migration, §10.6); the production audit (§10.4) ran in a `READ ONLY` session. Every fix was written test-first: the failing test was shown to fail on the old code, then the fix, then the test passed. Nothing was skipped or hidden.

### 10.1 What was fixed, and why it was wrong

| ID | Owner decision | Root cause | Fix |
|---|---|---|---|
| **D14** | A voided bill is never a sale — anywhere, not only in one report | Every place that reached across shops with `withoutGlobalScopes()` also switched off `Sale`'s own "active" scope (not voided + counted in reports), or read `sale_items`/`sales` through a join with no such filter. Nine places counted voided bills (some also undelivered online orders): the combined multi-branch report, the company-dashboard branch table, its revenue-trend chart and "recent invoices", the stock-movement log (a voided bill listed as stock going out, with a blank invoice), dead stock (a voided sale made a product look "moved"), the Suppliers page sold-units/revenue, the home best-seller fallback, and the admin platform totals | New `Sale::scopeLive()` (the same two conditions) used wherever a cross-shop query needs it; `whereHas('sale')` / `whereNull('sales.voided_at')` on the joins. Live 200 + voided 500 now shows 200 |
| **D8** (+**D9**) | A sold IMEI can never be checked out again, on the server, for every branch; it is sellable again only after a return/exchange/void or an authorised stock correction | `SerialStock::sell()` returned null for an IMEI that was not in stock, and the sale went ahead — it only ever looked at the same product in the same shop. The duplicate-IMEI crash (D9) was the database's unique index firing with no validation in front of it | `SerialStock::sell()` locks the IMEI's rows across the whole business and refuses (422, names the IMEI and the invoice) an IMEI that is sold/written off, sits in another branch's stock, or belongs to another product — the whole bill rolls back. An IMEI never registered anywhere still sells (documented behaviour). `SerialStock::receive()` is all-or-nothing and is the authorised correction: re-registering a **sold** unit of the same product puts it back in stock (activity-logged); an IMEI already in stock, repeated in the list, or of another product is refused with a message (also for a brand-new product, before it is created) |
| **D12** | Money a customer paid without choosing an invoice must not vanish when the bill is voided — it becomes the customer's advance | `SaleReversal` clamped the customer's due at 0 and threw the rest away: a collection taken at the due screen without an invoice had already lowered the running due, so removing the whole bill pushed it below zero and the customer's money stayed in the drawer owned by nobody | `SaleReversal::releaseDue()`: the part below zero (and any collection tagged to the invoice) becomes `advance_balance`, activity-logged. The due screen itself is unchanged: a collection still lowers the due at once. Identity now holds in every random day: **cash + dues − advance = ledgers** |
| **D2** (+**D15**) | A refund goes back the way the customer paid | `ReturnController` debited the cash drawer for every refund; a bKash bill had credited the bank balance. Voiding after a return then guessed the split again. Also (D15, found while testing) voiding an exchange bill took its `trade_credit` tender off the bank balance as if it were bank money | Refund legs: cash/COD/trade-credit side comes off the drawer, bKash/Nagad/gateway/bank side off the bank balance, a split payment in its own proportions; the same for the "shop owes you the difference" of an exchange. Each return row records its legs (`refund_cash`, `refund_bank`, `refund_due`, adding up to `refund`); a void puts back exactly those legs (before the zero-floor, so a low balance cannot swallow part of it). Rows written before this change have no legs and are reversed exactly as before. The cashier cash report counts only `refund_cash`. `trade_credit` is skipped in the bank reversal |
| **D7** | Stock is valued at each lot's own purchase cost; card, supplier report, valuation and profit follow one logic; no artificial "supplier unknown"; no silent historical change | The Accounts card valued every piece at the size's **latest** cost while the supplier report valued lots at their own cost and parked the difference as "supplier unknown"; the Suppliers page, partner page, online-profit page and company dashboard each had their own cruder formula | One service, `App\Support\StockValuation` (read-time arithmetic only, nothing stored or migrated): per size, lots at their own cost, pieces no lot covers at the size's current cost, lots larger than the shelf scaled down pro rata. Used by the card, its detail page, the supplier report, the Suppliers page (lot shops), the company dashboard, the partner page and the online-profit page. A shop without lots takes the original single-query path, unchanged. Sale lines already snapshot the lot's cost, so profit and valuation agree: *bought at cost = sold at cost + still on the shelf* is now a test |

### 10.2 Files changed

`app/Support/StockValuation.php` (new) · `app/Support/ShopLock.php` (from D10) · `app/Support/SerialStock.php` · `app/Support/SaleReversal.php` · `app/Support/Reports.php` · `app/Support/OnlineProfitReport.php` · `app/Models/Sale.php` · `app/Models/SalesReturn.php` · `app/Http/Controllers/App/{AccountsController, ReturnController, CompanyDashboardController, StockMovementController, DeadStockController, SupplierController, HomeController, PartnerController, ProductController}.php` · `app/Http/Controllers/Admin/AnalyticsController.php` · `database/migrations/2026_11_28_000001_add_refund_legs_to_returns_table.php` (new) · tests: `tests/Feature/Phase3/{P3VoidedBillsEverywhereTest, P3ImeiSaleBlockTest, P3CustomerAdvanceTest, P3RefundChannelTest}.php` (new) and updated `P3SupplierValuationTest, P3ReconciliationTest, P3SalesMoneyTest, P3VariantBarcodeSerialTest`, `SupplierStockValueTest` · `tests/QA/concurrency/run.php` (scenarios S15, S16, S17, R1).

**Database migration needed: yes — one, additive and harmless:** three nullable decimal columns on `returns` (`refund_cash`, `refund_bank`, `refund_due`). No back-fill, no existing row touched. It must run **with** the deploy (`php artisan migrate --force`, as the normal deploy command already does): the new code writes those columns, so deploying the code without the migration would make returns fail. It ran on the local QA database first and on production in the 2026-11-28 deploy (§10.6).

### 10.3 Tests

- **Full PHP suite: 2,104 passed, 0 failed (14,158 assertions)** — 2,061 before this round, +43 new tests. The 5 reproductions of the still-open items (D1, D3, D4, D5, D6) are excluded from that run by design.
- **Parallel transactions on MariaDB (real processes): 19 scenarios × 4 rounds = 76 rounds, 0 violations, 0 server errors.** New this round: **S15** the same IMEI sold by six cashiers at once → exactly one bill, five refused; **S16** a bill voided while the customer is paying down their due → books balance in both orders; **S17** the three pieces of a bKash bill and of a cash+bKash bill returned in parallel → each refund leaves by the right door, legs add up; **R1** the company dashboard (MySQL `DATE_FORMAT`, cannot run on SQLite) — and it was proven able to fail by removing the fix.
- D14 has a test for each of the nine places (the dashboard's trend chart and recent invoices on MariaDB, scenario R1, because they use `DATE_FORMAT`); D2 a matrix (bKash, cash, split, part-credit, exchange, void after return, legacy row without legs, cashier report); D12 seven cases plus the random-day oracle now including voids; D8 twelve cases.

### 10.4 Production read-only audit (2026-11-28, one SSH session, `SET SESSION TRANSACTION READ ONLY`, SELECT only; script kept out of the repository)

| Item | What production says |
|---|---|
| **D14** — Baby Park & Liberty (#80 + #81), combined report | **Overstated by ৳19,910 this month, ৳39,990 over 30 days, ৳49,900 all time** — made of 17 voided bills (৳35,130) and 11 undelivered online orders (৳14,770). Combined profit showed ৳97,862 against a real ৳84,667 (**+৳13,195**). Single-shop reports were always right |
| **D13** — voided bills with returns | One return (refund ৳1,990, cost ৳1,300) sat on a voided bill at #80: the old profit report was **৳690 too low** |
| **D2** — bKash/Nagad/gateway refunds | **None exist** — the bug never hit a real refund, so no historical correction is needed |
| **D8** — IMEI | No paid shop has serial tracking; no IMEI on file anywhere |
| **D12** — orphaned collections | One voided credit bill (৳340) and **no** unlinked collection against it — nothing was lost |
| **D7** — SEAMAN (#157, the only lot-tracked paid shop) | Stock value on the Accounts card moves **৳460,270 → ৳467,270 (+৳7,000, +1.52%)** when deployed. Net worth and "retained profit" move by the same ৳7,000. By supplier: no supplier on record ৳162,180 (untracked pieces and lots with no supplier — genuine, not an artefact), Sujon ৳156,850, Bulu ৳57,040, Jahin Vai Dhaka ৳29,520, Garments ৳12,530, Monir garments ৳11,200 |

### 10.5 Risks and unresolved

1. **D12 interpretation.** I kept the due screen as it is (a collection lowers the due at once — Baby Park and SEAMAN work this way daily) and made the **void** turn any unattributed money into advance. If you meant that *every* payment without an invoice should be recorded as advance and only reduce the due when it is later applied, that is a different, bigger change of the due screen; say so and I will propose it separately.
2. **Pharmacy expiry batches** (`ProductBatch`) are untouched: they carry a cost, but sale lines do not snapshot it, so valuing batches at batch cost without changing checkout profit would split the costing logic. No paid shop uses batch tracking. Needs its own decision.
3. **D15 policy question.** After an exchange bill is voided the customer's trade credit is not re-issued (as before). Only the wrong bank movement was fixed.
4. **Company dashboard under a shared pool.** Each pooled branch row shows the one pooled stock figure, so the company total adds it once per branch. Seen in the code, not measured, not changed.
5. **Split refunds round per return event** (cash/bank legs to the paisa), so several returns of one split-paid bill can differ from the original tender mix by ≤ ৳0.01 each; totals are exact.
6. **Still open (not approved this round):** D1 (1 paisa rounding), D3 (Purchases screen intake ledger), D4/D5 (void and damage do not touch supplier lots — they affect SEAMAN; D7's pro-rata scaling keeps the card safe meanwhile), D6 (supplier report "sold" attribution), D11 (partly addressed: the legs now exist for new returns).
7. **Deploy order (done, §10.6):** the migration ran in the same step as the code. SEAMAN's net worth stepped up by ৳7,000 and the combined Baby Park report stepped down by the voided/undelivered amounts above — expected, to be explained to the owners.

### 10.6 Git

Committed and pushed to GitHub (`main`): `f23862f7` (D8/D9) and `bba9d586` (D14, D12, D2+D15, D7), on top of `e5ca6e6e` (D10) and `c90234aa` (D13).

**Deployed to production on 2026-11-28 on the owner's explicit "go"** — in this order, in one SSH session: (1) database backup (`zaylotix:backup`, 6.2 MB, taken before anything changed), (2) `git pull` (`1a6a0fb9` → `bba9d586`; PHP-only, no frontend build), (3) `php artisan migrate --force` (only `2026_11_28_000001_add_refund_legs_to_returns_table`, 29 ms), (4) `optimize:clear`.

**Verified on production afterwards, read-only:** `zaylotix:self-check --sweep` over every paid shop — **0 FAIL, 0 SLOW**, the supplier report adds up to the stock card (SEAMAN 467,270 = 467,270, exactly the figure the audit predicted); no new error in the application log; the combined Baby Park report now shows ৳354,967 all-time sales (it showed ৳404,867) and its profit ৳81,361.64 reconciles to the raw rows (live-bill profit 84,667.00 − returns on live bills 1,405.36 − one old bill-less return 1,900.00); `returns.refund_cash` exists. Rollback point: the backup file named above (database) and commit `1a6a0fb9` (code; the migration is additive and harmless to leave in place).

---

## 11. Master QA round — stability, white screens, API failure, recovery (2026-11-28/29) — **deployed to production 2026-11-29**

Rules followed: every test ran on the development machine (PHPUnit on in-memory SQLite, an isolated local MariaDB database `zaylotix_qa`, a local web server and a real Chrome); the browser scripts refuse any address that is not `localhost`. **Nothing was written to production, no migration, no deployment.** No money or stock logic was changed in this round — transaction behaviour was only *tested* (§11.3). Every defect was reproduced in a real browser before it was fixed and re-tested after. The merged plan (what is done, what is left, in which order, what needs a decision) is **`docs/MASTER_QA_PLAN.md`**; evidence is in `docs/WHITE_SCREEN_BUGS.md` (each finding), `docs/RECOVERY_TEST_MATRIX.md` (every scenario) and `docs/ERROR_RESILIENCE_REPORT.md` (summary and numbers); three screenshots are in `docs/qa-evidence/`. Tests that had already passed in earlier phases were not repeated.

### 11.1 Defects found and fixed

| ID | What a person saw | Root cause | Fix | After |
|---|---|---|---|---|
| **W1** | **A white screen with nothing to tap** whenever a page failed while drawing: **51 of 82 pages** when the data a page expects was missing, **53 of 82** when it arrived as `null` (what a half-finished deploy, a changed response shape or a partly failed load produces) | No Vue error boundary; 81 of the 110 pages draw their own layout, so one error took the menu with it | `AppErrorBoundary.vue` above Inertia's root: a recovery card (reload / home / back) when nothing usable is left, a dismissible banner when only one widget failed; the error is logged to the server | **0** white screens, 0 uncaught errors, 0 browser crashes in all modes |
| **W2** | Save button stuck on `...` forever when the server never answered; POS checkout with no deadline | No timeout on axios or `fetch()` | One 60-second deadline (`REQUEST_TIMEOUT_MS`) and a timeout-specific message ("the action may have gone through — check the list before saving again"). POS lands in its existing "check Sales History before billing again" path; every bill carries a `client_uuid`, so a late retry cannot double-bill | Message at 66 s, button usable, typed data kept, exactly one record on retry |
| **W3** | A gateway/proxy error (502/503), throttling (429) or a broken reply opened Inertia's raw iframe modal | Only 419 was handled on `invalid` | A plain-language toast per status; the page and typed data stay. Only 503 says "try again shortly"; 502, 504 and unreadable answers say "may have gone through — check before repeating", so nobody is told to retry a possibly-saved entry | 9 of 9 failure kinds show a message, 0 modals |
| **W4** | POS: after a failed bill the reason sat below the fold — the cashier saw an active button and no message | The error card was rendered under the bill button | Pinned in the cart footer + a 7-second toast | 9 of 9 failure kinds visible (was 4 of 9) |
| **W5** | "The amount field is required." on a Bengali screen | No `lang/bn` folder | `lang/bn/validation.php` + `SetLocaleFromUser` (the person's own language: user → shop → Bengali; the admin panel and token API stay English; **only the translator** is switched, so dates and digits are untouched) | `ValidationLanguageTest` (4) |
| **W6** | The Stock page was wider than the screen on a laptop: +412 px at 1024, +70 px at 1366 | Flex items default to `min-width:auto`; the long no-wrap category strip stretched the page | `min-width:0` on `#phone`, `#view` and their wrapper at ≥ 1024 px | 0 of 5 widths overflow, Bengali and English |
| **W7** | Empty / "not found" states | — | **No fix needed.** Brand-new shop (85 pages), every list emptied (68 pages), 25 id pages opened with an id that does not exist (24 branded 404 + 1 JSON endpoint): all clean | PASS |
| **W8** | "Target crashed" twice while fuzzing | Most likely the test script itself (it opened JSON endpoints as pages); could not be proven | **BLOCKED** — three full sweeps afterwards produced no crash | recorded, not closed |

### 11.2 Numbers (same scripts, before → after)

| Test | Before | After |
|---|---|---|
| Pages blank, page data missing (82 pages) | 51 | **0** (51 recovered by the card, 1 by the banner) |
| Pages blank, page data null (82 pages) | 53 | **0** |
| Uncaught JS errors / browser crashes in the three fuzz modes | — | **0 / 0** |
| Brand-new shop with no data (85 pages) · every list emptied (68 pages) | clean | clean (unchanged) |
| Form failure kinds with a visible message, no modal, data kept, retry works (9) | 0 of 9 | **9 of 9** (the 419 case is handled by the existing session flow) |
| POS checkout failure kinds explained on screen (9) | 4 of 9 | **9 of 9** |
| Widths with sideways scroll, Stock page (5 widths, Bengali and English) | 2 of 5 | **0** |

### 11.3 Proven sound without a fix (executed)

- **12 money/stock endpoints with their last step forced to fail**, the way a timeout or deadlock would: nothing half-written — balances, stock, dues, payables and every ledger table identical afterwards; the answer is a plain 500 with an incident reference and no SQL or file path; repeating the request once the fault is gone records exactly one entry (`MidTransactionFailureTest`, 3 tests).
- **Database unreachable:** the branded Bengali "server problem, try again shortly" page, HTTP 500, no leak, 0 JS errors; `/up` keeps answering; the same server serves normally once the database is back.
- Logged-out access, a session that expires while a form is open, invalid input shown beside the field with the typed data kept: `session-and-forms.js` 10 of 10.
- A raw stack trace, SQL or file path shown to a user: none, in any scenario.

### 11.4 Regression after the last change (all local)

- **Full PHP suite on the final tree: 2,111 passed, 0 failed (14,255 assertions)**, 741 s, exit code 0 (2,104 at the end of §10 + the 7 new resilience tests). One **earlier** run of the same PHP code, made while other programs on the machine had the CPU at 100 %, ended `2,110 passed, 1 failed` (1,127 s): `ZaylotixSelfCheckTest` › "a shop whose supplier lots exceed its stock…" took 5.9 s instead of ~0.6 s and the command's wall-clock limit tripped. Run alone it passed 3 of 3 (0.55–0.66 s) and it passed in the final run; machine load is the most likely cause, but I did not capture the command's own output at that moment, so it is **not proven**.
- **JavaScript suite (Vitest): 407 passed, 0 failed** (406 + one new test for the 502/504 wording), on three consecutive runs. The first run right after the final rebuild showed 2 failures while other programs on the same machine had the CPU at 100 % (that run took 119 s instead of ~30 s); I cut that run's output with `tail`, so **the two test names were not captured and the cause is unproven** — three clean re-runs followed.
- **Frontend bundle:** rebuilt from the final sources with `npm run build`; every built file is newer than every source file and contains the final wording. An earlier rebuild of the then-current sources produced a **byte-identical** bundle (157 files), i.e. the bundle in the working tree is what the sources produce (`public/build` is committed, the host never builds).
- **Real browser on the final bundle:** the failure matrix was re-run (`failures.js`): form 9 of 9 and POS checkout 9 of 9 show a readable message, 0 modals, typed data kept; 502 now says "may have gone through — check before repeating", 503 says "try again shortly"; the recovery-card screenshot was retaken.
- **Parallel transactions on MariaDB (real processes), subset by design** — this round changed no money/stock PHP, only the locale middleware: S1, S2, S6, S10, S13, S15, S17 and R1 clean.
- **Real browser, final pass:** data-rich Baby Park shop 70 of 70 non-JSON pages clean; empty English shop 68 of 68; `session-and-forms.js` 10 of 10; `invalid-ids.js` 25 pages opened, 0 problems; widths 375 / 390 / 768 / 1024 / 1366 clean in Bengali and English.
- **Toolkit and how to run it:** `tests/QA/browser/README.md` (`sweep.js`, `failures.js`, `invalid-ids.js`, `session-and-forms.js`, `setup-empty-shops.php`); the run-by-symptom table is in `docs/MASTER_QA_PLAN.md` §4.

### 11.5 Dependency audit (new finding — nothing changed)

`npm audit` (production dependencies): **0 vulnerabilities**. `composer audit`: **39 advisories**. One is rated critical (Laravel's `TokenGuard`) and **does not apply** — the application uses only the `session` and `sanctum` guards. Several are rated high and do touch features in use: PhpSpreadsheet/Excel (file import and export), Guzzle, Symfony components, commonmark. Not changed: a dependency update affects every shop, so it is a planned change (`composer update` inside the current major versions, full suite, parallel scenarios, backup-first deploy) and **waits for the owner's approval**.

### 11.6 What the deploy involved (done 2026-11-29 — §11.8)

- **No database migration. No `composer` or `npm` step on the server** (`public/build` is committed; the host never builds).
- Changed: the frontend (error boundary, 60-second deadline, readable failure messages, POS error pinned, CSS fix) as a rebuilt `public/build`; PHP: one new middleware `SetLocaleFromUser` registered in `bootstrap/app.php`, and `lang/bn/validation.php`.
- If approved: backup → `git pull` → `php artisan optimize:clear` → read-only check (`zaylotix:self-check --sweep`, open a few pages on the live site). Rollback: the previous commit `bba9d586`; there is no data change to undo.
- What the shops will notice: plain-language messages where there was silence, a recovery card instead of a white screen, Bengali validation messages, the POS error above the bill button, a 60-second limit on requests.

### 11.7 Not tested, and honest limits

- The boundary turns a white screen into a message; it does not make a page work without its data. Realistic empty states were tested and are clean, but "no white screen" is evidence for the pages and data modes tested, **not a guarantee** against a future change.
- The 60-second deadline is a policy choice (one constant). A legitimate request longer than that is cut on the client while the server may still finish it; the message tells the person to check before repeating.
- **Not tested:** several failing requests at once · very large reports or dropdowns under load (Phase 7) · a real-device WebView/APK · Safari and Firefox · overlapping modals and dropdowns at every width · a tab returning from a long background idle · a missing table or half-applied migration (destructive; never on production).
- **Blocked:** W8.
- **Timing-gated test:** `ZaylotixSelfCheckTest` (the deploy-gate command's own test) enforces wall-clock limits — e.g. the Accounts page must answer within 800 ms — so it can fail on a machine that is busy with other work. Seen once this round (§11.4). It is a property of the existing gate, not changed; in CI it needs a runner that is not shared.
- All of this ran on local data. It is **not** a statement that production is error-free and **not** a production-readiness claim.

### 11.8 Git and deployment status

**Committed and pushed** to GitHub `main` as `4d4bbee3` (on the owner's "gp"); **deployed to production on the owner's explicit "go" on 2026-11-29**, in two SSH sessions: (1) database backup (`zaylotix-pos-2026-11-29_124643.sql`, taken before anything changed), `git pull` (`bba9d586` → `4d4bbee3`), `php artisan migrate --force` (answered "Nothing to migrate"), `optimize:clear`; (2) read-only verification.

**Verified on production afterwards:** `zaylotix:self-check --sweep` over every paid shop — **0 FAIL, 0 SLOW**; `lang/bn/validation.php` and the new middleware are present; the live login page and `/up` answer HTTP 200 and the page references the new bundle (`app-VbDGyE4d.js`, the same file the local final build produced); no new `ERROR` in today's application log. Not done on production: a real phone/browser walk-through of the recovery card and the new failure messages (they need a forced failure — only done locally, never on production). Rollback: the backup file above (nothing in the database changed) and commit `bba9d586` (code). `docs/DEPLOY_AND_HOSTING_NOTES.md` stays untracked and is never committed.

---

## 12. The six open defects and a wider lock-order rule (2026-11-29) — fixed and tested, **since committed (`7684d2a6`) and deployed on the owner's words** (see §13 for the production state of 2026-12-02)

The owner said "understand the shops' situation and decide yourself", so the register is now empty. Rules followed: every defect already had an executable reproduction that **failed on the old code** (the `phase3_defect` group); each was fixed at its root cause and its test moved into the default run; **no migration, no stored data changed**; production was touched once, **read-only** (§12.2). Nothing from this section is on production yet.

### 12.1 What was decided and fixed

| ID | Decision | Root cause | Fix |
|---|---|---|---|
| **D4** | Fix | `SaleReversal` gave the pieces back to the size and the article but not to the supplier lot (`ReturnController` already did) | A void puts the not-yet-returned pieces back into the lot checkout took them from (`sale_items.product_source_id`); pack-unit lines stay out, as at checkout. Tests: plain void; **part-returned then voided** (lot whole); **damaged return then void** (no invented piece); a plain product's own lot |
| **D5** | Fix | `DamageController` never touched `product_sources` | A damage lowers the lots oldest-first (the rule a stock recount uses, spilling to the next lot) and records the lot it came out of when one lot covers it. Tests incl. spill-over; both variant and plain products |
| **D3** | Fix | `PurchaseController::applyEffects()` never wrote the intake ledger (the Stock page's stock-in does) | Both the size and the plain-product path write a ledger row (`purchase_receive`) at the price actually paid, with supplier and lot. **Only new purchases are recorded; past purchases are not back-filled** (no silent historical change) |
| **D6** | Fix | The supplier report attributed *received* by the lot's supplier but *sold* by the article's supplier | Sold pieces are attributed through `sale_items.product_source_id → product_sources.supplier_id`, falling back to the article's supplier |
| **D1** | Fix | Each partial return rounded its own share (3 pieces of ৳290.00 → 96.67 × 3 = 290.01) | The return that takes the **last pieces** of a line refunds exactly what is left of what was paid; earlier returns unchanged. Test: 7 pieces split four different ways always refund exactly ৳699.00 |
| **D11** | Closed | `returns.applied_to_due` was yes/no | New returns already store their legs (`refund_cash/bank/due`, D2); history cannot be back-filled exactly, so nothing more is built |

### 12.2 Production read-only audit (one SSH session, `SET SESSION TRANSACTION READ ONLY`, SELECT only)

SEAMAN (#157, the only paid lot-tracked shop): **638 sizes carry lots; 1 differs from the shelf — by one piece (shelf 780, lots 779).** The lots and the shelf agree, so **no data correction is needed**; D4/D5 only had to stop new drift. (The unpaid demo shop shows large drift by design — not relevant.)

### 12.3 A wider lock-order rule — found by two new parallel scenarios

A new scenario **S18** (a bill voided while two cashiers sell the same lot-tracked size and two damages are entered) answered **HTTP 500 in every round**: `DamageController` took the *product* lock first and then needed the shop row (foreign key of the damage and activity rows) while the checkout/void already held the shop row and wanted that product — the D10 deadlock, on a screen that moves no cash. **S19** (free stock-in without payment ×2, damage, three checkouts, a refused transfer, all on one size) failed **10 times in 6 rounds** — an unpaid stock-in had the same inversion. D10 had deliberately skipped unpaid stock-ins; the evidence says that was wrong.

**Fix:** `ShopLock::acquire()` (shop row first) now runs in every stock-moving screen, paid or not: damage, all stock-in paths, purchases, purchase-order receive, supplier return, stock count, stock transfer (new transfer), price update. `acquireIfPaid()` was removed (no caller was left). Cost: these screens queue behind a checkout that is already in flight — milliseconds; a **stock count, bulk price update or opening-stock grid holds the shop row for the length of its transaction, so a POS bill rung at that moment waits that long** (a recount of a few hundred sizes: about a second or two) instead of occasionally failing with a server error. **Not changed:** transfer *accept/reject* (rare owner-only actions that lock size before article across two shops) — not exercised by the harness.

### 12.4 Tests

- **Full PHP suite: 2,121 passed, 0 failed (14,338 assertions)** — 2,111 before + the 5 former defect reproductions + 5 new edge tests (part-returned-then-voided, damaged-return-then-void, plain-product lot, damage spill-over, any-split refund). The `phase3_defect` group is empty.
- **Parallel transactions on MariaDB (real processes):** all 21 scenarios × 3 rounds; one round of S19 returned a 500 that was **not a deadlock** but a Windows file-cache "Permission denied" between parallel local processes (cache files; production runs Linux and the database cache); S18 + S19 then ran **16 more rounds with 0 violations**. One earlier S3 round (cash moved +10,900 instead of −200) was **unexplained and did not recur** in 14 further S3 rounds — recorded, not closed.
- Scenarios S18 and S19 are new in `tests/QA/concurrency/run.php`.

### 12.5 Risks

1. The shop-first rule changes how every stock screen queues — see §12.3. Worth one real-hour look at SEAMAN's POS while someone saves a stock count.
2. D3: the supplier "how much came in" figures now grow with each Purchases-screen receipt (they were understated); past purchases stay missing from that ledger.
3. D1: the final return of a split line can differ from the old figure by a few paisa (always towards exactly what was paid).
4. D4: from now on a void in a lot-tracked shop moves the lot too; the SEAMAN card was already protected by D7's scaling.
5. The harness runs on MariaDB 10.4 locally; production is 11.8 (not re-run there — never on production).

### 12.6 Git and deployment

**Status update (2026-12-02): committed as `7684d2a6` and deployed with the later batches on the owner's "commit gp" / "go" words.** What follows is the original note, written while it waited for those words: "commit" / "gp" for Git, and "go" for the deploy (backup first, `git pull`, `optimize:clear`; **no migration**, no frontend change — PHP only). Files: `app/Http/Controllers/App/{Accounts,Damage,OpeningStock,PriceUpdate,Product,ProductSource,ProductVariant,Purchase,PurchaseOrder,Return,StockCount,StockTransfer,SupplierReturn}Controller.php`, `app/Support/{SaleReversal,ShopLock}.php`, the three `P3*Test` files, `tests/QA/concurrency/run.php` (S18, S19) and the docs.

## 13. Restaurant module and accounting tables (2026-12-02) — **deployed to production** (the double-entry views §13.5 left open are built — see §14)

Built on the owner's two specifications (a complete restaurant POS / ERP redesign, and complete table-based data display) and his instruction "deploy what is done, develop the rest, deploy fast". Production is at `8a7461ef`; every step was deployed after a database backup (`zaylotix-pos-2026-12-02_171815.sql`, `_174407.sql`, `_175639.sql`), needed **no new migration** after `2026_12_03_000001`, and ended with `zaylotix:self-check --sweep` = 0 FAIL, 0 SLOW.

### 13.1 What shipped
| Commit | What |
|---|---|
| `74d198fc` / `0e9ab2d0` | customer QR ordering to the table's open order, KOT print, the shared data-table framework (11 tables), demo restaurant |
| `64d28329` | restaurant dashboard; kitchen step flow Accept → Preparing → Ready with kitchen / bar / bakery sections and a cashier notification |
| `2d954731` | menu management: sizes (each size is a full price) and add-ons (extra price), prep time, station, photo, availability; the chooser on the cashier order screen and on the customer QR menu; per-line kitchen notes; the price always comes from the dish, never from the request |
| `9adfa0a2` | statement mode for the data table; **Profit & Loss, Balance Sheet, daily and monthly sales summary, expense summary, food cost per dish, receivables, payables, supplier payments, daily cash closing** |
| `8a7461ef` | cash & bank ledger (manual entries); demo extras: supplier instalments, four regular credit customers, 21 cash-drawer shifts |

### 13.2 How the accounting tables stay honest
- **Profit & Loss is not a second profit calculation.** Every figure comes from `Reports::combinedRangeStats` (the engine of the Reports page and the Daily Khata); the expense lines are the same `Expense` rows grouped by category. The daily and monthly summaries are `Reports::dailyKhata`, so they add up to the P&L of the same period. Tests (`AccountingTablesTest`) build a real trading week through the real screens (sales, a void, a refund, categorised and plain expenses, a damage) and assert the equality line by line, for one branch and for all branches.
- **Balance Sheet = the Accounts page's own figures** (a test holds them equal), for ONE branch and TODAY only, because the app keeps running balances, not dated books. Owner's equity beyond the capital put in is shown as the balancing figure "retained profit and other" — it is not presented as a double-entry ledger.
- **Finding for the owner (not fixed — it is business logic):** the Accounts page does **not** count a restaurant's ingredient (raw-material) stock. The new Balance Sheet adds it as its own line, so the two net-worth figures differ by exactly the ingredient stock. Proposed fix: add the same line to the Accounts page; regression risk low (one added term); **waiting for the owner's approval.**
- Receivables / payables use the same sources as the Balance Sheet (a test holds the totals equal). A voided customer payment (and the negative compensating row a void writes) is not a "last payment".

### 13.3 Verification
- PHP **2,184 passed (15,667 assertions)**, Vitest **411 passed**. New tests: `MenuManagementTest`, `MenuOptionsOrderTest`, `AccountingTablesTest`, `AccountingLedgerTablesTest`, demo-seeder reconciliation, self-check cases.
- **Real browser on MariaDB** (`tests/QA/browser/restaurant-menu.js`, 9 checks; `tables.js`, 413 requests = every table, every sortable column both ways, every filter, search, paging, both exports): all 200. Independent SQL totals agree with the P&L and the Balance Sheet (gross sales, profit, expenses, ingredient stock, cash, bank).
- **Production, read-only:** `self-check --sweep` opens every page of every paid shop **and now every data table by name** (104 pages, 0 problems); the demo shop's books reconcile exactly — cash balance = 1,00,000 + every cash movement in the tables (difference 0), each customer's due = billed − paid − collected, each supplier's payable = bought on credit − paid.

### 13.4 Defects the real-browser / MariaDB runs found (SQLite could not)
1. The reserved word `lines` as a SQL alias 500'd the new Menu screen on MariaDB (the same trap as the earlier kitchen table) — renamed. 2. The customer menu page styled every input as a text box, so radios and tick boxes were unreadable — drawn by hand. 3. `zaylotix:self-check` crashed on a restaurant shop (its POS address redirects) and would have hidden every shop after it — fixed, with a test. 4. A voided payment was shown as a customer's last payment — fixed, with a test.

### 13.5 Deliberately NOT built (and why) — nothing here is claimed as done
- **Double-entry Chart of Accounts, Journal Entries, General Ledger, Trial Balance.** The app does not keep dated double-entry books; a derived set would always balance by construction (with a plug for opening balances) and could mislead an accountant. Decision needed: build it as a clearly-labelled derived view, or keep the real statements above.
- **Cash & bank book with a running balance, and a Cash Flow statement.** Several flows floor the cash / bank balance at zero and old bills use a single legacy payment mode, so a derived running balance would not reconcile exactly to the stored balance. The manual-entry cash ledger and the shift-based cash closing (the shifts' own saved figures) exist instead.
- Customer / supplier running-balance statements (stock-in credit flows are not recorded in one table), card payment method (an enum migration touching many lists), ingredient wastage / expiry / goods-receiving workflow (needs a decision on whether wastage reduces net profit — that changes the profit definition), expense approval status, PDF export, restaurant navigation clean-up.

## 14. Derived double-entry books (2026-12-02/03) — built, tested, **committed and deployed on the owner's words "commit gp go" (2026-12-03)** — what the deploy did is in §14.7

The owner answered "do it the way other restaurant systems do" to the question about the double-entry views §13.5 had left unbuilt. They are now built — as a **clearly derived, read-only view**, never as a second set of books that could drift from the records.

### 14.1 What was built
- **Nine tables in a hub group of their own (📚 Accounting books)**, behind the new feature `accounting_ledger` (granted to restaurants by default; for any other shop an admin switches it on) and the `accounts` permission: Chart of Accounts, Journal Entries, General Ledger, Trial Balance, Cash & Bank Book, Cash Flow, Customer Ledger, Supplier Ledger, and **Books vs Reports** (the profit check).
- **Nothing is stored and there is no migration.** `App\Support\Ledger\{Chart,Journal,Anchors,Books}` read the shop's own records — counter / table / online bills, returns and exchanges, voids, collections, purchases, supplier payments and returns, expenses, payroll and advances, the cash ledger, partners, loans, courier settlements, damage and ingredient wastage — as vouchers, on every request.
- **How a balance on a past day is known.** The app keeps running balances, not dated books. So the *recorded balances today* (cash, bank, receivable, COD, payable, stock at cost, advances, loans, capital) are the fixed points, and `balance(day) = balance(today) − movements after that day`. Anything the books miss never disappears: it lands in the account's opening balance and in ONE labelled line, "Opening balance equity (balancing figure)".
- Accounting choices that follow the app, not textbook defaults: **service / delivery charge is not income** (the app excludes it from profit — it is a pass-through liability); **VAT is the government's** (the Reports count it as profit, so it is a reconciling item); an online order is a sale **only once delivered** (as in the Reports) — until then its prepayment is a liability and its goods are "out for delivery"; voided bills net to nothing.
- A ledger screen reads at most two years back from its end date (every voucher of the range is built for the page); a 6-month, 9,600-bill range takes ~3 s on MariaDB.

### 14.2 What was proved — against real flows, not hand-fed rows
- `DoubleEntryBooksTest` (16 tests) drives the real screens (POS, table billing with service charge + VAT, returns, voids, collections, purchases, supplier payments / returns, expenses, cash ledger, partners, loans, payroll, ingredient wastage, online orders, courier settlement) and asserts: every voucher balances; the trial balance adds up; **over the shop's whole life every position account opens at exactly what the shop started with** (so every change the app made to a recorded balance has a voucher and no voucher moves a balance the app did not); the books' profit = the Reports' profit + four listed items (VAT 78.26, HR payroll 15,500, a stock-less supplier due 70, courier shortage 10), **0 unexplained**; past-day / future-period arithmetic; each table ends at the app's own balance; customer and supplier ledgers end at the recorded due / payable; permission, feature, tenant isolation, CSV export, the two-year cap, garbage dates.
- `DoubleEntryBooksEdgeTest` (2 tests): a bill voided after the customer paid part of it (the payment becomes store credit), store credit spent against a due, a damaged return, a refund set against a due, an exchange for something cheaper. **The first run found two real mis-readings (the exchange credit note and the voided-bill store credit) — both fixed in the books, neither changed any app flow.**
- `SetupDemoRestaurantTest`: the demo's books balance and tie out.
- **Whole suites:** PHP **2,211 passed (16,867 assertions)** and Vitest **416 passed**; after the last edits (hub group, how-to hint, ordering) the 67 tests of the files touched were run again: all pass.
- **Real browser on MariaDB:** `tables.js` — all **32** tables, 525 requests (every sortable column both ways, every filter, search, paging, CSV and Excel) answered 200. The books were also built for every local QA shop on MariaDB: no SQL error; 11 of 12 shops show 0 unexplained, the twelfth ("Khaled Enterprise", old seed data) shows −157 because two of its bills' saved `profit` does not equal their lines' price − cost — the Books-vs-Reports table now says exactly that when it happens.

- **Production, read-only** (one SSH session, `SET SESSION TRANSACTION READ ONLY`, the new classes evaluated from source so nothing on the server was created or changed): the books built for **every paying shop that has bills (4)** — every voucher balances, **0 unexplained** profit difference, the real exchange / online-order / credit-sale / return / collection flows among them; 0.1–0.5 s each.

### 14.3 What the audit of the demo found and fixed (the demo seeder, not the app)
- The demo's online bills were not written the way the real order form writes them (delivery missing from the total; the COD payment different from `cod_amount`, which left a −88,635 courier receivable) and **every salary was paid twice** (an Expense *and* HR payroll rows, but the cash balance moved once) — the books showed ৳6,32,733 of phantom equity. Fixed: online bills mirror the real form, a salary is the "Salary" expense once, payroll rows are not written. After the fix: cash 1,00,000, bank 5,00,000, capital 6,00,000 open exactly; nobody owes anybody at the start; the balancing line is just the opening stock; 0 unexplained. **To take effect on production the demo shop's history needs a `--rebuild-history` (demo account only).**

### 14.4 Findings for the owner — business logic, **not changed**
1. **HR payroll is not in any profit figure** (Reports, Dashboard, Daily Khata, Accounts) although it takes money out of cash / bank; only the Online Profit report counts it. A shop that pays salaries through the HR screen sees too high a profit. Proposed fix: count payroll (net paid + advance taken back) in net profit; a shop that also records "Salary" as an expense would then count it twice, so it needs a short rule. Regression risk: every profit figure of such a shop changes. **Waiting for the owner's approval.**
2. The stock-in and opening-stock screens move cash / bank / payable (`SupplierPayable::apply`) but write no purchase row, so that money is not in the books (a purchase entered on the Purchases screen is). Matters for shoe / clothing shops, not for restaurants.
3. A plain POS checkout decrements `products.stock` even for untracked / toggle dishes (table billing does not), and the stock value counts it. Not a problem for restaurants billing at the table.

### 14.5 What the books do not read (shown on the Chart of Accounts screen itself)
Rentals, instalment plans, service tickets and reservation advances; goods received on the stock-in / opening-stock screens; stock-count corrections, hand-edited stock and stock sent between branches (they change the stock figure, not the profit, as in the Reports); a customer's or supplier's balance entered at creation; courier charges (not recorded as money); and two spots where the app does not record whether money was set against a due or paid out (change on an exchange for a customer who owes, a bill voided after a collection taken without choosing it) — those differences show in the opening balances.

### 14.6 Risks
- Opt-in: deploying changes nothing for any existing shop until an admin switches the feature on (only restaurants created from now, and the demo, get it).
- The opening balance of an account is *derived* (recorded balance − movements): wherever the app moves a balance without leaving a record (list above) it is approximate, and says so.
- No migration, no change to any existing flow; one front-end change (the hub group) needs the rebuilt assets, which are committed.

### 14.7 The deploy (2026-12-03, on the owner's words "commit gp go")
- Commit `a6aebe05`, pushed; production pulled to it after a database backup (`zaylotix-pos-2026-12-03_090311.sql`). **No migration** ("Nothing to migrate"); `db:seed --class=FeatureSeeder` added the feature row (id 61); caches cleared; the demo restaurant's history rebuilt with `--rebuild-history` (demo shop 399 only: 9,561 bills, 246 expenses).
- `zaylotix:self-check --sweep`: 114 pages tried, 78 opened, 0 problems — **0 FAIL, 0 SLOW**.
- **Read-only verification on production** (one SSH session, `SET SESSION TRANSACTION READ ONLY`): the feature belongs to shop 399 only and new restaurants get it from the config; the demo's books — 1,593 vouchers, 0 not balanced; cash 1,00,000, bank 5,00,000 and capital 6,00,000 open exactly; receivable, COD, payable, advances, prepaid orders, goods out for delivery and loans open at 0; the balancing line equals the opening stock (৳1,41,136.87); books profit = Reports profit less the ৳510 courier shortage, **0 unexplained**; no payroll rows; every online bill and COD amount consistent; cash balance = 1,00,000 + every cash movement (difference 0.00). The four paying shops still balance with 0 unexplained.
- Live: the site, login, the QR menu and the asset manifest answer 200; the manifest is byte-identical to the build that was tested.
- Rollback, if ever needed: `git reset --hard 892f86ba` on the server (there is no migration to undo); the demo shop can be rebuilt again at any time.

## 15. HR payroll in profit, stock-in payments in the books, and the restaurant demo review (2026-12-03) — built, tested, **committed and deployed on the owner's words "commit gp go" (2026-12-03)**; what the deploy did is in §15.7

Three things the owner asked for in the same session: his two answers to the open questions ("1. hae" — count HR payroll in net profit; "2. okay" — bring the stock-in screens' payments into the books) and a full review of the restaurant demo as an owner / manager / cashier / waiter would use it, with a benchmark against 3S Softech Limited. The review is written up in `docs/RESTAURANT_DEMO_AUDIT_2026_12_03.md`.

### 15.1 HR payroll reduces net profit (business logic — approved by the owner)
- **Root cause (reported earlier):** a salary paid through the HR screen takes money out of cash / bank but was in no profit figure (Reports, Daily Khata, Dashboard, P&L, Accounts); only the Online Profit report counted it.
- **Change:** `Reports::payrollCost()` = what was paid out **plus the part taken back from a salary advance** (the advance itself was cash handed out earlier, never an expense), by `paid_date`. `rangeStats`, `combinedRangeStats` and `dailyKhata` fold it into expenses (so every screen built on them is right at once) and return `payroll` on its own; the P&L and the expense summary show it as a line of its own (so the lines add up to the total), the export says "of which HR payroll", the Reports page shows "of which salaries (HR)", the Accounts page's all-time expenses and the company dashboard's per-branch expenses include it. The Expenses screen tells a shop that runs payroll not to type salaries there too (they would count twice). Payroll is no longer a reason the books and the Reports can differ.
- **Regression risk, measured on production (read-only):** payroll rows exist only for **one demo shop** (2 rows); **no paying shop has used HR payroll**, so no client's profit changes today. A shop that both runs payroll *and* records "Salary" as an expense would count it twice — the hint above is the rule.
- **Tests:** `PayrollInProfitTest` (3: every screen, the range / paid-date rule, books = Reports), books and demo tests updated.

### 15.2 Stock-in screens' payments are in the books (owner: "okay")
- **Root cause:** the stock-in sheet, the opening-stock grid and the supplier-lot sheet move cash / bank / payable through `SupplierPayable::apply()` but left no record of when, how and how much, so the books could not show it.
- **Change:** one new additive table `stock_in_payments` (migration `2026_12_05_000001` — **the deploy needs `migrate`**, after a backup), written by `SupplierPayable::apply` — the one place the money moves — in the same transaction; the books turn each row into a voucher (goods stock in; cash / bank out, or the supplier's account for credit — so the supplier ledger shows it). The SQL dump and Excel export include the table. No balance is computed from it; no flow changed.
- **What it cannot do:** payments made *before* this change were never recorded (the method was not saved), so history stays in the stock's opening balance; stock added with no supplier / payment (new articles, opening stock) also stays there — shown on the Chart of Accounts screen.
- **Production facts (read-only):** the paying shops take their goods in through these screens (e.g. 881 / 467 / 1,705 "new article" intake rows, bulk size adds, an opening-stock grid) and none through the Purchases screen — so for them the books will show real stock-in payments from the deploy on.
- **Tests:** `StockInPaymentBooksTest` (4: all four screens with cash / bank / credit, no supplier or no method = no record, another business's rows never appear); every position account still opens at what the shop started with.

### 15.3 Restaurant demo review — what changed (full detail and measurements in the audit document)
Tables floor (natural order, compact status tiles, delete moved out of the floor); order screen (menu first on phone / portrait tablet with the order one tap away, compact cart lines); bill sheet (cash received → change, 5 / 10 / 15 % discount, part cash + part bKash / Nagad — the bill endpoint already took a list of payments); owner home (dues, yesterday by the same time of day, a "needs a look" list from real figures); the customer's QR menu and the counter display as one food-delivery-style `MenuBoard` in the Zaylotix colours with search, scroll-following chips, **real** popular dishes, details sheet (`MenuBoardData` feeds both, so they cannot disagree); minimum text size 12 px and fingertip-sized controls on touch screens.
- **Measured (phone):** order screen small tap targets 12 → 1 and texts under 12 px 75 → 6; home 53 → 6; tables 31 → 6; customer display 8 → 0. Real flows in a browser: waiter 10 taps (new order, 3 dishes incl. one with a size, review, seat), kitchen 3 taps per whole ticket, cashier 4 taps (bill, 10 % off, cash received, change), owner 0 taps to the five answers.
- **Not changed on purpose:** the owner's food-first order flow, the orange POS accent (an earlier owner decision), the Bengali home title.
- **Competitor benchmark:** only what 3S Softech's own public pages state, each marked as their claim; nothing is asserted about features they do not document. A live demo, a Bengali-first interface, reservations and derived double-entry books are where Zaylotix is ahead; direct Pathao / Shohoz integration, Mushak 6.3 reports, bank reconciliation and recipe depth are where they claim to be ahead.

### 15.4 Verification
- **PHP 2,225 passed (16,993 assertions)**, **Vitest 416 passed.** New tests: `PayrollInProfitTest` (3), `StockInPaymentBooksTest` (4), `RestaurantUxImprovementsTest` (7: table order, open time, home dues / yesterday / attention, permission, QR vs display data and popular dishes, split-payment bill).
- **Real browser on MariaDB:** `restaurant-audit.js` (15 screens × 4 sizes), `restaurant-flows.js` (waiter / kitchen / cashier / owner — PASS), `restaurant-qr.js` (customer QR order → kitchen → KOT → tables → Daily Khata — 8 PASS), `restaurant-menu.js` (9 PASS), `pos-cards.js` (no card overflows at 11 widths — Liberty's fix intact), `tables.js`.
- **Production, read-only (SSH, SELECT only):** how many shops use HR payroll and how the stock-in screens are used (numbers above). Nothing was written, no deploy was made.

### 15.5 When approved
Backup → pull → **`migrate --force` (one new table)** → `optimize:clear` → `zaylotix:self-check --sweep`; the front-end build is committed. No demo rebuild is needed for this batch.

### 15.6 Risks
- The order screen on a phone is restructured (menu first, the order opens from a bar): covered by real-browser flows, not by unit tests — worth one look by a cashier on a real phone.
- Payroll in profit changes the profit figure of any shop that runs HR payroll (none of the paying shops today).
- The demo ages (today reads ৳0, live orders "14 hours ago") unless refreshed — not fixed; needs the server cron and the owner's decision.

### 15.7 The deploy (2026-12-03, on the owner's words "commit gp go")
- Commit `ab988d90`, pushed; production pulled to it after a database backup (`zaylotix-pos-2026-12-03_105453.sql`). Migration `2026_12_05_000001_create_stock_in_payments_table` applied (332 ms); caches cleared. No demo rebuild (not needed).
- `zaylotix:self-check --sweep`: every paid shop — 114 pages tried, 78 opened, 0 problems; the demo restaurant (shop 399) — 114 tried, 89 opened, 0 problems; **0 FAIL, 0 SLOW** both times.
- **Read-only verification on production:** `stock_in_payments` exists and is empty (nothing recorded before the deploy, as expected). HR payroll: the one shop with payroll rows is a demo shop (2 payments, ৳40,000) — `rangeStats`, `combinedRangeStats` and the Daily Khata now agree on payroll, expense and net for its day. The books on all 12 shops that have bills: every voucher balances, the four paying shops (80, 81, 157, 385) have **0 unexplained and no reconciling item**, the demo shops show only the explained "supplier due that bought no stock". The demo restaurant's new home data: ৳6,128 owed by 3 customers, ৳1,47,848.72 owed to suppliers, "needs a look" = 3 orders waiting over 20 min and 3 ingredients running low; its customer menu has 46 dishes and 6 real best sellers; the tables list in natural order (১ … ১২).
- Live: the site, login and assets answer 200; the asset manifest is byte-identical to the tested build; the public QR menu serves the new data (46 dishes, 12 tables, popular dishes). The "yesterday by this time" comparison showed no baseline on the demo (its bills start at 11:00 and the server's clock is earlier) — the screen then simply omits it rather than show a wrong figure.
- Rollback, if ever needed: `git reset --hard 09dd8504` on the server (the new table is additive and may stay; `migrate:rollback --step=1` removes it), or restore the backup above.

## 16. Roxie shoe-shop demo account (2026-12-03) — built, tested, **committed and deployed on the owner's words "commit gp go" (2026-12-03)**; what the deploy did is in §16.7

### 16.1 The ask
A demo account for a prospective client, "Roxie": a shoe shop that enters **articles with colour × size**, with **categories and sub-categories**. Given by the owner: colours Black / Chocolate / White, sizes 39–44, the three lines "Roxie Slipper", "Roxie Shoes", "Chelsea", login phone 01855425651, owner Rijowan Roxie.

### 16.2 What was built (no new module — the existing article workflow, sub-categories and demo-catalog helper)
- **`php artisan shop:setup-roxie`** — idempotent, phone-keyed, `--dry-run`, `--rollback` (refuses once a sale exists), `--password=` (a re-run never touches the login unless it is given), `--articles=3`, `--qty=6`. Shop "Roxie", `account_type = demo`, footwear type, 60 days.
- Features: the shoe-shop set **plus `article_series`** (the one-screen "new article" form — colours + sizes → colour × size variants with scannable barcodes) **and `sub_categories`**. Nothing the prospect did not ask for (no branches, no online business, no rentals).
- **Roxie Slipper** (Flat Slipper, Sandal), **Roxie Shoes** (Formal Shoes, Casual Shoes, Loafer), **Chelsea** (Leather Chelsea, Suede Chelsea): articles sit in the sub-categories; filtering a line includes them. 7 sub-categories × 3 sample articles = **21 articles × 18 variants (3 colours × 6 sizes) = 378 pairs**, 6 pairs each, unit জোড়া.
- The shop's own settings, so the **first article the prospect types works**: colours/sizes pre-set for the stock grid, short colour codes (BLK / CHO / WHT), and a **complete cost-code letter map** (the article form refuses a cost whose digits have no letter — with the app's default map a cost of 1200 or 1790 would fail). Serial counters are moved past the sample articles, so a new article never lands on a sample's number. The footwear type's generic starter categories are removed on the fresh shop.
- The one shared-code change: `DemoArticleCatalog` knows the three English colour codes (additive; no existing demo changes).

### 16.3 What is sample data (the prospect gave only the line names, colours and sizes)
Sub-category names, article numbers (SL / SH / CH with serial bands), costs and prices are placeholders chosen here — to be confirmed with Roxie. No sales, customers or history are invented.

### 16.4 Verification
- **PHP — see §16.6 for the full-suite figure.** New: `SetupRoxieShopTest` (9 tests, 221 assertions): shop + owner login + features; lines and sub-categories; every article in all three colours and six sizes with unique scannable barcodes; next serials start after the samples; **the real article form accepts a new article with a cost that needs every digit (SL-20004, barcode `RX-SL-20004-NATKZ`)**; **a scanned pair is sold and stock and profit follow**; idempotent re-run (login and a later-granted feature survive); dry-run writes nothing and other shops are untouched; rollback removes everything and refuses after a sale.
- **Real browser on the local MariaDB (29 checks, PASS):** owner login; Categories screen shows the three lines with their sub-categories and product counts; POS lists 9 / 6 / 6 articles when a line is selected (sub-categories included); the article form (category Sandal → serial 20004 prefilled → colours + `39-44` → 3 × 6 grid → save) creates the article; no JS or console errors; no sideways scroll on a phone. **`pos-cards.js` against Roxie: no card overflows at any of 11 screen widths (320–1920 px).**
- **Production, read-only (SELECT only):** the phone and any "Roxie" name are **not in use**; footwear type, both features and the serial-counter table exist; no pending migrations. Nothing was written.

### 16.5 When approved
Backup → `git pull` → `optimize:clear` (no migration, no front-end build in this batch) → `php artisan shop:setup-roxie` (this creates the shop — the only production write) → `zaylotix:self-check --sweep --shop=<id>` → read-only verification of the counts → live login check. Rollback: `php artisan shop:setup-roxie --rollback` (while no sale exists) or the backup.

### 16.6 Full suite and the local sweep
- **PHP 2,234 passed (17,214 assertions), 0 failed, 293 s** — the earlier 2,225 plus the 9 new Roxie tests. Vitest was not re-run: no front-end file changed in this batch (no `public/build` change either).
- Honest note: one earlier full run on this machine stalled — the process sat idle for hours using almost no CPU — and was killed; the same suite re-run with a progress log passed in full. The cause of that single stall was not found and it did not reproduce.
- `zaylotix:self-check --shop=<Roxie> --sweep` on the local MariaDB: 114 pages tried, 61 opened, 0 problems; every kind of scan resolves; the supplier report adds up to the stock value (2,252,484 = 2,252,484); no category suggests a serial that is already live; **0 FAIL, 0 SLOW**.

### 16.7 The deploy (2026-12-03, on the owner's words "commit gp go")
- Commit `11449822`, pushed; production pulled to it after a database backup (`zaylotix-pos-2026-12-03_140324.sql`). `migrate --force`: nothing to migrate. Caches cleared. No front-end build in this batch — the live asset manifest is byte-identical to the tested build.
- **The only production write:** `php artisan shop:setup-roxie` (a `--dry-run` preview first, then the real run, 14:04 server time) → **shop 400 "Roxie"**, owner login 01855425651 (demo account, expires 2027-02-01).
- `zaylotix:self-check --shop=400 --sweep` on production: 114 pages tried, 61 opened, **0 problems; 0 FAIL, 0 SLOW**; every kind of scan resolves; the supplier report adds up to the stock value (2,206,440 = 2,206,440).
- **Read-only verification on production (SELECT only):** footwear shop, demo, active, no parent; exactly one user with that phone and the demo password opens it; features as intended (article_series, sub_categories, product_variants, barcode_printing on; no shared catalog / pool / online business / rentals); 3 lines + 7 sub-categories; **21 articles × 18 = 378 pairs, colours Black / Chocolate / White, sizes 39–44, 6 pairs each, all barcodes unique, every article's stock equals the sum of its pairs, unit জোড়া**; serial counters sit past the samples (next SL-10004 / SL-20004, SH-10004 / 20004 / 30004, CH-10004 / 20004); no sales, no customers; 14 shops (13 + Roxie), 10 demo; no pending migrations.
- **Nothing else was touched:** in the four minutes around the run, 0 rows were created and 0 updated in any other shop (shops, products, variants, categories, units, users, suppliers, customers, sales, payments, expenses, serial counters); the feature catalog and the footwear business-type row were not modified. A coarser "last 3 hours" count had shown other shops' rows — those are ordinary work of paying shops, all earlier than the run (Liberty Bali entering articles 12:25–13:08; Baby Park & Liberty's own sales and customers 12:54–13:58).
- Live: the login page and the asset manifest answer 200.
- Rollback, if ever needed: `php artisan shop:setup-roxie --rollback` (allowed while the shop has no sale), or restore the backup above.

## 17. Daily Khata: cash in hand, expense and cash taken out (2026-12-03) — built, tested, **committed and deployed on the owner's words "commit gp go" (2026-12-03)**; what the deploy did is in §17.7

### 17.1 The ask
The clients want, inside the Daily Khata, how much cash is in the till, how much was spent, and how much was **withdrawn** (cash taken out) — made pleasant to use, fully working, nothing wrong, and in sync at once.

### 17.2 What was built (no new table, no migration; one controller line reworded)
- **"এখন ক্যাশে আছে" card** at the top: the shop's real cash balance (the same `shops.cash_balance` the Accounts page and the cash ledger show — summed over the chosen branches), with the bank / mobile-banking balance under it.
- **Four cards** — sales, expense, **cash taken out (তোলা)**, net profit — and a **তোলা column** in the day table (– on a day with none). Expense and profit are the figures the khata always had.
- **"টাকা তুললাম" button** → a sheet that writes through the cash ledger's own endpoint (so every other screen agrees at once): amount, quick amounts (500 / 1,000 / 2,000 / 5,000), a reason, a live **"cash left after this"** preview and a warning when it is more than the cash in hand. A **"খরচ লিখুন"** shortcut opens the expense screen.
- **"কে কখন কত তুলেছেন" list** for the chosen period: who, the day, the reason, the branch when several are shown, the amount; partners marked.
- **Live:** the screen refreshes just its two data blocks every 5 s (skipping a hidden tab and while the sheet is open), so what another device writes appears here by itself; a small "live — last updated hh:mm:ss" line says so. One refresh costs ~55 ms for a month on the 9,600-bill demo shop (~150 ms for a whole year).
- **"Taken" means exactly:** a cash withdrawal written in the cash ledger + a partner's withdrawal paid from **cash**. Not counted: a deposit, a cash→bank move, a bank-paid partner withdrawal, an expense, a supplier or salary payment. It is the owner's own use, so it **does not reduce net profit** (stated on the screen).
- Who sees it: the owner, and staff with the **accounts** permission, in a shop with the accounts feature (the Accounts page's own rule). Everyone else gets the khata exactly as before — no cash figure, no extra column. On production every shop (paying and demo) already has the accounts feature; one staff user has `reports` without `accounts` and keeps the old view.
- The cash-ledger's success message was a bare English "Transaction recorded." — it now says what was written, in Bengali ("ক্যাশ থেকে … টাকা উত্তোলন হয়েছে।").

### 17.3 Deliberately NOT built
- **Day-end cash for a PAST day.** The app keeps only today's cash balance, not a daily snapshot, and deriving an old day by walking back through the records would be a guess for any shop that uses instalments, rentals or service tickets (not in the books yet). The exact way is a nightly snapshot of the cash balance — it needs the server cron (still pending) and the owner's decision. "Cash now", and every day's expense and cash taken, are exact.

### 17.4 Verification
- **PHP 2,241 passed (17,419 assertions), 0 failed** — the earlier 2,234 plus 7 new (`DailyKhataCashTest`): the khata's cash = the raw cash balance = the Accounts page = the cash ledger after a sale, cash and bank expenses, a withdrawal, a deposit, a cash→bank move and cash / bank partner withdrawals; withdrawals counted once, on their own day, only inside the range; another shop's cash and withdrawals (also by a forged branch id) never show; accounts permission and feature gating; all-branches sums; the two-prop live refresh carries the new figures. **Vitest 416 passed.**
- **Real browser on MariaDB, two devices (`tests/QA/browser/khata-cash.js`, 19 checks PASS):** a deposit and an expense written on the laptop reached the phone's khata by themselves in 0.5 s and 4.1 s; the phone's own withdrawal updated the cash card in 0.3 s; the too-big amount previews a negative balance and warns; the list names who and why; the cash equals the cash ledger's; no sideways scroll; no console errors.
- Local self-check sweep (MariaDB): Roxie shop — 114 pages tried, 61 opened, 0 problems; restaurant demo — 114 / 90 / 0; **0 FAIL, 0 SLOW**.
- **Production, read-only (SELECT only):** every shop, paying or demo, has reports + accounts + expenses; nothing written.

### 17.5 When approved
Backup → `git pull` → `optimize:clear` (no migration; the front-end build is committed) → `zaylotix:self-check --sweep` → read-only check on production → live check of the page. Rollback: `git reset --hard dc4d3a98` (nothing in the database changes).

### 17.6 Environment note
During this work the **C: drive of the development computer filled up completely** (0 GB free) and the tools started failing; nothing was deleted by us (this project's temp files were ~60 MB). After space was freed, all commands ran with their temp folder on D: so the run would not fill C: again.

### 17.7 The deploy (2026-12-03, on the owner's words "commit gp go")
- Commit `b1e2408e`, pushed; production pulled to it after a database backup (`zaylotix-pos-2026-12-03_212750.sql`). `migrate --force`: nothing to migrate. Caches cleared. The front-end build is committed: the live asset manifest is byte-identical to the tested build and the live Daily Khata chunk contains the new cash screen.
- `zaylotix:self-check --sweep` on production: every paid shop (Baby Park & Liberty, its Agrabad branch, SEAMAN, Liberty Bali) — 114 pages tried each, 0 problems; the demo restaurant (399) and Roxie (400) — 0 problems; **0 FAIL, 0 SLOW** both times.
- **Read-only verification on production** (GET requests through the real HTTP kernel as each shop's owner, compared with an independent sum read straight from the tables; the database session read-only): for every one of the 11 main shops the khata opens (14–22 ms), **the cash on the khata equals the raw cash balance, the bank equals the raw bank balance, cash taken this month equals an independent sum of the withdrawals, and the day rows add up to the total**; "all branches together" equals the sum over every branch (Baby Park & Liberty 361,737.00; Global Touch 60,000.00); the staff user who has `reports` but not `accounts` gets no cash card and no extra column. **ALL CHECKS OK.**
- Honest note on the verification: the first run showed 3 "FAIL" lines that were mistakes in the verification script, not in the app — the first request of a fresh PHP process answered 409 (Inertia's asset version is only primed by that first request), and a `?? 'x'` check treated a correct `null` as missing. Both were fixed in the script and the two affected checks (Baby Park & Liberty's khata, the staff user) were re-run: all OK.
- **For the owner:** SEAMAN's recorded cash balance is **negative (−2,09,220)** — the app deliberately lets cash go below zero instead of hiding a shortfall (an expense or purchase paid from cash with no opening cash or deposit written). The new card shows that real number in red with a plain "check whether a deposit or a sale has not been written yet" hint; the Accounts page already showed the same figure. Nothing was changed in their data. Nobody has written a withdrawal yet (taken = 0 everywhere this month), as expected for a new feature.
- Rollback, if ever needed: `git reset --hard dc4d3a98` on the server (nothing in the database changed), or restore the backup above.

## 18. New Valance: a brand-new shoe-shop account with its own button dashboard (2026-12-04) — built, tested, **committed and deployed on the owner's words "commit gp go" (2026-12-04)**; what the deploy did is in §18.9

### 18.1 The ask
A new paying client, "New Valance" (shoe counters: a head office plus two counters on ONE shared stock). Nine big buttons only, a quick "add product / restock" screen, a POS where the cashier types what the customer actually paid and the discount is computed, exchange, labels (shop-name text, never a cost), stock and sales reports with CSV/PDF, late bill entry and reprint, a 3-month old-stock auto-void, a maroon+white theme with a black-pressed button and a dark mode, and as little typing as possible. **Hard rule: every other shop must be completely unaffected.**

### 18.2 How "no effect on other shops" is built in
- One feature switch, `shoe_quick` (new row in `FeatureSeeder`). Everything new — routes (`routes/shoe*.php`, all under `feature:shoe_quick`, so a shop without it gets 403), the dashboard component, the pages, the translations, the styles — is behind it.
- Migrations are additive only: two new tables `shoe_voided_stock` and `shoe_restock_logs`. No existing table or column was touched.
- A separate dashboard component (`App/Shoe/Dashboard`); `HomeController` got one gated `return` placed before any of its old queries.
- Shared files were only edited additively and gated: `PosController`, `CheckoutRequest`, `Pos/Index.vue`, `ReceiptMemo.vue`, `ReturnController`, `Returns/Index.vue`, `BarcodeLabelController`, `BarcodeLabels/Index.vue`, `AppLayout.vue`, `i18n.js`, `routes/web.php` (one `require` line).
- Every new CSS rule starts with `.theme-newvalance` (a class on the layout root that only a `shoe_quick` shop has); the page-specific CSS files are imported dynamically so other shops never download them.
- The two new models wear the same tenant scope as every other shop-owned model (the existing `P3TenantIsolationTest` caught them when they did not, and passed after the fix); the business-wide reads (head office + both counters) skip the scope explicitly.

### 18.3 What the owner sees (button by button)
Add product · POS · Exchange · Barcode label · Label + thermal printer settings · Available stock · Sales summary · Generate bill / receipt · Logout. A shop-name header, a day/night button, and (owner only) a small "switch counter" row (head office, Counter 1, Counter 2). Nothing else on the page. Everything else of the app stays in "More".
- **Add product:** name (suggestions, "copy from existing"), MRP, cost (only with the accounts permission), category chips, 14 colour chips, size chips (quick ranges Ladies 36–41 / Gents 39–45 / Baby 18–30, 16–50 under "more sizes"), a per-cell pair count, a live summary, one Save, barcodes for every colour × size, "Add another (copy this)". **Restock** is the same screen: find the article by scan or name, the chips show the stock already there, "Same as last time", an optional supplier + how it was paid, one Save, and a labels button that opens the label page with exactly the received pairs ticked.
- **POS:** per cart line "the customer paid (per pair)" with −/+ 10 and quick-amount chips; the discount = MRP − paid is computed and stored as the ordinary line discount; typing more than the MRP asks first (and the line stays at the MRP). The receipt gets a "total saving" line.
- **Exchange:** the existing return flow, now with the last 10 bills as tappable rows and one-tap reasons.
- **Available stock:** pairs / articles / retail value (cost value only with accounts), search by name or scan, category / status / colour / size filters, CSV + PDF.
- **Sales summary:** Today / Yesterday / This week / This month / any date range, net sales = the existing report's figure exactly (a test ties them), tables by counter, day, payment method and article (item, pairs, sale, profit with permission), CSV + PDF.
- **Generate bill:** the bills list (search by invoice / phone / name, date presets, this counter / all counters) with reprint, and "missed sale" = the POS in late mode (choose the day, the sale is dated that day, cash is booked on the entry day, an activity-log row is written).
- **Old stock:** a colour × size with no sale, stock-in, exchange or restock for 3 months is voided (the pairs leave the live stock; the row, barcode, a void record with date and reason, and an activity-log entry stay; the owner — or stock+accounts — can undo). A warning list shows 14 days before. It runs by itself once a day when anyone opens the stock page; `php artisan shoe:void-old-stock` (`--dry`, `--shop=ID`) is the optional cron backup.

### 18.4 Decisions I took (the owner can reverse any)
- The main shop is the head office (cannot sell); the owner's login lands on Counter 1 and can switch. Bill numbers run on one business-wide sequence. Exchange works within one counter (the 2026-11-27 rule is kept).
- A sale typed above the MRP is kept at the MRP after confirmation (the server stores only discounts ≥ 0).
- Late-entry cash is booked on the entry day (the money is in the drawer now). Anyone except the owner can go back at most 35 days.
- Account type is `paid` (a demo account is never pooled). `article_series` is NOT granted (it writes the cost into a barcode); all barcodes are plain ZV codes.
- Size ranges and the 14 colour names are the brief's; the Ladies/Gents/Baby ranges are a sample to confirm with the client.
- Day/night mode is remembered per user on the device.

### 18.5 Verification
- **PHP:** **2,310 passed (18,275 assertions), 0 failed** (baseline before the work: 2,241 passed; +69 new tests; no existing test was edited). **Vitest: 424 passed** (416 + 8 new).
- New tests: `SetupNewValanceShopTest`, `ShoeQuickIsolationTest`, `ShoeProductTest`, `ShoePosTest`, `ShoeStockReportTest`, `ShoeSalesSummaryTest`, `ShoeOldStockTest`, and the golden scripted day `OtherShopScriptedDayTest`.
- **Real browser, local MariaDB (QA database), phone 390 + laptop 1366** — four reusable scripts in `tests/QA/browser/`: `shoe-dashboard.js` (order of the nine buttons, two columns, ≥ 48 px targets, contrast 10.6:1 light / 12.9:1 dark, pressed button black, dark mode remembered, counter switch shares one stock), `shoe-product.js` (new article = name + price only, 7 taps; **restock 3 colours × 4 sizes = 10 taps, 0 keystrokes**; "Same as last time" = 2 taps; the label link carries exactly the received pairs), `shoe-pos.js` (discount, confirmation above MRP, receipt saving line, bills search, late entry, exchange helpers, no sideways scroll), `shoe-reports.js` (stock + sales + old stock, CSV/PDF downloads, net sales = headline). All ALL OK, no console errors. The browser run found two real bugs the PHP tests could not see (colour/size chips threw on every tap; "Same as last time" could repeat a stale pattern) — both fixed.
- **Local self-check sweep (MariaDB):** New Valance, the restaurant demo and Roxie — 120 pages each, **0 FAIL, 0 SLOW**.

### 18.6 Isolation evidence (the other shops are unchanged)
1. Full PHP suite and Vitest before and after (above) — no existing test was edited to pass.
2. **Scripted day on other shops, old code vs new code:** `OtherShopScriptedDayTest` replays a fixed day (sales, returns, expense, restock) and compares the raw database to a golden file taken before the work — identical.
3. **Second-shop test:** New Valance trades (sell, restock, void) while an ordinary shop's cash, stock, prices, bill counter and sale count are asserted unchanged.
4. **Screenshots, dashboard / POS / More / Khata of Roxie and the restaurant demo at 390 and 1366, old code vs new code, back to back: 16 of 16 pixel-identical** (the footer's build hash is masked — it changes with every build). One honest note: in one later run 4 restaurant-phone screenshots differed by ~200 anti-aliased pixels; two runs of the SAME new code differed in exactly those four, while the old code vs a fresh new run was 16/16 identical again — rendering noise, not the code.
5. **Compiled CSS:** `tests/QA/css-scope-check.js` — 1,519 old rules, all still present and unchanged (0 changed or missing); the 153 added rules are all inside `.theme-newvalance`; 0 violations.
6. **Page data and query counts:** `tests/QA/isolation-props.php` (frozen clock) — for Roxie and the restaurant demo, 12 main pages each: status, **query count** and a hash of the page props, old code vs new code: **24 of 24 identical**. (The only thing that differs is the build's asset version, which is excluded.)
7. Production read-only before/after comparison of the paid shops' key figures: to be done at deploy time (see 18.8).

### 18.7 Deliberately not built / for later
- The cron line is optional (the void also runs lazily): `0 3 * * * php /home/<user>/domains/<domain>/pos_app/artisan shoe:void-old-stock >> /dev/null 2>&1`.
- Cross-counter exchange stays refused (the owner's earlier decision). The label page does not show a "N labels pre-ticked" banner (the rows are simply ticked).

### 18.8 When approved ("commit gp go")
Stage only this batch → commit → push; on production: `zaylotix:backup` → `git pull` → `migrate --force` (2 new tables) → `optimize:clear` → `php artisan shop:setup-newvalance "<names>" --password=<chosen>` → `zaylotix:self-check --sweep` for the new shop and every paid shop → read-only SELECT comparison of the paid shops' key figures (with a warm-up request first), 45 s between SSH connections.

### 18.9 The deploy (2026-12-04, on the owner's words "commit gp go")
- Commit `cef9d07a`, pushed. Production: database backup first (`zaylotix-pos-2026-12-04_222720.sql`), `git pull` (production was on `b1e2408e`), `migrate --force` (only `2026_12_06_000001_create_shoe_quick_tables`, two new tables), `optimize:clear`. The new routes and both commands (`shop:setup-newvalance`, `shoe:void-old-stock`) are registered.
- `shop:setup-newvalance --password=…` with the placeholder names: head office **#401** "New Valance", counters **#402** "New Valance Branch 1" and **#403** "New Valance Branch 2"; login phone 01900777001. Dry-run first, nothing written; then the real run.
- **Before/after key figures (read-only, SELECT only, session read-only) for every paid shop** — Baby Park & Liberty (#80), its Agrabad branch (#81), SEAMAN (#157), Liberty Bali (#385): cash, bank, invoice counter and, for sales, sale items, products, variants, customers, payments, expenses, purchases, returns, damages, suppliers, users and the other money tables, count + sums + last-created time. Taken 22:27 (before the pull) and 22:32 (after the account was created): **0 differences**; the only change anywhere is the three new shop rows (max shop id 400 → 403).
- `zaylotix:self-check --sweep` on production: 120 pages tried per shop, **0 SLOW, 0 page problems** for every paid shop, the demo restaurant (399) and Roxie (400): 0 FAIL, 0 SLOW. Three FAIL lines in the all-shops run, none caused by this deploy:
  - **#401 "POS catalogue loads (0 products)"**: the new shop has no products yet. The head office does not sell anyway. Expected for an empty shop.
  - **#80 and #81 "supplier rows add up to the real stock value"** (2,405,177 vs 2,403,777 and 2,384,677 vs 2,384,077): the per-supplier report leaves out stock lines with zero or negative stock, the total includes them. The gap is exactly the Baby Park "crocs" articles that went **negative on 2026-12-04 at 19:35 and 20:19** (−800 − 600 = −1,400 at #80; −600 at #81), more than two hours before this deploy; this commit adds only new files beside AccountsController/StockValuation. Nothing in their data was touched. **For the owner:** Baby Park sold two crocs articles that were not entered in stock (stock −1 and −2); stock-in for them needs to be written. (A pre-existing 18 negative variants per Baby Park shop from 11-15 … 12-03 also exist, unchanged.)
- **Live login check:** `https://pos.zaylotix.com/login` as the new owner → `/app/home` shows the button dashboard (nine buttons in the agreed order, shop name "New Valance", Counter 1 active, the switch row with head office + both counters), no JS errors; screenshot compared by eye with the local one.
- Rollback, if ever needed: `php artisan shop:setup-newvalance --rollback` (refuses if any sale exists) and `git reset --hard b1e2408e` on the server; the two new tables are additive and harmless. Backup above.

## 19. New Valance: 6-month demo history, "new article" door, login lands on the dashboard (2026-12-05) — built, tested, **committed (`65b5f670`), pushed and deployed on the owner's words "commit gp go" (2026-12-05)**; what the deploy did is in §19.1
The owner's words (2026-12-04 night): "article add korar option nei, 6 maser dummy data dukao, system smooth koro."
- **Demo history — `shop:demo-newvalance`** (`app/Console/Commands/SeedNewValanceDemo.php`). ~6 months of believable trading for the three New Valance shops: 40 articles (Ladies / Gents / Baby / Accessories) with colour x size stock, a restock every week where popular cells ran out, bargained prices (the POS auto-discount), cash / bKash / Nagad, 24 named customers with a little due that gets collected, exchanges and returns, rent / salaries / bills, the owner putting cash in and taking cash out, credit stock-ins paid later, a few slow articles that fall into the 3-month old-stock rule (the real `shoe:void-old-stock` runs at the end). **Nothing is written around the app**: every row goes through the same code a tap does (`ShoeProductController` add/restock, `PosController::performCheckout`, `ReturnController`, `ExpenseController`, `PaymentController`, `SupplierPaymentController`, `CashTransactionController`) with the clock set to the day it "happened", so stock, cash, bank, dues, payables, invoice numbers and the activity log agree. Same seed = same shop. Touches only the three shops of one New Valance account (found by the owner's phone); refuses a shop that already has data unless `--clear`; `--clear` removes trading data only (never the shops, the owner login, features, categories, units); `--clear --wipe-only` is the hand-over day (the client gets an empty shop); `--dry-run` writes nothing.
- **Two real defects the first runs found, both in the command, both fixed:** (1) 27 exchanges failed because the new pair went out at MRP while the old one had been bought at a bargained price (the app asked for a customer phone for the difference) — the demo now swaps like for like; (2) one counter's till piled up 8 lakh — a month-end cash sweep (to the bank, and the owner taking some home) was added. And one that the SQLite test caught **before it ever ran on production**: Laravel's `Schema::getTableListing()` lists the tables of EVERY database on a shared MariaDB server and prefixes the schema name, so the "never wipe these tables" list did not match and the wipe would have taken the owner login with it. The wipe now takes only this application's own database (`Schema::getTables()` filtered by schema), refuses to run on an unexpected table list, and a test proves the owner login, the features and the other shops survive.
- **Result on the local QA database (seed 20261204, 6 months):** 2,008 sales / 2,719 pairs, 26 returns, 46 exchanges, 217 restocks, 120 expenses, 33 dues collected, 68 supplier payments; **0 negative-stock variants; cash and bank never negative**; 387–512 s. `zaylotix:self-check --sweep --shop=15`: 120 pages, **0 FAIL, 0 SLOW** (the first run flagged 2 SLOW pages that were cold-start effects of the first requests in a fresh process; the second run: 0). The four browser scripts (dashboard, add product, POS, reports) pass **on the 6-month data**. A single real checkout: ~125 ms, 54 queries.
- **"New article" door.** The Roxie-style Articles screen is the `article_series` feature, which this shop does NOT get on purpose (it writes the cost into the barcode as a cost code, and this shop's labels must never carry a cost). Instead the shop's own one-screen Add product / Restock page is now reachable the way an article screen is everywhere else: a "👟 নতুন আর্টিকেল" shortcut at the top of More, a row in More's stock group, and a row on the Stock page (all behind `shoe_quick`, shared files edited additively; a shop without the switch renders no extra node). The page and the dashboard tile are titled "পণ্য / আর্টিকেল যোগ", the first tab "নতুন আর্টিকেল". Colour chips show the full name (Black / Brown / Gold / Silver, not Blk / Brw / Gld / Sil).
- **Login lands on the dashboard.** Every shop's login page quietly pre-loads the POS screen (`prefetchSellPage` in `app.js`), which leaves `/app/pos` as the session's "intended" URL — so the shop's own dashboard was skipped after every login (seen on the live site). For `shoe_quick` shops only: that automatic intended URL is dropped and the landing route is the dashboard (`LoginController`, `DefaultLandingRoute`); a real deep link still wins and every other shop keeps the sell-first landing (test: `ShoeQuickIsolationTest`).
- **Isolation evidence for these edits.** Full PHP suite **2,314 passed (18,320 assertions), 0 failed** (2,310 before + 4 new demo/landing tests; one more, the wipe-only test, ran separately: 47 assertions in that file, all green); Vitest 424 passed. Screenshots of the other shops (Roxie, the restaurant demo; home / POS / More / Daily Khata, phone and laptop) taken with the OLD code and the NEW code back to back: **16 of 16 identical (pixels, text, CSS variables)**. (An earlier comparison against a set taken hours before showed 8 differences — stale data in the old set, not code: the same-minute old-vs-new run is the valid one.)
- **For the owner:** at hand-over, `php artisan shop:demo-newvalance --clear --wipe-only` empties the shop (the owner login and features stay) and the real client starts clean; a re-run of `shop:setup-newvalance` is not needed.

### 19.1 The deploy (2026-12-05, on the owner's words "commit gp go")
- Commit `65b5f670` pushed; production: `zaylotix:backup` (`zaylotix-pos-2026-12-05_055417.sql`) → `git pull` → `migrate --force` ("Nothing to migrate") → `optimize:clear` → `shop:demo-newvalance --dry-run` → the real run.
- **Seeder on production:** 173 s; 1,993 sales / 2,713 pairs, 30 returns, 45 exchanges, 210 restocks, 40 articles, 127 expenses, 20 deposits, 46 dues collected, 56 supplier payments; the old-stock void ran (121 colour x size, 364 pairs); **negative-stock variants: 0**; counter 1 cash 63,024 / bank 70,381, counter 2 cash 145,780 / bank 868,090, head office 0 / 0 (nothing is sold there).
- **Hosting gotcha:** the server freezes a `nohup` background process while no SSH session is open (CPU time and progress only advanced while a connection was attached). A held-open SSH session that waits for the PID (`while kill -0 PID`) finished it. Next time keep ONE session open instead of polling with separate short connections.
- **Other shops untouched:** key figures of every other paid shop (sales, items, products, variants, customers, payments, expenses, purchases, returns, damages, suppliers, users, cash, bank, invoice counter) taken read-only before and after: **4 compared, 0 differences**.
- **Sweep:** `zaylotix:self-check --sweep` = 120 pages tried, 60 opened, 0 problems, 0 SLOW; the two FAIL lines are "shop #402/#403 has no owner, skipped" (the counters are served by the head-office owner), not page failures.
- **Live check as the New Valance owner:** login lands on `/app/home` (nine buttons, head office + both counters in the switch row), no JS errors; More and Stock both show the "new article" link (Stock says 40 products); `/app/shoe/add`, `/app/shoe/stock`, `/app/shoe/sales` open in 1.5–2.4 s with real data, no JS errors.
- Hand-over day: `php artisan shop:demo-newvalance --clear --wipe-only` on the server (owner login and features stay; take a backup first).

### 19.2 Counters have no stock work (2026-12-05, after the deploy) — built, tested, **committed (`ac0d157e`), pushed and deployed on "commit gp go" (2026-12-05)**; deploy facts at the end of this section
The owner: "I click Branch 1 and cannot get into the branch" and "stock is bought in one place only, so the two branches have no stock work."
- **Branch switching itself is not broken** (checked in a real browser on the live site: the dashboard chips and the shell's header selector, from More, Stock and the shoe stock page; head office ↔ Branch 1 ↔ Branch 2, 302 on every switch, no JS errors). What it did was return to the same dashboard, which still showed Add product and Stock, so the counter did not feel like a different place.
- **Change (shoe_quick shops only, and only on a counter, i.e. a shop with a parent):** the dashboard no longer shows "Add product / article" and "Stock" (new prop `isCounter`); the "new article" links on More and on the Stock page are hidden too. The head office keeps Add product and Stock and has no POS; a counter shows POS, Exchange, Label, Label settings, Sales, Bill, Logout. Server-side the routes are unchanged (no block), so a direct URL still works.
- **Proof:** a new test shows stock added from the head office alone reaches both counters with the same barcode, and a restock at the head office tops up all three shops (22 tests in ShoeProduct + Isolation green); local browser run on the 6-month data: head office tiles `add, exchange, label, labelSettings, stock, sales, bill, logout`, both counters `pos, exchange, label, labelSettings, sales, bill, logout`, no new-article link on More/Stock at the counters; Vitest 424 passed; the demo tests still green (the rebuild-count band is now ±30%, because a re-run can differ by a few sales).
- **Deploy (2026-12-05):** backup `zaylotix-pos-2026-12-05_092805.sql` → pull → nothing to migrate → `optimize:clear`. Key figures of all 7 paid shops (incl. the three New Valance shops) before/after: **0 differences**; sweep 0 SLOW (the two FAIL lines are the usual "#402/#403 have no owner, skipped"). Live, as the New Valance owner: head office tiles `add, exchange, label, labelSettings, stock, sales, bill, logout`; Branch 1 and Branch 2 `pos, exchange, label, labelSettings, sales, bill, logout`; no new-article link on More/Stock at either counter; no JS errors. (A first live script run looked inverted only because it read the tiles before the switch finished; rerun with a wait on the chip state matched.)

### 19.3 Look-and-feel and admin clean-up for New Valance (2026-12-05) — built and tested locally, **NOT committed, NOT pushed, NOT deployed** (waiting for "commit gp go")
The owner: "the UI is so-so, not beautiful, things don't work, the New Valance admin is in a bad state — fix everything." The live pages all opened with no JS error, so "things don't work" could not be reproduced; what was found and changed:
- **Counter's bottom bar had a Stock tab** (missed in 19.2) → a counter now shows History (the sales list) + Due; the head office keeps Stock + Due.
- **Platform branding on a client's shop:** the black "A Zaylotix → product" strip is gone and the header shows the shop's own name (head office name on every counter) with a letter monogram when no logo is uploaded (`shoe_quick` only).
- **"How to do this" boxes:** shown open the first time a screen is seen on a device, then folded to their one-line header (tap to open) — `shoe_quick` only; every other shop keeps the always-open rule.
- **POS colour chips:** the empty grey photo square is not drawn for this shop.
- **PENDING-xxxx phone** is no longer printed under the shop name on More (this shop only), and the admin shop list says "no phone yet" instead of the placeholder (admin panel, all shops — display only).
- **Admin, head office page:** a new "Counters / branches" card lists each counter with its sales count, total, last sale date, cash and bank, each linking to the counter's own page; the "No sales yet" line explains the head office has none of its own (new test AdminShopBranchesPanelTest, 31 assertions).
- **Left for the owner (needs his data):** the real shop and counter names, the owner's name (still "Owner"), the monthly fee (blank, so the admin's Active MRR counts it as 0).
- **Proof:** isolation screenshots of the Roxie and restaurant demos (phone + laptop, 4 pages each), old code vs new code back to back: 16/16 identical; Vitest 424 passed; 100 related PHP tests passed; browser run on the 6-month data: strip 0, title = shop name, nav `হোম / ইতিহাস / বিক্রি / বাকি / আরো`, hint open on the first visit and folded on the second, no JS errors.

### 19.4 Liberty (Baby Park) receipt printed an orange page first, then the memo on page 2 (2026-12-05) — fixed locally in the same batch as 19.3, **NOT committed, NOT pushed, NOT deployed** (waiting for "commit gp go")
Reported with the PDF of INV-1025 (Chrome "Save as PDF" from the sale page): page 1 held only the orange "subscription ends in 5 more day(s)" banner, the memo only started on page 2.
- **Root cause (reproduced locally with `page.pdf()` on the 6-month QA data, shop expiry set to +5 days: 2 pages, banner visible in print):** the shared top banners (`.expiry-banner`: subscription ending, offline, new version, pending sync, open shift, impersonation) were never hidden by the global print rule, and the memo sits on its own named `@page thermal58/thermal80`, which forces a page break before it — so a visible banner took a whole first page. Also `#phone` kept its screen `min-height:100vh` and, at A4 width, its side lines.
- **Fix (`resources/css/app.css`, global `@media print` block):** `.expiry-banner` hidden in print; `#phone` loses min-height, border and shadow in print. Only AppLayout uses `.expiry-banner`. Result on the same sale: **1 page** in both A4 and thermal modes, receipt at the top.
- **Found while checking the PDF:** a counter with no number of its own printed `📞 PENDING-xxxx` on the customer's receipt (and in the WhatsApp receipt text). `ReceiptMemo.vue` and `support/receiptMessage.js` now skip a `PENDING-` placeholder; a real phone prints exactly as before.
- **For the printer itself (Chrome print dialog):** pick the Rongta printer, paper = its roll size (58/80 mm), margins "None", scale 100%, "Headers and footers" OFF (the PDF shows Chrome's date/URL header and footer — those are the browser's, not the app's).
- **Proof:** Vitest 424 passed; Roxie + restaurant demo screenshots (phone + laptop) old vs new code back to back: 16/16 identical (an earlier compare against a set taken an hour before showed one number differing in the restaurant home, "74" vs "79": live demo data, proven by the back-to-back run).

### 19.5 The deploy of 19.3 + 19.4 (2026-12-05, on the owner's words "commit gp go")
- Commit `7014599e`; production: backup `zaylotix-pos-2026-12-05_181008.sql` → pull → nothing to migrate → `optimize:clear`. Key figures of all 7 paid shops before/after: **0 differences**; sweep 0 SLOW (the two FAIL lines are the usual "#402/#403 have no owner, skipped").
- **Live, as the New Valance owner:** login lands on the dashboard; counter (#402): no black strip, header = "New Valance", bottom bar `হোম / ইতিহাস / বিক্রি / বাকি / আরো`; head office (#401): `হোম / স্টক / বাকি / আরো`. A real counter receipt (`/app/sales/31196`) printed to PDF = **1 page**; a test banner injected into the page is hidden in print; no `PENDING` text in the memo; no JS errors.
- Not checked live: the Zaylotix admin pages (no admin login on this machine for production); they are covered by AdminShopBranchesPanelTest and the local browser run.
- Still open for the owner: real shop/counter names, owner's name, monthly fee for New Valance; Liberty's own subscription ends in 5 days (from the banner on the PDF the shop sent); the Rongta printer settings in Chrome (paper 58/80 mm, margins None, scale 100%, headers and footers OFF).

### 19.6 Thermal receipt ran past the page and lost its right edge (Liberty's Rongta 80mm, 2026-12-05) — fixed, **committed (`b028927c`), pushed and deployed on the owner's words "live kore dao" / "commit gp go" (2026-12-05)**; see the end of this section
Evidence: the owner's screenshots — Rongta driver "80(72.1) x 99999/3276/297/210 mm" paper sizes, and Chrome's print preview showing the receipt with the prices on the right cut off and a horizontal scrollbar under the preview.
- **Reproduced locally** by measuring the memo on a 72.1 mm wide print page (273 px) with the shop on `paper_width = 80mm`: the memo spanned x = 18 … 320 px (47 px ≈ 12 mm past the page). Two causes: (1) `.paper-80` fixed the memo at 80 mm, wider than the driver's 72.1 mm printable page; (2) the screen's 18 px page padding (`#view`) was still applied in print, pushing the memo right.
- **Fix (`Sales/Show.vue`, print block only):** `#view:has(.paper-58/.paper-80)` has no padding in print; the thermal memo fills the page up to the roll's printable width (`width:100%; max-width:` 72 mm for the 80 mm roll, 58 mm for the 58 mm roll, `box-sizing:border-box`). A4 is untouched.
- **Result (same measurement):** 80 mm setting on a 72.1 mm page: memo x = 0 … 272 of 273 px, prices visible; 58 mm setting on a 58 mm page: 0 … 219 of 219 px; A4 and the thermal PDF still 1 page. Vitest 424 passed. Print-only CSS, so no screen page changes.
- **How the owner should set it up:** Windows → the Rongta printer → Printing preferences → Advanced → Paper size = **"80(72.1) x 99999 mm"** (roll; fall back to "x 3276 mm"), NOT "x 297 mm" (a 297 mm long page feeds blank paper); Chrome print dialog → same paper size, Margins None, Scale 100, Headers and footers off; app → More → Settings → Receipt/Label → paper 80mm. To be confirmed on the real printer after deploy.
- **Deploy (2026-12-05):** backup `zaylotix-pos-2026-12-05_183547.sql` → pull → nothing to migrate → `optimize:clear`; key figures of the 7 paid shops before/after: 0 differences; sweep 0 SLOW (the usual two "no owner, skipped" FAIL lines). Live, on a real counter receipt in print mode: 58 mm class on a 58 mm page = memo x 0…219 of 219 px; 80 mm class on a 72.1 mm page = 0…272 of 273 px, no horizontal scroll. Findings from Liberty's own screen after the first fix attempt: paper size "80(72.1) x 99999 mm" makes Chrome answer "Print preview failed" (too long a page): use "x 3276 mm" or, as the safe fallback, "x 297 mm". The real-printer result is still to be confirmed by a photo/printout from Liberty.

### 19.7 iPhone camera scanner: repeated permission prompts and slow / far-away reads (2026-12-06) — **NOT committed, NOT pushed, NOT deployed** (waiting for "commit gp go")
The owner (Liberty Bali): "iPhone scans take long, Android is a bit faster; I want it like a real hardware scanner; and the iPhone keeps asking for camera permission."
- **Why iPhone is slower (measured with `tests/QA/browser/camera-speed.js`, Chrome on Windows has no native `BarcodeDetector`, exactly like iPhone Safari):** Android Chrome decodes with its native detector; iPhone Safari has none, so html5-qrcode falls back to ZXing-JS, which reads a 400-640 px-wide label in ~0.85-1.0 s but **does not read a 300 px-wide (1.3 px per bar) label at all within 10 s**. An iPhone's lens cannot focus closer than ~12 cm, so the label is small in the picture: that is the "hold it for a long time" symptom.
- **Built (iPhone/iPad only): `support/cameraKeeper.js`, installed in `app.js`.** One camera capture is kept alive and each scanner open gets a clone of its track, so Safari is asked once, not on every 📷; the real camera is released 5 minutes after the last scanner closes or when the page is left. Verified in the browser with an iPhone user-agent: 3 open/close cycles = **1** real `getUserMedia` call, the picture plays every time; with an Android user-agent: 3 calls, unchanged. 6 new Vitest tests; whole Vitest 430 passed. **Not tested on a real iPhone** (no device here): the prompt behaviour of Safari is the documented one, but it needs the owner's confirmation. The camera indicator stays on up to 5 minutes after scanning.
- **Decoder (owner said "yes, add the library", 2026-12-06): npm `barcode-detector` 3.2.5 (zxing-cpp compiled to WebAssembly; it brings `zxing-wasm` 3.1.8; `npm audit` lists nothing for either).** `support/scannerLibrary.js` replaces `await import('html5-qrcode')` at all 8 scanner screens (POS, clothing POS, stock, restaurant order, rentals ×2, CameraScanner, SmartScanSheet). Where the browser has **no** BarcodeDetector (iPhone Safari, desktop Chrome on Windows) it installs the zxing-cpp one as `window.BarcodeDetector` — the .wasm (946 kB, 413 kB gzip) is served from our own /build/assets, never a CDN — and html5-qrcode uses it by itself. On that path only: (1) html5-qrcode's alternating "second opinion" ZXing-JS decoder is dropped (it would make every other frame slow again); (2) the camera is asked for 1080p instead of 720p and the full-screen picture is laid out 3x instead of 2x (`.scan-ss3` in app.css; the scan box and gold frame follow automatically — frame centre offset 0.0 px on all 4 screen sizes) so the decoder really gets the 1080p pixels. **Android Chrome (native detector) is untouched — the same code path as before.** If the WASM cannot load or start within 6 s (offline first visit, old iOS) the scanner opens exactly as before with the JavaScript decoder (proved with `--blockwasm`: 400/640 px labels still read in ~1.1 s, 300 px not read — the same as the baseline). On an iPhone/iPad the engine is fetched in the background 3 s after any /app page opens, so the first 📷 tap does not wait for the download.
- **Measured (`camera-speed.js`, synthetic camera, same machine, tap → product on screen; the fast-engine times include loading the WASM on the tap because a desktop is not warmed):** JavaScript decoder before: 300 px label **not read in 10 s**, 400-640 px ≈ 0.85-1.0 s. Fast engine: **300 px read in 0.5-1.2 s**, 370 px 1.0 s, 400-640 px 0.5-1.3 s; EAN-13 300/500 px: 0.52/0.69 s; short CODE_128 (ZV12345) 300/500 px: 0.52/0.54 s. Physical limit: 250 px (1.07 px per bar) and below are still not read. QR is not covered by the synthetic camera (no QR source in the harness); zxing-cpp reads QR natively.
- **Proof of no side effects:** Vitest 437 passed (7 new for the loader: Android path untouched, fallback on failure and on timeout, retry after failure, one load for many callers, single engine + 1080p only on the fast path, caller's options not mutated); Roxie + restaurant demo screenshots (phone + laptop, 4 pages each), old code vs new code back to back: **16/16 identical**. The camera-speed harness now also takes `--format=` (EAN13…) and `--blockwasm`, honours the resolution the page asks for, and prints which engine read the label. **Still to be confirmed on a real iPhone** (permission behaviour, real-lens sharpness, WASM on the oldest iOS in use at Liberty).

### 19.8 The deploy of 19.7 (2026-12-06, on the owner's words "commit gp go")
- Commits `06c55f6d` (scanner) and `b7a83919` (`.wasm` served as `application/wasm`); production: backup `zaylotix-pos-2026-12-06_194413.sql` → pull → nothing to migrate → `optimize:clear`. JavaScript/CSS only, no PHP or database change. Page sweep of all paid shops: 0 SLOW; the two FAIL lines are the known Baby Park negative-stock supplier-total data (#80/#81), not code.
- **Live check (headless Chrome against https://pos.zaylotix.com, no login):** the engine loads and starts from our own server in ~1.7 s on a cold cache and `BarcodeDetector.detect()` runs on a canvas. Found: Hostinger first served the .wasm as `text/plain` (the browser logged "streaming compile failed … falling back to ArrayBuffer", still worked) → `public/.htaccess` now has `AddType application/wasm .wasm`; after that, 0 console errors and the file comes as `application/wasm` (413 kB brotli).
- **Still to be confirmed on a real iPhone by the owner / Bali:** one permission prompt then none; time to read a label.

### 19.9 Admin "View as" on a New Valance counter did nothing (2026-12-06) — fixed, committed `16a7d221`, deployed on "commit gp go"
- Cause: counters (#402/#403) have no user of their own (the head office's owner switches between them); `ImpersonationController::start` looked only for an owner of the clicked shop and bounced back with a (not shown) error. Production read-only check: #402/#403 have 0 users, #401 has the one owner; features of the two counters are identical.
- Fix: a counter with no owner → log in as its head office's owner and open that counter (`active_branch_id`); any counter left from an earlier impersonation is cleared on start/stop. No change for a shop that has its own owner. Tests: new `AdminRbacAndImpersonationTest` cases (view as Branch 2 → home renders the Branch 2 dashboard; then Branch 1, then head office with no leftover; ownerless shop with no head office still errors); Admin/Shoe/Impersonation/Branch filter: 354 passed.
- Deploy: backup `zaylotix-pos-2026-12-06_212817.sql`, pull, nothing to migrate, caches cleared. PHP only, no front-end build. **Not clicked live** (no admin login on this machine for production) — the owner is to click View as on Branch 1/2 and confirm.
- Not reproduced: "owner's own login, Branch 2 home page does not open, Sales History does" — on the local 6-month data the same owner login opens home, shoe sales and sales history on the head office and both counters with no error; waiting for his screenshot/details if it still happens.

### 19.10 New Valance home screen redesign: cards, laptop sidebar, phone bottom bar (2026-12-07) — built and tested locally, **NOT committed, NOT pushed, NOT deployed** (waiting for "commit gp go")
The owner did not like the button-only home page ("dashboard blank thakuk, buttons-gulo card kore dao, laptop e sidebar, mobile e niche navbar, shundor interface"):
- **Home (`Shoe/Dashboard.vue`):** a welcome band (shop name, counter name pill, date, day/night button), the owner's counter switch, then one card per everyday job (icon tile, name, one-line hint). No numbers or charts — the area is kept clean until the owner says what to show. Cards: 2 per row on a phone, 4 on a laptop; the logout card is gone (it is in the header and the sidebar). The shell is no longer hidden here (`vm-clean` removed): phone = top bar + bottom bar, laptop = sidebar.
- **One list of jobs (`composables/useShoeNav.js`)** drives both the cards and the laptop sidebar (permission-gated like the screens; a counter has no add-article/stock entry, the head office has no POS). The sidebar highlights the current page from the address (the shoe pages all report `active="home"`). Sidebar = this shop's jobs + the head office's purchase/damage/count entries + the usual Accounts and Settings groups; the generic selling/inventory items this shop never uses (units, price update …) are left out. The shop's monogram replaces the Zaylotix mark, the "A Zaylotix product" line is hidden (support contact kept), and the sidebar text/icons are now readable (they were maroon on dark brown).
- **Proof:** `shoe-dashboard.js` (updated: eight counter cards in order, no logout card, phone top+bottom bar visible, laptop sidebar visible with the jobs, 4 cards per row, AA contrast 10.6:1 light / 12.9:1 dark, press turns black, dark mode remembered, counter switch, same shared stock) ALL OK on phone and laptop; screenshots checked in light and dark, counter and head office; Vitest 437 passed; PHP `Shoe|Valance` filter 76 passed; `css-scope-check.js`: 0 violations (the 20 "changed" old rules are all `.theme-newvalance` rules replaced by this redesign); Roxie + restaurant demo screenshots (phone + laptop), old vs new code back to back: 16/16 identical.

### 19.11 The deploy of 19.10 (2026-12-07, on the owner's words "commit gp go")
- Commit `53c04405`; production: backup `zaylotix-pos-2026-12-07_091227.sql` → pull → nothing to migrate → `optimize:clear`. Front-end only. Page sweep of all paid shops: 0 SLOW; the two FAIL lines are the known Baby Park negative-stock supplier totals (#80/#81).
- New build files answer 200 on the live site. **Not opened live as the New Valance owner** (no password on this machine); the owner is to look at the home page on laptop and phone, in light and night mode.

### 19.12 New Valance neutral black/white redesign (2026-12-07) — built and tested locally, **NOT committed, NOT pushed, NOT deployed** (waiting for "commit gp go")
The owner's brief: a professional neutral look (no maroon, no yellow), light by default with an independent night mode, compact header, mobile-first, every New Valance page, and **no change for any other shop**.
- **Theme (`resources/css/newvalance.css`, rewritten):** light = white cards on a #F5F5F5 page, #171717 ink, #666 secondary, #E5E5E5 borders, black primary buttons; night = #111 page, #1A1A1A cards, white text, #A3A3A3 secondary, #333 borders, white primary buttons. No gradients, no heavy shadows. The base sheet's green/orange accents (price text, hint box, quantity buttons, category tabs, qty badge, grand-total bar) are mapped to the same neutral greys *inside the theme only*; places where the base sheet hard-codes white text on the primary colour follow the "on primary" colour so they stay readable in night mode (found and fixed: the active category tab was white-on-white).
- **Shell:** slim header (shop, branch switcher, night/day button with sun/moon icons, notifications, language, logout), white sidebar (charcoal in night) on a laptop, bottom bar on a phone. The night/day button moved from the home page into the header so it is on every page.
- **Home:** greeting, shop, counter name and date; a white "Today's sales" card (amount, bills, pairs sold, pairs returned, link to the full summary); the owner's counter switch (one scrollable row on a phone); round-icon action cards, 3 per row on a phone, 4 on a laptop with their one-line hint (in the style of the owner's reference screenshots, but neutral — the reference's coloured icon circles were rendered grey per the brief).
- **Today's figures (`SalesSummary::headline`, `ShoeDashboardController::today`):** the same numbers as the "আজ" button of the sales summary; head office = every counter together, a counter = itself; `null` (card hidden) for a user without `reports`/`sales_history`. Test `test_the_home_cards_today_figures_equal_the_summary_pages_today_and_follow_the_branch`. Easy to remove if the owner wants the home blank again.
- **Pages looked at (screenshots):** phone 390 + laptop 1366, light and night: home, POS, bills/receipts, more; light only: sales history, sales summary, returns, barcode labels (these four were viewed before the last green-to-grey tweak, which only recolours accents); light and night: memo & label settings (printer). Customers and the head-office add/stock pages were screenshotted but not individually inspected. Theme variables are inherited by `newvalance-pos.css` / `newvalance-product.css` (unchanged).
- **Proof:**
  - `shoe-dashboard.js` (updated for the new design: today card, 3 columns on a phone, only neutral colours on the home, light-grey press, contrast, remembered night mode, counter switch, shared stock): **ALL OK**.
  - `css-scope-check.js` against the compiled CSS of HEAD: **0 violations**; the 85 changed old rules are all `.theme-newvalance` rules.
  - `isolation-shots.js` old build vs new build on two other shops (Roxie, a restaurant), phone + laptop, 4 screens each: **16/16 identical (pixels, text, CSS variables)**.
  - PHP `--filter="Shoe|Valance|Impersonat|Admin"`: 170 passed (1502 assertions). Vitest: 437 passed.
- **NOT tested:** a real iPhone/Android phone, the real printer, a live login as the New Valance owner on production (no password here). Only the home, POS, bills, more and sales-history pages were inspected in night mode; the remaining pages were inspected in light mode. The local demo has nothing sold today, so the card was seen with ৳0; non-zero figures are covered by the PHP test only. At 360 and 430 px a scripted check found no sideways scroll on home, POS, sales summary, bills, returns, barcode labels, label settings and more (the 360 px home was also looked at).

### 19.13 The deploy of 19.12 (2026-12-07, on the owner's words "commit gp go")
- Commit `3cab3d25`; production: pull → nothing to migrate → `optimize:clear`; database backup `zaylotix-pos-2026-12-07_102933.sql` (taken right after the pull — I first used a wrong command name, so the backup step was skipped until then; no migration ran, so the data was not touched in between). Front-end plus one controller/support class; no schema change.
- Live check: the AppLayout CSS bundle (AppLayout-B5A9U3B7.css) answers 200 on the live site and contains the new home-card rules; login page 200. **Not opened live as the New Valance owner** (no password here) — the owner is to look at home, POS and sales history on phone and laptop, in light and night mode, and tell me anything that looks wrong.

### 19.14 Light theme: white + maroon accent; "Add article" on the Stock page (2026-12-07) — built and tested locally, **NOT committed, NOT pushed, NOT deployed** (waiting for "commit gp go")
The owner: "theme white e thakle ekta marron er combination rakte bolechilam" and "stock e article add korar option nai … add product er kono kaj nei, hobe add article".
- **Light theme = white + maroon `#7A1630`** (primary buttons, active tabs/chips, prices, links, the monogram, round icon circles `#F6E3E7`, pressed state). **Night mode is unchanged (black/white, no maroon)**. Only variables and a few `html:not([data-vmode="dark"]) .theme-newvalance …` rules in `newvalance.css`.
- **Stock page (head office, `Shoe/Stock.vue`):** a full-width "+ আর্টিকেল যোগ করুন" button at the top → the existing add/restock screen (`app.shoe.add`). The home card and that screen's title now read "আর্টিকেল যোগ" / "Add article" (was "পণ্য / আর্টিকেল যোগ"). The standard "নতুন আর্টিকেল" entry in the More menu is untouched.
- **Proof:** `shoe-dashboard.js` ALL OK (updated: maroon family allowed on the home, pressed card is a soft maroon tint); `css-scope-check.js` 0 violations (85 changed old rules, all `.theme-newvalance`); Vitest 437 passed; PHP `Shoe|Valance` 77 passed.
- **Isolation of other shops:** Roxie 8/8 identical and restaurant phone identical; the restaurant *laptop* screenshots differ by 70–300 anti-aliased pixels between the deployed and the new build while the text and CSS variables are identical. A dump of the computed layout and styles (position, size, colour, font, opacity… of all 383 elements) of one such page (restaurant Daily Khata, laptop) differs in exactly one value: the opacity of the pulsing "live" dot (0.982 vs 0.969) — a running animation, not a style change. So I read the pixel differences as animation/anti-aliasing timing, not a style change, but the byte-identical proof is **not** achieved this time (it was 16/16 for the first redesign).
- **Not tested:** the "Add article" button was seen in a screenshot of the Stock page (phone, light) but not clicked end to end; the add/restock screen itself is unchanged and covered by the existing tests.

### 19.15 The deploy of 19.14 (2026-12-07, on the owner's words "commit gp go")
- Commit `d5db5a0b`; production: backup `zaylotix-pos-2026-12-07_110009.sql` (taken BEFORE the pull this time) → pull → nothing to migrate → `optimize:clear`. Front-end only.
- Live check: `AppLayout-DcAF8_kn.css` answers 200 and contains the maroon `#7a1630` rules; login page 200. **Not opened live as the New Valance owner** (no password here).

### 19.16 The Stock card is back on the counters (2026-12-07) — built and tested locally, **NOT committed, NOT pushed, NOT deployed** (waiting for "commit gp go")
The owner: "stock button chilo, eta koi niye gelo". My home redesign (19.10) had hidden Stock on a counter ("stock is bought at the head office only"), which also took away the way to LOOK at stock.
- A counter (and a user on it with the `stock` grant) now has the "স্টকে কী আছে" card on the home screen and in the laptop sidebar. The page is the same pooled stock as the head office sees (same figures); the "+ আর্টিকেল যোগ করুন" button is hidden on a counter (`canAdd` prop from `ShoeStockController`) — adding articles stays at the head office. The route itself was never closed to counters (it needs only the `stock` grant), so no permission rule changed.
- The phone's bottom bar on a counter is unchanged (Home, History, Sell, Due, More); stock is reached from the home card or the More page.
- Proof: new test `test_a_counter_can_look_at_the_shared_stock_but_is_not_offered_add_article` (ShoeStockReport 10 passed, ShoeQuickIsolation passes); `shoe-dashboard.js` ALL OK (counter now has nine cards, stock after sales summary); screenshots of the counter's home (laptop) and stock page (phone) looked at. Full PHP/Vitest suites and the other-shops screenshot comparison were **not** re-run for this small change (it touches `useShoeNav.js`, `Stock.vue` and one controller prop, all New Valance only).

### 19.17 The deploy of 19.16 (2026-12-07, on the owner's words "COMMIT GP GO")
- Commit `5f1d2186`; production: backup `zaylotix-pos-2026-12-07_112241.sql` (before the pull) → pull → nothing to migrate → `optimize:clear`. The new `Stock-jjSglhiA.js` (with the `canAdd` prop) and the CSS bundle answer 200 live; login 200. Not opened live as the New Valance owner (no password here).

### 19.18 Restock in 2 taps: "size 37, Black, 2 pairs" (2026-12-07) — built and tested locally, **NOT committed, NOT pushed, NOT deployed** (waiting for "commit gp go")
The owner: "product restock jate ekdom easy hoi — 42 size, black color, 2 ta restock, just 2 bar click, typing er jhamela ekdom komai pela".
- **Before:** restock = pick the article → tap each colour chip → tap each size chip → set "pairs per cell" → check the grid → Save (≈ 8 taps for one size/colour; the boxes were far down the page).
- **Now (`Shoe/AddProduct.vue`, restock mode only):** picking the article puts ITS OWN colours and sizes on a grid straight under the article card; every box starts at 0 (Save stays off until a box is tapped); one tap on a box = +1 pair (a small − undoes), the box also shows what is in stock. The colour/size chips moved below the grid and are only for a colour or size the article does not have yet. The "pairs per cell" stepper is hidden in restock (it stays for a NEW article, whose boxes still start at 1). "Same as last time", price/cost change, supplier and the label link work as before.
- **Measured (`shoe-product.js`, phone 390, local QA database):** restock of one size+colour with 2 pairs = 5 taps counting every step (open Restock, pick article, tap box, tap box, Save) and 0 keystrokes; 3 colours x 4 sizes (one new colour, one new size) = 17 taps, 0 keystrokes, 12 pairs; "Same as last time" = 2 taps. A new article still types only name + price (18 keystrokes).
- **Proof:** `shoe-product.js` ALL OK (updated for the new flow; it writes to the QA database only), PHP `Shoe|Valance` 78 passed, Vitest 437 passed, CSS scope check 0 violations. The 1-box screenshot was looked at.
- **Not changed / not tested:** finding the article still needs a search or a tap on the "recent" list (a scan of the barcode also works); an article with many colours x sizes makes a wide grid that scrolls sideways on a phone — not tried with 8+ sizes on a real phone.

### 19.19 The deploy of 19.18 (2026-12-07, on the owner's words "commit gp go")
- Commit `bb87d93c`; production: backup `zaylotix-pos-2026-12-07_115422.sql` (before the pull) → pull → nothing to migrate → `optimize:clear`. Front-end only. The new `AddProduct-Bu2BmloL.js` answers 200 live; login 200. Not opened live as the New Valance owner (no password here).
