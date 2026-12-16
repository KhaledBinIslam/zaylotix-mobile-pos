<?php

namespace App\Http\Controllers\App;

use App\Exports\AllReportsExport;
use App\Exports\ArrayExport;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Damage;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SalaryPayment;
use App\Models\SalesReturn;
use App\Models\ServiceTicket;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Support\Reports;
use App\Support\Tenancy;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;

class ExportController extends Controller
{
    private const TITLES = [
        'sales' => 'বিক্রয় হিসাব', 'stock' => 'স্টক তালিকা', 'due' => 'বাকির খাতা',
        'exp' => 'খরচ হিসাব', 'damage' => 'ক্ষতির হিসাব', 'return' => 'ফেরত হিসাব', 'pl' => 'লাভ-ক্ষতি',
        'branch_breakdown' => 'শাখাভিত্তিক হিসাব',
        'stock_movement' => 'স্টক মুভমেন্ট রেজিস্টার',
        'supplier' => 'সাপ্লায়ার তালিকা', 'purchase' => 'ক্রয় হিসাব',
        'customer_ledger' => 'কাস্টমার লেজার', 'supplier_ledger' => 'সাপ্লায়ার লেজার',
        'payroll' => 'বেতন হিসাব', 'service_report' => 'সার্ভিস/ওয়ারেন্টি রিপোর্ট',
    ];

    public function download(Request $request, string $kind)
    {
        [$rows, $name] = match ($kind) {
            'sales' => [$this->salesRows(), 'bikroy-hisab'],
            'stock' => [$this->stockRows(), 'stock-talika'],
            'due' => [$this->dueRows(), 'bakir-khata'],
            'exp' => [$this->expenseRows(), 'khoroch-hisab'],
            'damage' => [$this->damageRows(), 'khoti-hisab'],
            'return' => [$this->returnRows(), 'ferot-hisab'],
            'pl' => [$this->plRows(), 'labh-khoti'],
            'branch_breakdown' => [$this->branchBreakdownRows(), 'shakha-hisab'],
            'stock_movement' => [$this->stockMovementRows($request), 'stock-movement'],
            'supplier' => [$this->supplierRows(), 'supplier-talika'],
            'purchase' => [$this->purchaseRows(), 'kroy-hisab'],
            'customer_ledger' => [$this->customerLedgerRows(), 'customer-ledger'],
            'supplier_ledger' => [$this->supplierLedgerRows(), 'supplier-ledger'],
            'payroll' => [$this->payrollRows(), 'betan-hisab'],
            'service_report' => [$this->serviceReportRows(), 'service-warranty'],
            default => abort(404),
        };

        if ($request->get('format') === 'pdf') {
            return $this->downloadPdf($rows, $name, self::TITLES[$kind], $request);
        }

        $format = $request->get('format', 'xlsx') === 'csv' ? ExcelFormat::CSV : ExcelFormat::XLSX;
        $ext = $format === ExcelFormat::CSV ? 'csv' : 'xlsx';

        return Excel::download(new ArrayExport($rows), "{$name}.{$ext}", $format);
    }

    /** Every report above, combined into one workbook (one sheet each) — requested so nobody has to download each report separately for what they need. Excel only; a single PDF/CSV can't hold multiple sheets. */
    public function downloadAll()
    {
        $sheets = [
            self::TITLES['sales'] => $this->salesRows(),
            self::TITLES['stock'] => $this->stockRows(),
            self::TITLES['due'] => $this->dueRows(),
            self::TITLES['exp'] => $this->expenseRows(),
            self::TITLES['damage'] => $this->damageRows(),
            self::TITLES['return'] => $this->returnRows(),
            self::TITLES['pl'] => $this->plRows(),
        ];

        return Excel::download(new AllReportsExport($sheets), 'sob-report-eksathe.xlsx');
    }

    private function downloadPdf(array $rows, string $name, string $title, ?Request $request = null)
    {
        $shop = Tenancy::shop();

        // embedded as a data URI (never fetched over the network) — dompdf
        // rendering a shop's own uploaded logo must never depend on an
        // outbound HTTP request succeeding at render time
        $logoUrl = null;
        if ($shop?->logo_path && Storage::disk('public')->exists($shop->logo_path)) {
            $mime = Storage::disk('public')->mimeType($shop->logo_path) ?: 'image/png';
            $logoUrl = 'data:'.$mime.';base64,'.base64_encode(Storage::disk('public')->get($shop->logo_path));
        }

        // Owner-customizable top/bottom margin (mm) — some shops print on
        // pre-printed letterhead/pad with its own header/footer space, so a
        // fixed margin never fit everyone. Clamped to a sane range so a bad
        // value can't push content off the page entirely.
        $marginTop = max(0, min(80, (float) ($request?->get('margin_top') ?? 10)));
        $marginBottom = max(0, min(80, (float) ($request?->get('margin_bottom') ?? 10)));

        $pdf = Pdf::loadView('exports.pdf', [
            'rows' => $rows,
            'title' => $title,
            'shopName' => $shop?->name ?? 'Zaylotix POS',
            'logoUrl' => $logoUrl,
            'generatedAt' => now()->format('d M Y, h:i A'),
            'marginTop' => $marginTop,
            'marginBottom' => $marginBottom,
        ])->setPaper('a4', 'portrait');

        return $pdf->download("{$name}.pdf");
    }

