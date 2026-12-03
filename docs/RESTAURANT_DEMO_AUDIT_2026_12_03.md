# Restaurant demo — UX / UI audit, improvements and competitor benchmark (2026-12-03)

Scope (owner's brief): look at the existing Zaylotix restaurant demo as an owner, manager, cashier and waiter would; find what slows people down or confuses them; fix it inside the existing Laravel / Vue architecture; keep the brand; compare honestly with 3S Softech Limited. No new module, no fake data, no production change — everything below was done and measured **locally** (QA database, real Chrome). Nothing is deployed until the owner says "commit gp go".

## 1. How it was audited

- **A measuring tool, not just screenshots** — `tests/QA/browser/restaurant-audit.js` opens 15 restaurant screens at four sizes (phone 390 px, tablet portrait 820, tablet landscape 1180, laptop 1366) and measures inside the page: sideways overflow, controls smaller than a fingertip (40×36 px) on touch sizes, text under 12 px, console errors, load time.
- **Real work, as each role** — `tests/QA/browser/restaurant-flows.js` does what people do, counting taps: a **waiter** on a phone (new order, dishes, one with a size, review, seat), the **kitchen** on a tablet (accept → start → ready), a **cashier** on a landscape tablet (bill, discount, cash received, change), the **owner** on a laptop (first look at the home screen).
- The existing end-to-end scripts were re-run on the new screens (`restaurant-qr.js` customer → kitchen → cashier → Daily Khata; `restaurant-menu.js`; `pos-cards.js` Liberty's card layout at 11 widths; `tables.js` 32 data tables).

## 2. What the audit found (before) — and how it was classified

### P1 — critical (a person loses time or gets it wrong)
| # | Finding | Evidence |
|---|---|---|
| 1 | **Waiter on a phone: the order panel sat above the menu.** Adding a dish meant scrolling past the whole cart, and every cart line carried a note box, a discount box and a big "served" button (~230 px per line). | order screen on a phone: 94 controls on first screen, 12 too small to tap, 75 texts under 12 px |
| 2 | **Tables floor in the wrong order** — "টেবিল ১, ১০, ১১, ১২, ২, ৩…" (a plain text sort, Bengali digits included). | tables screen |
| 3 | **Delete button on every free table card** (a destructive action in the main working view, drawn half outside its card). Big 2-column cards, so 12 tables needed scrolling; no amount / time at a glance. | tables screen |
| 4 | **The owner's home did not answer "কত টাকা বাকি?"** — no dues anywhere on the first screen; nothing said what needs a look. | home screen |
| 5 | **Text below 12 px nearly everywhere and fingertip-sized controls missing** — header buttons 33 px, back link 20 px high, labels 10–11.5 px. | phone: tiny text on 15 of 15 screens (home 53, order 75, sales history 58, online orders 87), small tap targets up to 119 (stock) |
| 6 | **The customer display was a cashier screen** (side menu, shift banner, page title around a plain emoji grid). | cds screen |

### P2 — visual design / usability
- The customer QR menu was a plain list with a 56 px thumbnail, orange accent (off-brand), no search, no "popular", no dish details.
- The bill sheet: one payment method only, fixed-amount discount only, no "cash received → change".
- The shift banner and page header take ~37 % of a 800 px screen before any content.
- The menu-management screen is dense on a phone (91 small controls).
- Lists (online orders, sales history) use 11 px pills and 26 px high filter chips.

### P3 — premium touches / competitive
- Home: how today compares with yesterday; a "needs a look" list from real figures; sales trend.
- A food-delivery-style menu for the customer.

### Demo-only observations (not app bugs — a seeded demo ages)
- Today's sales read ৳0 whenever the demo was not rebuilt that day, the two live orders on the floor read "14 hours ago / 896 minutes" and the shift banner reads "23h+". The history is written once, so every later day looks stale. **Not changed** — the fix is a scheduled nightly refresh of the demo shop, which needs the server cron (the pending hPanel step) and the owner's decision.
- The Bengali invocation as the home page title is a deliberate existing product choice (`home.greeting`); left alone.

## 3. What was changed

| Area | Change |
|---|---|
| **Tables floor** | Natural order in Bengali and Latin digits (`RestaurantTableController::naturalKey`); compact tiles (6 across on a laptop) coloured by state — free / running / food ready to serve / open longer than 90 min — each running table shows amount, items, how long, waiter, "kitchen not told yet"; the delete button moved to the "add table" sheet (no role loses the capability). The owner's food-first flow is untouched. |
| **Order screen (waiter / cashier)** | Phone and portrait tablet: **the menu first**, the order one tap away from a bar at the bottom (same pattern as the retail POS); the order opens full screen. Laptop and landscape tablet: unchanged two-column layout. Cart lines are compact: name, options, price, quantity — "⋯ note / discount" opens the two boxes (shown anyway when the line already has a note or discount), "✅ served" is one tap. |
| **Bill sheet** | "Customer gave ৳___" with exact / next-note buttons and **change to give**; discount in **5 / 10 / 15 %** besides the amount; **part cash + part bKash/Nagad** (the bill endpoint already took a list of payments — a test pins that contract). Nothing changed in the bill logic. |
| **Owner home** | New card **dues** (what customers owe, how many people; what the restaurant owes suppliers for people who see the accounts), **yesterday by this same time of day** with the % (never a whole yesterday against a morning), and a **"needs a look"** list built only from real figures: orders waiting over 20 min, ingredients running low, dishes marked sold out, today's waste, a shift open over 14 h. The cards use the app's colour tokens (light and dark). |
| **Customer menu (QR) and counter display** | One shared component (`MenuBoard.vue`) in the Zaylotix colours (purple `#6E37E8`, pink highlight `#F72F82`, ink `#0E0B1A`, lavender `#F7F5FF`; flat, no gradients): header with the restaurant, search, **category chips that follow the scroll**, **popular dishes** (real best sellers of the last 30 days, voided bills left out; shown only with enough history), cards with name, description, price ("from" when there are sizes), prep time, photo or emoji tile, a "+" / stepper on the customer's phone, and a details sheet with every size and add-on. The counter display is now a **full screen of its own** (full-screen button, a small way back to the app) with the live order status beside the menu. Both screens read the same data (`MenuBoardData`), so a price or "sold out" can never differ. The customer's ordering logic is unchanged. |
| **Type and touch** | Smallest text raised to 12 px in the shared components; header buttons and small buttons are fingertip-sized on touch screens (`pointer: coarse`); the back link is a real button. |
| **Also (accounting, owner's decisions of today)** | HR payroll now reduces net profit everywhere profit is shown; stock-in screens' payments (cash / bank / on credit) are recorded and appear in the double-entry books — see QA_REPORT §15. |

### Measured, before → after (phone; same script)
| Screen | small tap targets | texts under 12 px |
|---|---|---|
| Home | 6 → 1 | 53 → 6 |
| Tables | 5 → 1 | 31 → 6 |
| **Order** | **12 → 1** | **75 → 6** |
| Kitchen (KDS) | 10 → 2 | 19 → 6 |
| Customer display | 5 → 0 | 8 → 0 |
| Stock | 119 → 1 | 46 → 44 |
| Sales history | 20 → 13 | 58 → 6 |
| Online orders | 35 → 28 | 87 → 40 |
| Menu management | 95 → 91 | 55 → 7 |

(On a laptop the small-tap count is not applicable — a mouse — and the texts under 12 px fell from 53 / 31 / 75 / 55 on home / tables / order / menu to 1 / 1 / 1 / 2.)

Real flows (script speed, not human speed — the **tap count** is the figure to read): waiter 10 taps for "new order, three dishes (one with a size), review, seat"; kitchen 3 taps for a whole ticket; cashier 4 taps for "bill, 10 % off, cash received, change shown"; owner 0 taps to see sales, orders, dues, best sellers and what needs a look.

## 4. Competitor benchmark — 3S Softech Limited

Source: a read-only pass over the company's **public website (3ssoftltd.com, 24 pages), terms page, LinkedIn and two third-party articles** on 2026-12-03. Each line says what **their pages state**; their marketing claims are **not independently verified**; "not found" means *not documented on their public site*, not "they do not have it".

**What their site documents:** table management and floor plan (merge / reassign tables, seat-based orders); kitchen display with status colours and prep-station routing; QR / self-order and kiosk; **direct integration with Pathao Food and Shohoz Food** (stated); recipe costing with yield and sub-recipes; multi-branch from one dashboard; accounts module (P&L, VAT, chart of accounts, bank reconciliation, expense tracking — no journal / ledger / trial balance mentioned); mobile apps and **offline operation** (stated); customer-facing display; loyalty; HR; **Mushak 6.3 / NBR VAT reports** (stated); bKash / Nagad. Software only — hardware and servers are the client's (their terms).

**Not found on their public site:** reservations; receipt-printing documentation; Foodpanda / Uber Eats integration; a Bangla user interface (support is "Bengali & English"); public pricing; a demo account or video (the demo button leads to a contact form); genuine product screenshots (the images are stock / composite pictures, so **their UI quality cannot be judged**).

Their own pages contradict each other on several points (live in 24 hours vs 7 business days; founded 2011 vs 2013; "cloud" vs client-supplied server) — treat their marketing numbers (2,500+ businesses, 97 % retention, 99.9 % uptime) as claims.

### Where Zaylotix is ahead (verified in our own product, and not documented by them)
- **A live demo anyone can open** (login in hand) against a contact form.
- **Bengali-first interface** throughout.
- **Reservations**, a **QR menu with sizes, add-ons and per-line kitchen notes**, kitchen steps accept → preparing → ready with a cashier notification.
- **Double-entry books** (chart of accounts, journal, general ledger, trial balance, cash & bank book, cash flow, customer / supplier ledgers) derived from the records, **with a "books vs Reports" profit check that must be zero** — their pages mention a chart of accounts but no journal / ledger / trial balance.
- Cash-drawer shifts with variance, courier cash-on-delivery settlement, ingredient wastage that reduces profit, a one-screen owner home answering sales / orders / dues / best sellers / what needs a look.

### Where they are ahead or claim to be (do not wave these away)
- **Delivery-platform integration** (Pathao Food, Shohoz Food — stated): ours tags an order's platform by hand and imports orders from a CSV.
- **Mushak 6.3 / NBR VAT reports** (stated): ours computes VAT but does not produce the Mushak forms.
- **Bank reconciliation** (stated).
- **Recipe depth** — yield and sub-recipes (stated); ours is ingredient-level recipes with food cost per dish.
- **Native iOS / Android apps and full offline operation** (stated): ours is a web app with an offline queue for bills.
- Industry reach — 28 client logos and "2,500+ businesses" (claims).

### Small improvements that would be big
1. **Keep the demo alive** — a nightly refresh of the demo shop (today / live orders / shift always look current). Needs the server cron and the owner's approval.
2. **Mushak 6.3 sales register export** from existing bills (VAT is already stored per bill).
3. **A "Foodpanda / Pathao" order screen** that turns a pasted / CSV order into a ticket in one step (the CSV import exists; the one-step screen does not).
4. **Real dish photos** in the demo — the menu board is ready for them; the demo has emoji tiles because no photography exists.

## 5. Not done (honest backlog)
- Menu-management screen on a phone (dense; 91 small controls) — needs a mobile-first pass.
- Online orders / sales history lists: 26 px filter chips and 11–12 px pills.
- Reports and Stock pages: remaining small captions.
- Home takes 2.5–4 s with the demo's 9,500 bills (server time) — profile next.
- Sales trend line on the home screen (data exists: Daily Khata).
- Demo freshness (section 2) and photos (section 4).

## 6. Tests run
See QA_REPORT §15 for the numbers: PHP suite, Vitest, the browser scripts above (audit, role flows, customer QR end to end, menu, POS cards, tables) and the production read-only checks.
