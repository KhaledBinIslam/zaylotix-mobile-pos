<?php

/*
 * Bengali validation messages (stability audit 2026-11-28). Until now there was no lang/ folder at all, so a Bengali-
 * speaking shop owner got "The amount field is required." in the middle of a Bengali screen. Every rule not listed here
 * falls back to the English text, exactly as before — this file only ever improves a message, never removes one.
 * The locale is chosen per request from the user's own language (App\Http\Middleware\SetLocaleFromUser).
 */
return [
    'accepted' => ':attribute গ্রহণ করতে হবে।',
    'after' => ':attribute অবশ্যই :date-এর পরের তারিখ হতে হবে।',
    'after_or_equal' => ':attribute অবশ্যই :date বা তার পরের তারিখ হতে হবে।',
    'alpha_num' => ':attribute-এ শুধু অক্ষর ও সংখ্যা থাকতে পারবে।',
    'array' => ':attribute একটি তালিকা হতে হবে।',
    'before' => ':attribute অবশ্যই :date-এর আগের তারিখ হতে হবে।',
    'before_or_equal' => ':attribute অবশ্যই :date বা তার আগের তারিখ হতে হবে।',
    'between' => [
        'array' => ':attribute-এ :min থেকে :max টির মধ্যে আইটেম থাকতে হবে।',
        'file' => ':attribute অবশ্যই :min থেকে :max কিলোবাইটের মধ্যে হতে হবে।',
        'numeric' => ':attribute অবশ্যই :min থেকে :max-এর মধ্যে হতে হবে।',
        'string' => ':attribute অবশ্যই :min থেকে :max অক্ষরের মধ্যে হতে হবে।',
    ],
    'boolean' => ':attribute হ্যাঁ অথবা না হতে হবে।',
    'confirmed' => ':attribute-এর নিশ্চিতকরণ মিলছে না।',
    'date' => ':attribute সঠিক তারিখ নয়।',
    'date_format' => ':attribute অবশ্যই :format ছকে হতে হবে।',
    'decimal' => ':attribute-এ দশমিকের পর :decimal ঘর থাকতে হবে।',
    'digits' => ':attribute অবশ্যই :digits অঙ্কের হতে হবে।',
    'digits_between' => ':attribute অবশ্যই :min থেকে :max অঙ্কের মধ্যে হতে হবে।',
    'distinct' => ':attribute-এ একই মান দুইবার আছে।',
    'email' => ':attribute সঠিক ইমেইল ঠিকানা নয়।',
    'exists' => 'বাছাই করা :attribute সঠিক নয় (মুছে ফেলা বা অন্য দোকানের হতে পারে)।',
    'file' => ':attribute একটি ফাইল হতে হবে।',
    'filled' => ':attribute ফাঁকা রাখা যাবে না।',
    'gt' => [
        'numeric' => ':attribute অবশ্যই :value-এর চেয়ে বড় হতে হবে।',
        'string' => ':attribute অবশ্যই :value অক্ষরের চেয়ে বেশি হতে হবে।',
    ],
    'gte' => [
        'numeric' => ':attribute অবশ্যই :value বা তার চেয়ে বড় হতে হবে।',
        'string' => ':attribute অবশ্যই :value অক্ষর বা তার চেয়ে বেশি হতে হবে।',
    ],
    'image' => ':attribute একটি ছবি হতে হবে।',
    'in' => 'বাছাই করা :attribute সঠিক নয়।',
    'integer' => ':attribute অবশ্যই পূর্ণ সংখ্যা হতে হবে।',
    'json' => ':attribute সঠিক JSON হতে হবে।',
    'lt' => [
        'numeric' => ':attribute অবশ্যই :value-এর চেয়ে ছোট হতে হবে।',
        'string' => ':attribute অবশ্যই :value অক্ষরের চেয়ে কম হতে হবে।',
    ],
    'lte' => [
        'numeric' => ':attribute অবশ্যই :value বা তার চেয়ে ছোট হতে হবে।',
        'string' => ':attribute অবশ্যই :value অক্ষর বা তার চেয়ে কম হতে হবে।',
    ],
    'max' => [
        'array' => ':attribute-এ :max টির বেশি আইটেম থাকতে পারবে না।',
        'file' => ':attribute :max কিলোবাইটের বেশি হতে পারবে না।',
        'numeric' => ':attribute :max-এর বেশি হতে পারবে না।',
        'string' => ':attribute :max অক্ষরের বেশি হতে পারবে না।',
    ],
    'mimes' => ':attribute অবশ্যই এই ধরনের ফাইল হতে হবে: :values।',
    'mimetypes' => ':attribute অবশ্যই এই ধরনের ফাইল হতে হবে: :values।',
    'min' => [
        'array' => ':attribute-এ কমপক্ষে :min টি আইটেম থাকতে হবে।',
        'file' => ':attribute কমপক্ষে :min কিলোবাইট হতে হবে।',
        'numeric' => ':attribute কমপক্ষে :min হতে হবে।',
        'string' => ':attribute কমপক্ষে :min অক্ষরের হতে হবে।',
    ],
    'min_digits' => ':attribute-এ কমপক্ষে :min অঙ্ক থাকতে হবে।',
    'max_digits' => ':attribute-এ :max অঙ্কের বেশি থাকতে পারবে না।',
    'not_in' => 'বাছাই করা :attribute সঠিক নয়।',
    'numeric' => ':attribute অবশ্যই একটি সংখ্যা হতে হবে।',
    'present' => ':attribute থাকতে হবে।',
    'regex' => ':attribute-এর ধরন সঠিক নয়।',
    'required' => ':attribute দিতে হবে।',
    'required_if' => ':other হলে :attribute দিতে হবে।',
    'required_with' => ':values থাকলে :attribute দিতে হবে।',
    'required_with_all' => ':values থাকলে :attribute দিতে হবে।',
    'required_without' => ':values না থাকলে :attribute দিতে হবে।',
    'required_without_all' => ':values কোনোটিই না থাকলে :attribute দিতে হবে।',
    'same' => ':attribute ও :other মিলতে হবে।',
    'size' => [
        'array' => ':attribute-এ ঠিক :size টি আইটেম থাকতে হবে।',
        'file' => ':attribute অবশ্যই :size কিলোবাইট হতে হবে।',
        'numeric' => ':attribute অবশ্যই :size হতে হবে।',
        'string' => ':attribute অবশ্যই :size অক্ষরের হতে হবে।',
    ],
    'string' => ':attribute অবশ্যই লেখা (টেক্সট) হতে হবে।',
    'unique' => 'এই :attribute আগেই ব্যবহার করা হয়েছে।',
    'uploaded' => ':attribute আপলোড করা যায়নি।',
    'url' => ':attribute সঠিক লিংক নয়।',

    // the field names a shop owner actually sees
    'attributes' => [
        'name' => 'নাম', 'phone' => 'মোবাইল নম্বর', 'email' => 'ইমেইল', 'password' => 'পাসওয়ার্ড', 'address' => 'ঠিকানা',
        'amount' => 'টাকার পরিমাণ', 'qty' => 'পরিমাণ', 'quantity' => 'পরিমাণ', 'price' => 'বিক্রয়মূল্য', 'cost' => 'ক্রয়মূল্য',
        'stock' => 'স্টক', 'discount' => 'ছাড়', 'method' => 'পেমেন্ট মাধ্যম', 'reason' => 'কারণ', 'memo' => 'বিবরণ', 'note' => 'নোট',
        'date' => 'তারিখ', 'from' => 'শুরুর তারিখ', 'to' => 'শেষের তারিখ', 'barcode' => 'বারকোড', 'size' => 'সাইজ', 'color' => 'রং',
        'imeis' => 'IMEI তালিকা', 'imei' => 'IMEI', 'supplier_id' => 'সাপ্লায়ার', 'customer_id' => 'কাস্টমার', 'product_id' => 'পণ্য',
        'product_variant_id' => 'সাইজ/রং', 'sale_id' => 'বিল', 'items' => 'পণ্যের তালিকা', 'payments' => 'পেমেন্ট', 'lines' => 'লাইন',
        'customer_phone' => 'কাস্টমারের মোবাইল নম্বর', 'customer_name' => 'কাস্টমারের নাম', 'client_uuid' => 'অনুরোধের আইডি',
        'expense_category_id' => 'খরচের ধরন', 'new_category_name' => 'নতুন খরচের ধরন', 'settlement_method' => 'নিষ্পত্তির মাধ্যম',
        'counted' => 'গণনা', 'new_stock' => 'নতুন স্টক', 'credit_limit' => 'বাকির সীমা', 'description' => 'বিবরণ',
    ],
];
