<?php

namespace App\Domain\Savings;

enum SavingsEntryType: string
{
    case Contribution = 'contribution';   // plata que entra al balde
    case Withdrawal = 'withdrawal';       // plata que sale del balde
    case Valuation = 'valuation';         // cuánto vale TODO el balde ese día (lo cargás vos)
}
