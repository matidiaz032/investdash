<?php

namespace Database\Seeders;

use App\Domain\Classification\WalletRole;
use App\Models\Account;
use Illuminate\Database\Seeder;

/**
 * Asigna el rol de cada billetera según el esquema definido por el usuario:
 *  - Brubank = gastos fijos.
 *  - El disponible para gastos libres va a otra billetera: Mercado Pago, Prex o Naranja X
 *    y, en menor medida, Modo, Personal Pay, Macro o Galicia.
 *
 * Solo completa las cuentas que TODAVÍA no tienen rol: si el usuario ya eligió uno, no se pisa.
 * Es idempotente.
 */
class WalletRoleSeeder extends Seeder
{
    public const ROLES = [
        'Brubank' => WalletRole::Fixed,
        'Mercado Pago' => WalletRole::Available,
        'Prex' => WalletRole::Available,
        'Naranja X' => WalletRole::Available,
        'Modo' => WalletRole::Available,
        'Personal Pay' => WalletRole::Available,
        'Macro' => WalletRole::Available,
        'Banco Galicia pesos' => WalletRole::Available,
    ];

    public function run(): void
    {
        foreach (self::ROLES as $name => $role) {
            Account::query()->where('name', $name)->whereNull('role')->update(['role' => $role->value]);
        }
    }
}
