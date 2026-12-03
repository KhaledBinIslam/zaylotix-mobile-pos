<?php

namespace App\Support\Tables;

/** Every data table the app offers. Add a definition class here and it gets the hub entry, the screen, search, filters, paging and export. */
final class TableRegistry
{
    /** @return array<string,TableDefinition> */
    public static function all(): array
    {
        static $all = null;

        return $all ??= collect([
            new SalesTable, new OnlineOrdersTable, new RidersTable, new RiderLedgerTable,
            new MenuTable, new IngredientsTable, new RecipesTable, new KitchenOrdersTable,
            new PurchasesTable, new ExpensesTable, new EmployeesTable,
            new ProfitLossTable, new BalanceSheetTable, new DailySalesTable, new MonthlySalesTable, new ExpenseSummaryTable, new FoodCostTable,
            new ReceivablesTable, new PayablesTable, new SupplierPaymentsTable, new CashClosingTable, new CashLedgerTable, new IngredientWasteTable,
            new ChartOfAccountsTable, new JournalEntriesTable, new GeneralLedgerTable, new TrialBalanceTable, new CashBankBookTable, new CashFlowTable,
            new CustomerLedgerTable, new SupplierLedgerTable, new BooksCheckTable,
        ])->keyBy(fn (TableDefinition $d) => $d->key())->all();
    }

    public static function find(string $key): ?TableDefinition
    {
        return self::all()[$key] ?? null;
    }
}
