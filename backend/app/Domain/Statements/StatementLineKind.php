<?php

namespace App\Domain\Statements;

enum StatementLineKind: string
{
    case Balance = 'balance';           // saldo anterior
    case Purchase = 'purchase';         // consumo en un pago
    case Installment = 'installment';   // cuota de una compra en cuotas
    case Fee = 'fee';                   // comisión / mantenimiento
    case Tax = 'tax';                   // impuestos y percepciones
    case Interest = 'interest';         // intereses
    case Payment = 'payment';           // pago recibido (resta)
    case Credit = 'credit';             // devolución / bonificación / transferencia entre monedas
    case Other = 'other';
}