    private function salesRows(): array
    {
        $rows = [['Invoice', 'Date', 'Time', 'Customer', 'Payment', 'Total', 'Profit']];
        foreach (Sale::with('customer')->orderByDesc('id')->get() as $s) {
            $rows[] = [$s->invoice_no, $s->date->toDateString(), $s->time, $s->customer?->name, $s->payment_mode, $s->total, $s->profit];
        }

        return $rows;
    }

    /** Business Dashboard's per-branch breakdown, same figures/formulas as Reports::companyBranchBreakdown(), just flattened into export rows for the whole business group. */
    private function branchBreakdownRows(): array
    {
        $shop = Tenancy::shop();
        $shopIds = Tenancy::businessShopIds($shop->id);
        $from = now()->startOfMonth()->toDateString();
        $to = now()->toDateString();

        $rows = [['Branch', 'Sales (this month)', 'Bills', 'Profit', 'Stock Value', 'Expenses (this month)', 'Customer Due', 'Supplier Payable', 'Employees', 'Low Stock', 'Out of Stock']];
        foreach (Reports::companyBranchBreakdown($shopIds, $from, $to) as $b) {
            $rows[] = [
                $b['shop_name'], $b['sales_total'], $b['sales_count'], $b['profit'], $b['stock_value'],
                $b['expenses_total'], $b['customer_due'], $b['supplier_payable'], $b['employee_count'],
                $b['low_stock_count'], $b['out_of_stock_count'],
            ];
        }

        return $rows;
    }

    /** Same unified feed as StockMovementController::index(), flattened for export — identical filters (product/type) so "export what I'm looking at" actually matches the screen. */
    private function stockMovementRows(Request $request): array
    {
        $movements = app(StockMovementController::class)->rowsFor(
            $request->get('product', ''), $request->get('type', 'all')
        );

        $rows = [['Date', 'Type', 'Product', 'Branch', 'Qty In', 'Qty Out', 'Reference', 'Note']];
        foreach ($movements as $m) {
            $rows[] = [$m['date'], $m['type_label'], $m['product_name'], $m['branch'], $m['qty_in'], $m['qty_out'], $m['ref'], $m['note']];
        }

        return $rows;
    }

    private function supplierRows(): array
    {
        $rows = [['Supplier', 'Phone', 'Address', 'Lifetime Purchase', 'Payable Balance']];
        foreach (Supplier::all() as $s) {
            $lifetime = Purchase::where('supplier_id', $s->id)->sum('amount');
            $rows[] = [$s->name, $s->phone, $s->address, round($lifetime, 2), (float) $s->payable];
        }

        return $rows;
    }

    private function purchaseRows(): array
    {
        $rows = [['Memo', 'Date', 'Supplier', 'Product', 'Qty', 'Amount', 'Method', 'Status']];
        foreach (Purchase::with('product:id,name')->orderByDesc('date')->get() as $p) {
            $rows[] = [$p->memo, $p->date->toDateString(), $p->supplier, $p->product?->name, $p->qty, (float) $p->amount, $p->method, $p->status];
        }

        return $rows;
    }

    /**
     * A real date-wise, running-balance ledger per customer — distinct
     * from dueRows()'s plain summary-per-customer row (that one only ever
     * showed a lifetime total, never the individual sales/payments that
     * added up to it).
     */
    private function customerLedgerRows(): array
    {
        $rows = [['Date', 'Customer', 'Type', 'Description', 'Amount', 'Due After']];
        $entries = collect();

        foreach (Sale::with('customer:id,name')->whereNotNull('customer_id')->where('payment_mode', '!=', 'cash')->get() as $s) {
            $entries->push(['date' => $s->date, 'customer' => $s->customer?->name, 'type' => 'বিক্রয়', 'desc' => $s->invoice_no, 'amount' => (float) $s->total, 'due_after' => null]);
        }
        foreach (Payment::with('customer:id,name')->whereNull('voided_at')->get() as $p) {
            $entries->push(['date' => $p->date, 'customer' => $p->customer?->name, 'type' => 'পেমেন্ট', 'desc' => 'Payment', 'amount' => -(float) $p->amount, 'due_after' => (float) $p->due_after]);
        }

        foreach ($entries->sortBy('date') as $e) {
            $rows[] = [$e['date']?->toDateString(), $e['customer'], $e['type'], $e['desc'], $e['amount'], $e['due_after']];
        }

        return $rows;
    }

