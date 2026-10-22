<?php

namespace App\Domain\Commitments;

enum CommitmentKind: string
{
    case Installment = 'installment';   // compra en cuotas (tarjeta, financiación)
    case Loan = 'loan';                 // préstamo que se devuelve en cuotas
    case Other = 'other';
}
