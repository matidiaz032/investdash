<?php

namespace App\Domain\Classification;

/** Para qué se usa una billetera en el esquema de presupuesto. */
enum WalletRole: string
{
    case Fixed = 'fixed';           // donde vive el dinero de los gastos fijos (Brubank)
    case Available = 'available';   // donde vive el disponible para gastos libres
    case Other = 'other';           // inversión, efectivo, tarjetas, cobros...
}
