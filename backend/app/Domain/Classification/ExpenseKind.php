<?php

namespace App\Domain\Classification;

/**
 * Cómo cuenta un gasto en el presupuesto. Lo decide el usuario; la app solo sugiere.
 *
 * Son CINCO niveles porque "se repite todos los meses" y "se puede recortar" son preguntas distintas: la comida es
 * recurrente pero esencial; Extra food también es recurrente pero es un gusto, lo primero que se saca si hay que ahorrar.
 *
 * "Sin clasificar" NO es un valor: es la ausencia de regla (null), y los reportes lo muestran aparte para que nada
 * se cuele en un total sin que el usuario lo haya decidido.
 */
enum ExpenseKind: string
{
    case Committed = 'committed';           // monto exacto y conocido, no se recorta
    case Essential = 'essential';           // todos los meses, monto variable, se recorta poco
    case Occasional = 'occasional';         // aparece de a ratos, no todos los meses
    case Discretionary = 'discretionary';   // gustos: lo primero que se recorta
    case Excluded = 'excluded';             // no es consumo

    public function label(): string
    {
        return match ($this) {
            self::Committed => 'Comprometido',
            self::Essential => 'Esencial',
            self::Occasional => 'Ocasional',
            self::Discretionary => 'Gustos',
            self::Excluded => 'Excluido',
        };
    }

    /** Qué significa, para recordar siempre qué cargarle a cada nivel. */
    public function description(): string
    {
        return match ($this) {
            self::Committed => 'Gastos con un monto exacto que ya está definido: llega la factura, la cuota o el resumen. No se pueden recortar.',
            self::Essential => 'Lo que necesitás todos los meses para vivir, aunque el monto cambie. Se puede ajustar, pero poco.',
            self::Occasional => 'Cosas que no pasan todos los meses y se juntan de a poco: la casa, un electrodoméstico, materiales.',
            self::Discretionary => 'Gustos y caprichos, aunque los hagas todos los meses. Si un mes hay que ahorrar, es lo primero que se saca.',
            self::Excluded => 'Plata que no es consumo: inversiones y ahorro cargados como gasto.',
        };
    }

    /** @return list<string> */
    public function examples(): array
    {
        return match ($this) {
            self::Committed => ['Luz, internet, monotributo', 'Gimnasio, seguro de la moto', 'Cuotas y resumen de la tarjeta'],
            self::Essential => ['Supermercado, verdulería, carne, pan', 'Farmacia y salud', 'Nafta, transporte, crédito del celu'],
            self::Occasional => ['Materiales y arreglos de la casa', 'Un electrodoméstico que hace falta', 'Educación, trámites, imprevistos'],
            self::Discretionary => ['Extra food: hamburguesa, helado, picada', 'Asado, entretenimiento, cine', 'Ropa, regalos, viajes'],
            self::Excluded => ['Aportes a FCI, Money Market, USDT', 'Transferencias al fondo de emergencia'],
        };
    }

    /** ¿Cuenta como consumo dentro del presupuesto? (todo menos lo excluido) */
    public function isSpending(): bool
    {
        return $this !== self::Excluded;
    }
}
