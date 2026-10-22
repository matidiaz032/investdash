<?php

namespace App\Console\Commands;

use App\Domain\Classification\WalletRole;
use App\Models\Account;
use Illuminate\Console\Command;

class AccountSetRole extends Command
{
    protected $signature = 'accounts:set-role {account : Nombre de la cuenta} {role : fixed | available | other | none}';

    protected $description = 'Define para qué se usa una billetera (fijos, disponible u otro). "none" quita el rol.';

    public function handle(): int
    {
        $account = Account::query()->where('name', $this->argument('account'))->first();
        if ($account === null) {
            $this->error("No existe la cuenta '{$this->argument('account')}'.");

            return self::FAILURE;
        }

        $arg = (string) $this->argument('role');
        $role = $arg === 'none' ? null : WalletRole::tryFrom($arg);
        if ($arg !== 'none' && $role === null) {
            $this->error('role debe ser fixed, available, other o none.');

            return self::FAILURE;
        }

        $account->update(['role' => $role?->value]);
        $this->info("{$account->name} → " . ($role?->value ?? 'sin rol'));

        return self::SUCCESS;
    }
}