    /** Same date-wise ledger shape as customerLedgerRows(), for suppliers. */
    private function supplierLedgerRows(): array
    {
        $rows = [['Date', 'Supplier', 'Type', 'Description', 'Amount', 'Payable After']];
        $entries = collect();

        foreach (Purchase::where('method', 'credit')->get() as $p) {
            $entries->push(['date' => $p->date, 'supplier' => $p->supplier, 'type' => 'ক্রয় (বাকি)', 'desc' => $p->memo, 'amount' => (float) $p->amount, 'payable_after' => null]);
        }
        foreach (SupplierPayment::with('supplier:id,name')->get() as $p) {
            $entries->push(['date' => $p->date, 'supplier' => $p->supplier?->name, 'type' => 'পেমেন্ট', 'desc' => 'Payment', 'amount' => -(float) $p->amount, 'payable_after' => (float) $p->payable_after]);
        }

        foreach ($entries->sortBy('date') as $e) {
            $rows[] = [$e['date']?->toDateString(), $e['supplier'], $e['type'], $e['desc'], $e['amount'], $e['payable_after']];
        }

        return $rows;
    }

    private function payrollRows(): array
    {
        $rows = [['Employee', 'Designation', 'Salary Type', 'Basic Salary', 'Month', 'Present Days', 'Absent Days', 'Net Paid', 'Paid Date']];
        foreach (SalaryPayment::with('employee:id,name,designation,salary_type')->orderByDesc('paid_date')->get() as $p) {
            $rows[] = [$p->employee?->name, $p->employee?->designation, $p->employee?->salary_type, (float) $p->basic_salary, $p->month, $p->present_days, $p->absent_days, (float) $p->net_paid, $p->paid_date->toDateString()];
        }

        return $rows;
    }

    private function serviceReportRows(): array
    {
        $rows = [['Device', 'Customer', 'Product', 'Technician', 'Status', 'Warranty Claim', 'Received', 'Delivered']];
        foreach (ServiceTicket::with(['customer:id,name', 'product:id,name'])->orderByDesc('received_at')->get() as $t) {
            $rows[] = [$t->device_label, $t->customer?->name, $t->product?->name, $t->technician_name, $t->status, $t->is_warranty_claim ? 'হ্যাঁ' : 'না', $t->received_at?->toDateString(), $t->delivered_at?->toDateString()];
        }

        return $rows;
    }

    private function stockRows(): array
    {
        $rows = [['Product', 'Category', 'Barcode', 'Cost', 'Price', 'Stock', 'Stock Value']];
        foreach (Product::with('category')->get() as $p) {
            $rows[] = [$p->name, $p->category?->name, $p->barcode, $p->cost, $p->price, $p->stock, $p->cost * $p->stock];
        }

        return $rows;
    }

    private function dueRows(): array
    {
        $rows = [['Customer', 'Phone', 'Total Bought', 'Visits', 'Due']];
        foreach (Customer::get() as $c) {
            $rows[] = [$c->name, $c->phone, $c->total_spent, $c->visits, $c->due];
        }

        return $rows;
    }

    private function expenseRows(): array
    {
        $rows = [['Date', 'Category', 'Note', 'Paid from', 'Amount']];
        foreach (Expense::with('category')->get() as $x) {
            $rows[] = [$x->date->toDateString(), $x->category?->name, $x->memo, $x->method, $x->amount];
        }

        return $rows;
    }

    private function damageRows(): array
    {
        $rows = [['Date', 'Product', 'Qty', 'Reason', 'Loss']];
        foreach (Damage::with('product')->get() as $d) {
            $rows[] = [$d->date->toDateString(), $d->product?->name, $d->qty, $d->reason, $d->loss];
        }

        return $rows;
    }

    private function returnRows(): array
    {
        $rows = [['Date', 'Product', 'Qty', 'Refund', 'Phone']];
        foreach (SalesReturn::with('product')->get() as $r) {
            $rows[] = [$r->date->toDateString(), $r->product?->name, $r->qty, $r->refund, $r->phone];
        }

        return $rows;
    }

    private function plRows(): array
    {
        $stats = Reports::rangeStats('1970-01-01', now()->toDateString());
        if (Reports::saleProfitOnly(null)) {
            return [
                ['Item', 'Amount'],
                ['Gross Sales', $stats['grossSales']],
                ['Returns', $stats['returnsTotal']],
                ['Net Sales', $stats['salesAmt']],
                ['Cost of Goods', $stats['cogs']],
                ['Net Profit', $stats['net']],
                ['VAT', $stats['vat']],
                ['Counted separately, not taken off net profit:', ''],
                ['Expenses (including HR payroll)', $stats['exp']],
                ['  of which HR payroll', $stats['payroll']],
                ['Damage/Wastage', $stats['dmg']],
            ];
        }

        return [
            ['Item', 'Amount'],
            ['Gross Sales', $stats['grossSales']],
            ['Returns', $stats['returnsTotal']],
            ['Net Sales', $stats['salesAmt']],
            ['Cost of Goods', $stats['cogs']],
            ['Gross Profit', $stats['grossProfit']],
            ['Expenses (including HR payroll)', $stats['exp']],
            ['  of which HR payroll', $stats['payroll']],
            ['Damage/Wastage', $stats['dmg']],
            ['VAT', $stats['vat']],
            ['Net Profit', $stats['net']],
        ];
    }
}
