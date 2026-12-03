<?php

namespace App\Support\Tables;

use App\Support\Ledger\Chart;

/** The cash book and the bank book: the general ledger of cash in hand, or of the bank and mobile banking account, as receipts and payments. */
class CashBankBookTable extends GeneralLedgerTable
{
    public function key(): string
    {
        return 'cash-book';
    }

    public function title(): array
    {
        return ['bn' => 'ক্যাশ ও ব্যাংক বই', 'en' => 'Cash & bank book'];
    }

    public function description(): array
    {
        return ['bn' => 'হাতের ক্যাশ বা ব্যাংকে কখন কত ঢুকল, কত বেরোলো, আর ব্যালান্স কত', 'en' => 'When money came into and went out of the cash drawer or the bank, and the balance'];
    }

    public function note(): array
    {
        return $this->derivedNote('ব্যালান্স রেকর্ড-করা ক্যাশ/ব্যাংকের সাথে আজ মেলে।', 'The balance agrees with the recorded cash / bank balance today.');
    }

    public function columns(): array
    {
        return [
            ['key' => 'date', 'bn' => 'তারিখ', 'en' => 'Date', 'type' => 'text'],
            ['key' => 'ref', 'bn' => 'ভাউচার', 'en' => 'Voucher', 'type' => 'text'],
            ['key' => 'memo', 'bn' => 'বিবরণ', 'en' => 'Description', 'type' => 'text'],
            ['key' => 'debit', 'bn' => 'জমা (Receipts)', 'en' => 'Receipts', 'type' => 'money'],
            ['key' => 'credit', 'bn' => 'খরচ (Payments)', 'en' => 'Payments', 'type' => 'money'],
            ['key' => 'balance', 'bn' => 'ব্যালান্স', 'en' => 'Balance', 'type' => 'money'],
        ];
    }

    public function filters(array $shopIds): array
    {
        return [['key' => 'book', 'bn' => 'বই', 'en' => 'Book', 'noAll' => true, 'default' => 'cash', 'options' => [
            ['value' => 'cash', 'bn' => 'ক্যাশ বই', 'en' => 'Cash book'], ['value' => 'bank', 'bn' => 'ব্যাংক / মোবাইল ব্যাংকিং বই', 'en' => 'Bank book'],
        ]]];
    }

    protected function account(array $params): string
    {
        return ($params['filters']['book'] ?? 'cash') === 'bank' ? Chart::BANK : Chart::CASH;
    }
}
