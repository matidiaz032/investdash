<?php

namespace App\Domain\Ledger;

enum TransactionKind: string
{
    case Expense = 'expense';
    case Income = 'income';
}
