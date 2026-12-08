<?php

namespace App\Modules\Accounting\Enums;

/** accounts.type (database section 4). A parent and its children share one type (V-02). */
enum AccountType: string
{
    case Asset = 'asset';
    case Liability = 'liability';
    case Equity = 'equity';
    case Revenue = 'revenue';
    case Expense = 'expense';
}
