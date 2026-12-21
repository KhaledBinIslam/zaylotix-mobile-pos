<?php

namespace Database\Seeders;

use App\Models\Feature;
use Illuminate\Database\Seeder;

class FeatureSeeder extends Seeder
{
    public function run(): void
    {
        $features = [
            // billing — how a sale gets handed to the customer
            ['key' => 'memo_whatsapp', 'label_bn' => 'WhatsApp-এ মেমো পাঠানো', 'label_en' => 'Send memo via WhatsApp', 'category' => 'billing', 'description' => 'Manual WhatsApp memo link after checkout.'],
            ['key' => 'memo_print', 'label_bn' => 'POS প্রিন্টারে মেমো প্রিন্ট', 'label_en' => 'Print memo on POS printer', 'category' => 'billing', 'description' => 'Thermal-receipt-formatted printable memo with shop name/logo/price.'],

            // inventory — stock operations beyond plain selling
            ['key' => 'barcode_printing', 'label_bn' => 'বারকোড লেবেল প্রিন্ট', 'label_en' => 'Barcode label printing', 'category' => 'inventory', 'description' => 'Print barcode labels with regular + discount price for barcode printers.'],
            ['key' => 'unit_conversion', 'label_bn' => 'বক্স/স্ট্রিপ থেকে ভেঙে বিক্রি', 'label_en' => 'Sell broken-down pack units', 'category' => 'inventory', 'description' => 'Define pack sizes (box/strip/etc.) that decrement base stock automatically — e.g. sell 2 tablets out of a strip, or single candies out of a box.'],
            ['key' => 'purchases', 'label_bn' => 'ক্রয় ব্যবস্থাপনা', 'label_en' => 'Purchase tracking', 'category' => 'inventory', 'description' => 'Record stock bought from suppliers and its effect on cash/bank balance.'],
            ['key' => 'damages', 'label_bn' => 'ক্ষতি/নষ্ট পণ্য ট্র্যাকিং', 'label_en' => 'Damage write-off tracking', 'category' => 'inventory', 'description' => 'Write off expired/broken stock and record the loss.'],
            ['key' => 'returns', 'label_bn' => 'বিক্রয় ফেরত', 'label_en' => 'Sales returns', 'category' => 'inventory', 'description' => 'Take back sold products from a customer, restock and refund.'],
            ['key' => 'stock_count', 'label_bn' => 'স্টক গণনা মিলানো', 'label_en' => 'Stock count reconciliation', 'category' => 'inventory', 'description' => 'Physically count stock and reconcile it against what the system shows.'],
            ['key' => 'low_stock_alerts', 'label_bn' => 'কম স্টক এলার্ট', 'label_en' => 'Low-stock reorder alerts', 'category' => 'inventory', 'description' => 'Notify the owner when a product\'s stock drops to/below its configured reorder point.'],
            ['key' => 'suppliers', 'label_bn' => 'সাপ্লায়ার ব্যবস্থাপনা', 'label_en' => 'Supplier management', 'category' => 'inventory', 'description' => 'Track named suppliers, their payable balance, and pay it down over time.'],
            ['key' => 'batch_tracking', 'label_bn' => 'ব্যাচ ও মেয়াদ ট্র্যাকিং', 'label_en' => 'Batch & expiry tracking', 'category' => 'inventory', 'description' => 'Track batch number/expiry date per stock-in, sell oldest-expiry stock first (FEFO), and get notified before something expires.'],
            ['key' => 'product_variants', 'label_bn' => 'সাইজ/রং ভ্যারিয়েন্ট', 'label_en' => 'Size/color variants', 'category' => 'inventory', 'description' => 'One product with multiple size/color options, each with its own stock and (optionally) its own price.'],
            ['key' => 'sub_categories', 'label_bn' => 'ক্যাটাগরি → সাব-ক্যাটাগরি', 'label_en' => 'Category → sub-category', 'category' => 'inventory', 'description' => 'Two-level categories: "Shoe" holds Safety Shoe/Gumboot/Formal Shoe…; filters on the parent include every sub-category.'],
            ['key' => 'variant_options', 'label_bn' => 'নিজের নামে ভ্যারিয়েন্ট অপশন + সাইজ সেট', 'label_en' => 'Named variant options + size sets', 'category' => 'inventory', 'description' => 'A product may rename its two variant axes (e.g. Rank × Type) with per-cell prices, and categories carry default size sets (half sizes like 20½ supported).'],
            ['key' => 'brands', 'label_bn' => 'ব্র্যান্ড ট্র্যাকিং', 'label_en' => 'Brand tracking', 'category' => 'inventory', 'description' => 'Brands per product or per variant (one helmet, four brands), brand columns everywhere with "Nil" when missing, brand-wise sales report, merge for duplicates.'],
            ['key' => 'weighted_average_costing', 'label_bn' => 'ভ্যারিয়েন্টে গড়-দর কস্টিং', 'label_en' => 'Weighted-average variant costing', 'category' => 'inventory', 'description' => 'Variant stock-in blends the new cost into a weighted average (like plain products) instead of overwriting — 5 pcs @1600 then 5 @1750 costs the shelf at 1675, not 1750.'],
            ['key' => 'parties', 'label_bn' => 'কর্পোরেট পার্টি ও বাকি খাতা', 'label_en' => 'Corporate parties & dues', 'category' => 'sales', 'description' => 'Companies/persons who buy on credit: party pages with bill-wise due, monthly A4 statements with running balance, PDF download and WhatsApp share, payment void with audit trail.'],
            ['key' => 'source_lines', 'label_bn' => 'একাধিক সাপ্লায়ার/ব্র্যান্ড সোর্স', 'label_en' => 'Multiple supplier/brand sources', 'category' => 'inventory', 'description' => 'One product/variant, several supplier+brand lots — each with its own buying price, selling price, stock and barcode. Stock-in picks or creates a lot; POS resolves a scanned lot barcode directly, or auto-picks/asks when more than one lot has stock.'],
            ['key' => 'label_templates', 'label_bn' => 'লেবেল টেমপ্লেট', 'label_en' => 'Label templates', 'category' => 'inventory', 'description' => 'A per-shop sticker template choice: the classic price+barcode label, or the detailed one (website / barcode / name / brand / size / price) for shops that sell by brand and size.'],
            ['key' => 'opening_stock', 'label_bn' => 'ওপেনিং স্টক গ্রিড', 'label_en' => 'Opening stock grid', 'category' => 'inventory', 'description' => 'A colours-by-sizes grid per product to put in real counts fast: empty cell = unchanged, supplier + cost per save, every cell on the intake ledger, new variants straight from the grid, plus a fill-in-Excel bulk sheet with dry-run preview.'],
            ['key' => 'serial_tracking', 'label_bn' => 'IMEI/সিরিয়াল ট্র্যাকিং', 'label_en' => 'IMEI/serial tracking', 'category' => 'inventory', 'description' => 'Track each unit\'s IMEI/serial and warranty period, and look one up later for after-sales service.'],
            ['key' => 'weight_based_selling', 'label_bn' => 'ওজন/আয়তন হিসেবে বিক্রি (কেজি, গ্রাম, লিটার)', 'label_en' => 'Weight/volume-based selling (kg, gram, litre)', 'category' => 'inventory', 'description' => 'Mark a product as loose-sold — price becomes "per kg"/"per litre" and the POS gets a quick gram/ml weight-entry pad instead of a whole-unit stepper.'],
            ['key' => 'wholesale_pricing', 'label_bn' => 'পাইকারি মূল্য (Wholesale)', 'label_en' => 'Wholesale pricing', 'category' => 'inventory', 'description' => 'Set a separate wholesale price per product and mark a whole checkout as retail or wholesale — POS uses the wholesale rate on every line for that sale.'],
            // requires wholesale_pricing already granted — layered on top,
            // never auto-granted, never replaces the flat wholesale_price a
            // shop may already be using (see docs/FIX_PLAN.md Phase 30)
            ['key' => 'wholesale_tiers', 'label_bn' => 'পাইকারি পরিমাণ-ভিত্তিক মূল্য ও MOQ', 'label_en' => 'Wholesale quantity tiers & MOQ', 'category' => 'inventory', 'description' => 'Set several price breaks by quantity per product (e.g. 10+ units at one rate, 50+ at a lower rate) and a minimum order quantity that POS enforces at wholesale checkout. Requires Wholesale pricing to already be on.'],
            ['key' => 'prescription_records', 'label_bn' => 'প্রেসক্রিপশন রেকর্ড', 'label_en' => 'Prescription records', 'category' => 'inventory', 'description' => 'Flag drug-control products so the cashier is reminded to check a prescription, and record a note about it at checkout.'],
            // opt-in only — electronics/mobile-repair shops turn this on;
            // billing a ticket creates an ordinary Sale (sale_type='service'),
            // so every existing report already counts its revenue/profit
            ['key' => 'service_billing', 'label_bn' => 'সার্ভিস/রিপেয়ার বিলিং', 'label_en' => 'Service/repair billing', 'category' => 'inventory', 'description' => 'Log a repair job (device, customer, technician), add parts/labor as it progresses, and bill it as a normal sale once done.'],
            // opt-in only — a restaurant that wants raw-ingredient/recipe-level
            // cost control turns this on specifically; products.stock keeps
            // working exactly as before either way (see IngredientConsumption)
            ['key' => 'ingredient_tracking', 'label_bn' => 'উপাদান ও রেসিপি ট্র্যাকিং', 'label_en' => 'Ingredient & recipe tracking', 'category' => 'inventory', 'description' => 'Track raw ingredient stock, define a recipe per dish, and automatically consume ingredients when it sells or is prepared.'],
            ['key' => 'restaurant_tables', 'label_bn' => 'টেবিল ও KOT (রেস্টুরেন্ট)', 'label_en' => 'Tables & KOT (restaurant)', 'category' => 'billing', 'description' => 'Table-wise open tab, add items over time, print a kitchen order ticket, and bill the table when the party is done.'],
            ['key' => 'promotions', 'label_bn' => 'অফার/কুপন (BOGO, কম্বো, কুপন কোড)', 'label_en' => 'Promotions/coupons (BOGO, combo, coupon codes)', 'category' => 'billing', 'description' => 'Buy-X-get-Y (or combo) auto-discounts and coupon codes applied at checkout.'],
            ['key' => 'season_campaigns', 'label_bn' => 'সিজন ক্যাম্পেইন কিট', 'label_en' => 'Season campaign kit', 'category' => 'billing', 'description' => 'Bundle an offer + customer segment + WhatsApp message under a named season (Eid, Pohela Boishakh, etc.) and launch it in one place.'],
            ['key' => 'dead_stock_clearance', 'label_bn' => 'ডেড স্টক ক্লিয়ারেন্স', 'label_en' => 'Dead stock clearance', 'category' => 'inventory', 'description' => "Find products that haven't sold in N days and apply a one-click markdown to clear them out."],
            ['key' => 'daily_owner_summary', 'label_bn' => 'দৈনিক মালিক সারাংশ', 'label_en' => 'Daily owner summary', 'category' => 'reports', 'description' => "A nightly notification (and optional WhatsApp-tap link) summarizing today's sales, profit, top/slow products, low stock, and total due."],
            ['key' => 'customer_referrals', 'label_bn' => 'কাস্টমার রেফারেল', 'label_en' => 'Customer referrals', 'category' => 'billing', 'description' => "Record which existing customer referred a new one, and automatically reward the referrer with loyalty points once the new customer's first purchase completes."],
            ['key' => 'digital_catalog', 'label_bn' => 'ডিজিটাল ক্যাটালগ লিঙ্ক', 'label_en' => 'Digital catalog link', 'category' => 'billing', 'description' => 'A public, no-login web page listing whichever products the owner chooses, with prices/stock and a one-tap "WhatsApp-এ অর্ডার" button — shareable on Facebook/WhatsApp status.'],
            ['key' => 'credit_limit', 'label_bn' => 'ক্রেডিট লিমিট', 'label_en' => 'Credit limit', 'category' => 'billing', 'description' => "Set a shop-wide default (and optional per-customer override) ceiling on how much due a customer can carry — checkout is blocked once a new credit sale would push them past it."],
            // Phase 4 item #1 — "শেয়ার্ড ক্যাটালগ" — grant to a MAIN shop only
            // (parent_shop_id null); its branches don't need this flag
            // themselves, they just receive the sync CatalogSync already runs.
            ['key' => 'shared_catalog', 'label_bn' => 'শেয়ার্ড ক্যাটালগ (রিয়েল-টাইম)', 'label_en' => 'Shared catalog (real-time sync)', 'category' => 'inventory', 'description' => "A multi-branch business's product edits on the main shop sync to every branch automatically, the moment they're saved — instead of waiting for the owner to press the manual 'ক্যাটালগ সিঙ্ক করুন' button. Each branch still keeps its own independent stock count."],
            // Phase 4 item #1, part B — "ব্রাঞ্চ ট্রান্সফার accept/reject" —
            // grant to a MAIN shop only, same convention as shared_catalog.
            ['key' => 'transfer_confirmation', 'label_bn' => 'ব্রাঞ্চ ট্রান্সফার কনফার্মেশন', 'label_en' => 'Branch transfer confirmation', 'category' => 'inventory', 'description' => "Makes a branch-to-branch stock transfer (plain or variant products) go into a pending, in-transit state instead of instant — the destination branch must explicitly accept before its stock increases, or reject to return the units to the source. Batch/serial-tracked transfers always stay instant regardless."],
            // Phase 4 item #2 — "real PO/GRN" — a wholly new, parallel
            // system alongside the existing single-line Purchase flow,
            // which keeps working unchanged for a shop that doesn't need this.
            ['key' => 'purchase_orders', 'label_bn' => 'পারচেজ অর্ডার (PO/GRN)', 'label_en' => 'Purchase orders (PO/GRN)', 'category' => 'inventory', 'description' => "Place a multi-line purchase order against a supplier and receive it partially over time — each line tracks how much has arrived so far versus how much was ordered, with proportional stock and supplier-payable updates on every receipt."],
            // Phase 4 item #3 — "ব্রাঞ্চ-জুড়ে প্রোমোশন পুলিং" — grant to a MAIN
            // shop only, same convention as shared_catalog.
            ['key' => 'shared_promotions', 'label_bn' => 'ব্রাঞ্চ-জুড়ে প্রোমোশন', 'label_en' => 'Cross-branch promotions', 'category' => 'billing', 'description' => "A coupon-code promotion created on the main shop syncs to every branch automatically — one chain-wide discount code instead of recreating it per branch. Each branch tracks its own usage count independently. BOGO/combo promotions stay shop-local regardless."],
            // Phase 3 feature 9 — "ধরন-ভিত্তিক সুবিধা" (business-type-specific
            // features): a small, genuinely new capability per vertical, not
            // a re-statement of config/business_types.php's existing
            // provisioning-time category/unit/field defaults.
            ['key' => 'generic_substitute_suggestions', 'label_bn' => 'জেনেরিক বিকল্প সাজেশন', 'label_en' => 'Generic substitute suggestions', 'category' => 'billing', 'description' => "Pharmacy POS: when a searched medicine is out of stock, automatically suggest another in-stock product that shares its generic name."],
            ['key' => 'warranty_expiry_alerts', 'label_bn' => 'ওয়ারেন্টি মেয়াদ এলার্ট', 'label_en' => 'Warranty expiry alerts', 'category' => 'inventory', 'description' => "Mobile/electronics: notify the owner as a sold unit's IMEI warranty approaches expiry (30/7/0-day tiers), so they can reach out for a service/extended-warranty upsell before it's too late."],
            ['key' => 'loyalty_points', 'label_bn' => 'লয়্যালটি পয়েন্ট', 'label_en' => 'Loyalty points', 'category' => 'billing', 'description' => 'Customers earn points on purchases and redeem them for a discount later — the owner sets both rates.'],
            ['key' => 'quotations', 'label_bn' => 'কোটেশন/মূল্য তালিকা', 'label_en' => 'Quotations', 'category' => 'billing', 'description' => 'Give a customer a written price quote before they buy, then convert it straight into a sale when they\'re ready.'],
            // opt-in only — never touches customers.due bookkeeping itself,
            // just lays a schedule/late-fee/overdue-tracking layer on top of
            // a sale's own leftover due (see the create_installment_plans
            // migration's docblock)
            ['key' => 'installment_sales', 'label_bn' => 'কিস্তিতে বিক্রি (Installment)', 'label_en' => 'Installment sales', 'category' => 'billing', 'description' => 'Split a sale\'s remaining due into a dated schedule, track partial payments against it, and apply a late fee automatically once an installment is overdue.'],
            ['key' => 'jewellery', 'label_bn' => 'গয়না (সোনা-রুপা)', 'label_en' => 'Jewellery (gold / silver)', 'category' => 'inventory', 'description' => 'Gold and silver stock by vori / anna / rati, the day\'s rate per vori that reprices every piece, a karat converter and a price / old-gold calculator.'],
            ['key' => 'advance_booking', 'label_bn' => 'অগ্রিম বুকিং', 'label_en' => 'Advance booking', 'category' => 'billing', 'description' => 'Take an advance on an article at the counter, keep the rest as the customer\'s due, and later collect the balance and hand it over from one Bookings page that ends on the invoice.'],
            ['key' => 'quick_hold', 'label_bn' => 'দ্রুত হোল্ড (এক ট্যাপে বিল পাশে রাখা)', 'label_en' => 'Quick hold', 'category' => 'billing', 'description' => 'A Hold button on the POS cart bar and a clearer held-bills list (who, how many pieces), so a cashier can park one customer and serve the next in a tap.'],
            ['key' => 'mobile_drawer', 'label_bn' => 'মোবাইলে সাইড মেনু', 'label_en' => 'Mobile side menu', 'category' => 'general', 'description' => 'A menu button in the phone header that slides every option in from the side, the same list the laptop sidebar shows.'],
            ['key' => 'rentals', 'label_bn' => 'পণ্য ভাড়া ব্যবস্থাপনা', 'label_en' => 'Product rental management', 'category' => 'inventory', 'description' => 'Rent out products (sell-only/rent-only/both), track advance/due, process returns with late fees and damage charges, and see what\'s currently out, overdue, or damaged.'],
            // opt-in only, like hr_payroll — a shop connects its OWN Meta
            // WhatsApp Business account (see WhatsappCredentialController),
            // this just gates whether the bulk-send screen is reachable at all
            ['key' => 'whatsapp_bulk', 'label_bn' => 'বাল্ক WhatsApp মেসেজ', 'label_en' => 'Bulk WhatsApp messaging', 'category' => 'billing', 'description' => 'Connect the shop\'s own WhatsApp Business account and send a message to many customers at once (template or free text).'],

            ['key' => 'whatsapp_api_invoice', 'label_bn' => 'বিল WhatsApp Business নম্বর থেকে', 'label_en' => 'Send memo from WhatsApp Business number', 'category' => 'billing', 'description' => 'The memo\'s WhatsApp button sends from the shop\'s connected WhatsApp Business (Meta Cloud API) number using its approved invoice template, instead of opening WhatsApp on the cashier\'s phone.'],

            // accounts — money the shop is tracking
            ['key' => 'accounts', 'label_bn' => 'হিসাব-নিকাশ', 'label_en' => 'Accounts & balance sheet', 'category' => 'accounts', 'description' => 'Assets, liabilities, capital and net worth in one view.'],
            ['key' => 'expenses', 'label_bn' => 'খরচ ব্যবস্থাপনা', 'label_en' => 'Expense tracking', 'category' => 'accounts', 'description' => 'Record shop expenses (rent, salary, utilities) and their effect on cash/bank balance.'],
            // opt-in per shop (granted to restaurants by default): the derived double-entry books — chart of accounts, journal,
            // general ledger, trial balance, cash & bank book, cash flow, customer/supplier ledgers. A read-only view built from the
            // shop's own records (see App\Support\Ledger); nothing is stored, nothing else changes.
            ['key' => 'accounting_ledger', 'label_bn' => 'অ্যাকাউন্টিং বই (জার্নাল, লেজার, ট্রায়াল ব্যালান্স)', 'label_en' => 'Accounting books (journal, ledger, trial balance)', 'category' => 'accounts', 'description' => 'Chart of accounts, journal entries, general ledger, trial balance, cash & bank book, cash flow and customer / supplier ledgers — derived from the shop\'s own records, read-only.'],
            ['key' => 'partners', 'label_bn' => 'পার্টনার হিসাব', 'label_en' => 'Partner accounts', 'category' => 'accounts', 'description' => 'Multi-owner investment and profit-share tracking within one shop.'],
            // opt-in only — not granted by default to any business type, an
            // admin/owner turns it on specifically for a shop that has staff
            // to run payroll for
            ['key' => 'hr_payroll', 'label_bn' => 'কর্মচারী ও বেতন (HR/Payroll)', 'label_en' => 'HR & Payroll', 'category' => 'accounts', 'description' => 'Employee records, daily attendance, salary advances, and monthly payroll runs.'],

            // tax — NBR-facing calculations
            ['key' => 'vat', 'label_bn' => 'ভ্যাট/ট্যাক্স ব্যবস্থাপনা', 'label_en' => 'VAT & tax management', 'category' => 'tax', 'description' => 'Set the shop\'s VAT mode (none / turnover / full) and apply it to sales.'],

            // reports — looking back at what happened
            ['key' => 'reports', 'label_bn' => 'বিক্রয় রিপোর্ট ও লাভ-ক্ষতি', 'label_en' => 'Sales reports & P&L', 'category' => 'reports', 'description' => 'Daily/weekly/monthly sales, profit, and loss statement.'],
            ['key' => 'export', 'label_bn' => 'ডাটা এক্সপোর্ট', 'label_en' => 'Data export (Excel/CSV)', 'category' => 'reports', 'description' => 'Download sales, stock, due, expense, and P&L data as spreadsheet files.'],
            // Ultimate-tier only, per Khaled's explicit request — distinct
            // from 'export' above (shaped report exports): this is the
            // shop's complete raw dataset, SQL or Excel, generated in the
            // background (see App\Jobs\GenerateShopBackupJob)
            ['key' => 'shop_backup', 'label_bn' => 'নিজস্ব ডেটা ব্যাকআপ (SQL/Excel)', 'label_en' => 'Self-service data backup (SQL/Excel)', 'category' => 'reports', 'description' => "Download a complete copy of everything the shop has recorded, as a SQL file or Excel workbook, generated in the background."],

            // staff — who else can use the shop's account
            ['key' => 'cashier_management', 'label_bn' => 'ক্যাশিয়ার যোগ করার সুবিধা', 'label_en' => 'Add staff accounts', 'category' => 'staff', 'description' => 'Let the shop owner add staff accounts (up to the shop\'s staff_limit — see Shop edit), each with its own owner-chosen access checklist.'],
            ['key' => 'activity_log', 'label_bn' => 'অ্যাক্টিভিটি লগ', 'label_en' => 'Staff activity log', 'category' => 'staff', 'description' => 'An audit trail of who did what — void sales, stock-ins, purchases, payments, staff changes.'],

            // online — selling the same stock through several online shops/pages
            ['key' => 'online_business', 'label_bn' => 'অনলাইন বিজনেস (চ্যানেল, কুরিয়ার, মুনাফা)', 'label_en' => 'Online business (channels, couriers, profit)', 'category' => 'online', 'description' => 'Sell the same stock through several online channels (Facebook, website, Daraz, WhatsApp, catalog), track courier/COD, and see a channel-wise profit breakdown.'],
            // Online Business module, Part 8 (optional, independent of
            // online_business itself) — grant to a MAIN shop only, same
            // convention as shared_catalog/transfer_confirmation. A branch
            // keeps its own fully independent stock unless its main shop
            // turns this on; see docs/FIX_PLAN.md's Phase 38 design note.
            ['key' => 'shared_stock_pool', 'label_bn' => 'শেয়ার্ড স্টক পুল (ব্রাঞ্চ)', 'label_en' => 'Shared stock pool (branches)', 'category' => 'inventory', 'description' => "একটা প্রোডাক্টের স্টক সব ব্রাঞ্চ মিলিয়ে একটাই সংখ্যা হিসেবে থাকবে — এক ব্রাঞ্চে বিক্রি/স্টক-ইন হলে সাথে সাথে সব ব্রাঞ্চে আপডেট হয়ে যাবে। প্রতিটা ব্রাঞ্চের আলাদা স্টক রাখতে চাইলে এই ফিচার বন্ধ রাখুন (ডিফল্ট)।"],
            // docs/ARTICLE_SERIES_PLAN.md — Baby Park/Liberty's shoe-shop
            // article workflow: manufacturer/category reuse, a shared
            // cross-branch serial counter, barcode cost-code encoding, and
            // the one-screen article entry form.
            ['key' => 'article_series', 'label_bn' => 'আর্টিকেল সিরিজ (জুতার দোকান)', 'label_en' => 'Article series (shoe shop)', 'category' => 'inventory', 'description' => 'এক-স্ক্রিন থেকে নতুন আর্টিকেল (ম্যানুফ্যাকচার + ক্যাটাগরি + কস্ট-বারকোড + রং/সাইজ গ্রিড) যোগ করার সুবিধা, শাখাগুলোর মধ্যে শেয়ার করা সিরিয়াল নম্বর সহ।'],
            // New Valance (2026-12-04): a switch for ONE shoe-counter shop. It changes nothing by itself for any other shop — every new screen,
            // rule and style of that account sits behind this key (see QA_REPORT §18). Grant to the main shop AND its branches.
            ['key' => 'shoe_quick', 'label_bn' => 'জুতার কাউন্টার (চিপ-ভিত্তিক দ্রুত এন্ট্রি, বাটন ড্যাশবোর্ড)', 'label_en' => 'Shoe counter (chip entry, button dashboard)', 'category' => 'inventory', 'description' => 'Button-only dashboard, chip-based product entry and restock, sold-amount auto discount, late bill entry, available-stock and sales-summary pages, 3-month old-stock void, maroon theme. One shop only; leave off for everyone else.'],
            // New Balance (2026-12-14): only changes the colours of a shoe_quick shop's light theme; does nothing without shoe_quick
            ['key' => 'shoe_theme_yellow', 'label_bn' => 'জুতার কাউন্টার: হলুদ-সাদা থিম', 'label_en' => 'Shoe counter: light yellow theme', 'category' => 'inventory', 'description' => 'Light theme in light yellow and white instead of white and maroon (screens and PDFs). Only meaningful together with shoe_quick.'],
            ['key' => 'shoe_daily_khata', 'label_bn' => 'জুতার কাউন্টার: হোমে দৈনিক খাতার বোতাম', 'label_en' => 'Shoe counter: Daily Khata button', 'category' => 'inventory', 'description' => 'Puts the Daily Khata on the shoe dashboard and sidebar (needs shoe_quick and reports).'],
            ['key' => 'no_due_sales', 'label_bn' => 'বাকি বিক্রি বন্ধ (বাকির অংশ লুকানো)', 'label_en' => 'No credit sales (due module hidden)', 'category' => 'inventory', 'description' => 'For a shop that never sells on due: the due ledger and every due button disappear, and the server refuses a sale that is not paid in full.'],
            // New Balance (2026-12-16): that shop's own list of changes, one switch per ask, all off for everyone else
            ['key' => 'shoe_theme_orange', 'label_bn' => 'জুতার কাউন্টার: হালকা কমলা থিম', 'label_en' => 'Shoe counter: light orange theme', 'category' => 'inventory', 'description' => 'Light theme in light orange and white (screens and PDFs). Only meaningful together with shoe_quick.'],
            ['key' => 'shoe_clean_pos', 'label_bn' => 'জুতার কাউন্টার: সাদাসিধা স্ক্রিন (স্ক্যানার আইকন)', 'label_en' => 'Shoe counter: clean screens', 'category' => 'inventory', 'description' => 'Scanner icon instead of the camera icon on scan buttons, no how-to hints, no category chips on the selling screen.'],
            ['key' => 'pay_bank_card', 'label_bn' => 'পেমেন্ট: ক্যাশ, ব্যাংক, কার্ড, নগদ', 'label_en' => 'Payment options: cash, bank, card, Nagad', 'category' => 'inventory', 'description' => 'The selling screen and exchange offer Cash, Bank, Card and Nagad (no bKash). Bank and card money goes to the bank balance.'],
            ['key' => 'shoe_free_price', 'label_bn' => 'জুতার কাউন্টার: দামের বেশি বা লসে বিক্রি', 'label_en' => 'Shoe counter: sell above price or at a loss', 'category' => 'inventory', 'description' => 'The cashier may type a sold amount above the price (the bill charges it) as well as below cost.'],
            ['key' => 'khata_sale_profit', 'label_bn' => 'দৈনিক খাতা: নিট লাভ = বিক্রির লাভ', 'label_en' => 'Daily Khata: net profit = sales profit', 'category' => 'inventory', 'description' => 'The Daily Khata shows the profit made on sales as net profit; expense and damage stay in their own column and are not taken off it.'],
            ['key' => 'shoe_label_big', 'label_bn' => 'জুতার কাউন্টার: বড় লেখার বারকোড স্টিকার', 'label_en' => 'Shoe counter: big-text barcode sticker', 'category' => 'inventory', 'description' => 'Barcode sticker without the ZV code; article, size and colour printed as big as the shop name.'],
            ['key' => 'shoe_article_prefix', 'label_bn' => 'জুতার কাউন্টার: আর্টিকেলে L / G / B নিজে বসে', 'label_en' => 'Shoe counter: article letter by category', 'category' => 'inventory', 'description' => 'Picking Ladies, Gents, Baby or Accessories while adding an article fills the name with L-, G-, B- or A- and the next number.'],
            ['key' => 'shoe_strict_search', 'label_bn' => 'জুতার কাউন্টার: শুধু ওই আর্টিকেলই সার্চে আসবে', 'label_en' => 'Shoe counter: strict article search', 'category' => 'inventory', 'description' => 'Searching an article shows that article (or what starts with the typed text). An article that does not exist shows nothing: no typo matches, no suggestions.'],
            ['key' => 'shoe_free_sizes', 'label_bn' => 'জুতার কাউন্টার: নিজের মতো সাইজ বাছাই', 'label_en' => 'Shoe counter: free size picking', 'category' => 'inventory', 'description' => 'Add article shows no ready-made Ladies, Gents or Baby size ranges: every size can be tapped, or a range typed as from and to.'],
            ['key' => 'dolce_theme', 'label_bn' => 'ডলচে ব্র্যান্ড রঙ (লাল ও সাদা)', 'label_en' => 'DOLCE brand colours (red and white)', 'category' => 'billing', 'description' => 'The app\'s accent colour becomes the DOLCE brand red. Colours only: no screen, rule or number changes.'],
            ['key' => 'discount_limit', 'label_bn' => 'স্টাফ অনুযায়ী ছাড়ের সীমা', 'label_en' => 'Per-staff discount limit', 'category' => 'billing', 'description' => 'The owner sets the most each staff login may discount on one bill (a percent). A bill over that limit is refused. The owner is never limited; a staff login with no limit set can give no discount.'],
            ['key' => 'payment_accounts', 'label_bn' => 'পেমেন্ট অ্যাকাউন্ট (শাখা অনুযায়ী টাকা কোথায় জমা)', 'label_en' => 'Payment accounts per branch', 'category' => 'accounts', 'description' => 'Each branch lists its own accounts (cash drawer, bKash numbers, Nagad, bank). A payment records which account it went into, and the owner sees what each account received, adds or takes money, and moves money between accounts. Refunds are not subtracted.'],
            ['key' => 'shoe_staff_sales', 'label_bn' => 'জুতার কাউন্টার: স্টাফ অনুযায়ী বিক্রি', 'label_en' => 'Shoe counter: sales by staff counter', 'category' => 'inventory', 'description' => 'The sales summary splits bills, pairs, money and payment method by the staff login that made the sale (Counter 1, Counter 2).'],
        ];

        foreach ($features as $f) {
            Feature::updateOrCreate(['key' => $f['key']], $f + ['is_active' => true]);
        }
    }
}
