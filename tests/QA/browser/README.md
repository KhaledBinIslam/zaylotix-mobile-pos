# Real-browser QA toolkit (Playwright)

**Local only.** `lib.js` refuses any base URL that is not `localhost`/`127.0.0.1`, `setup-empty-shops.php` refuses any database but `zaylotix_qa`, and nothing here is ever pointed at production.

## Setup (once)

```bash
cd tests/QA/browser && npm install                      # playwright; Chrome is used via channel 'chrome'
# a QA database with the Baby Park demo data: see tests/QA/concurrency/run.php header (rebuild.sh in the QA notes)
DB_DATABASE=zaylotix_qa php tests/QA/browser/setup-empty-shops.php   # two EMPTY all-features shops: 01900000099 (bn), 01900000098 (en), password qa1234
npm run build                                            # the server serves public/build
cd public && DB_DATABASE=zaylotix_qa APP_DEBUG=false php -S 127.0.0.1:8765 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
```

(Use `php -S`, not `artisan serve`: it passes the `DB_DATABASE` environment variable through, so the browser talks to the QA database.) On Windows Git Bash prefix commands that take `/app/...` arguments with `MSYS_NO_PATHCONV=1`.

## Scripts

| Script | What it proves | Typical run |
|---|---|---|
| `sweep.js` | every parameterless `/app` page, in a real browser: HTTP status, uncaught JS errors, console errors, **blank screen**, stuck splash, leaked trace, sideways overflow, **recovery card shown**. Modes: `plain` (as sent), `empty` (collections emptied, numbers 0), `null` / `missing` (page data null / absent) | `node sweep.js --phone=01900000099 --mode=missing` · `--width=1024` · `--list=/app/home,/app/stock` · `--from=0 --to=30` · `QA_VERBOSE=1` |
| `failures.js` | what a person sees when a request fails: 502/503 HTML, JSON 500, 419, 429, invalid JSON, empty 200, dropped connection, never answers (66 s) — on an Inertia form (expense) and on POS checkout (raw `fetch`). `QA_SHOTS=dir` saves screenshots | `node failures.js --only=pos` |
| `invalid-ids.js` | every id-taking GET page opened with an id that does not exist → branded 404, never 500/blank | `node invalid-ids.js` |
| `session-and-forms.js` | logged-out access, session expiring on an open form, invalid input shown beside the field with typed data kept | `node session-and-forms.js` |
| `tables.js` | every data table the hub offers (32, including the nine double-entry books tables): opens, every sortable column both ways, every filter, search, paging, CSV + Excel — on MariaDB, as the owner of the demo restaurant | `node tables.js --shots=dir` |
| `restaurant-menu.js`, `restaurant-qr.js`, `ingredient-waste.js` | the restaurant flows end to end in a real browser: menu management and ordering with sizes / add-ons, the customer's QR order reaching the kitchen, writing an ingredient off and seeing it in the tables, the P&L and the Accounts page | `node restaurant-menu.js --slug=<catalog slug>` |
| `khata-cash.js` | the Daily Khata's cash side on **two devices** (phone + laptop): a deposit and an expense written on the laptop reach the phone's khata by themselves (live refresh), the phone's "I took cash out" sheet previews the cash left and the cash card falls at once, the cash equals the cash ledger's, no sideways scroll or console errors. **Writes to the QA database** | `node khata-cash.js --phone=01855425651 --password=123456 --shots=dir` |
| `pos-cards.js` | the colour / size product card of the selling screen at 11 screen widths (320px phone → 1920px desktop): no size table, quantity stepper or **Add** button pushed out of sight sideways, no card spilling out of its grid, no sideways page scroll (the laptop bug of 2026-12-02: Add buttons hidden at 1024-1920px) | `node pos-cards.js --q=LS-10001 --shots=dir` |
| `camera-speed.js` | the camera barcode scanner against a **synthetic camera** (a canvas stream showing a real CODE_128 label): milliseconds from tapping 📷 to the product, for barcodes of several sizes, and whether the gold frame sits exactly over the picture's middle — where the decoder looks (it was 75px lower on a phone). Desktop Chrome has no native `BarcodeDetector`, so this is the slower pure-JavaScript decoder path. Not a real lens: a phone's autofocus and blur are not simulated | `node camera-speed.js --bw=480,520,640` · `--code=ZV5 --bw=160,300` |

Each page takes 4–8 s (the script waits for the network to settle), so a full all-pages run is ~8–10 minutes: use `--from/--to` chunks.

## Reading results

`BOUNDARY-FULL` / `BOUNDARY-BAR` = the page failed to render and the app showed its recovery card/banner instead of a white screen (expected in `null`/`missing` mode, a problem in `plain`/`empty`). `BLANK`, `JSERROR`, `TAB-CRASH`, `LEAK`, `SPLASH-STUCK`, `HTTP 5xx` are failures.
