<?php

namespace App\Console\Commands;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Domain\Savings\SavingsEntryType;
use App\Services\Savings\SavingsService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class SavingsAdd extends Command
{
    protected $signature = 'savings:add
        {type : contribution | withdrawal | valuation}
        {amount : Monto en ARS (en valuation: cuánto vale TODO el balde hoy)}
        {--date= : AAAA-MM-DD (por defecto, hoy)}
        {--note= : Nota}';

    protected $description = 'Registra un aporte, un retiro o una tasación del ahorro de mayor riesgo.';

    public function handle(SavingsService $savings): int
    {
        $type = SavingsEntryType::tryFrom((string) $this->argument('type'));
        if ($type === null) {
            $this->error('type debe ser contribution, withdrawal o valuation.');

            return self::FAILURE;
        }

        try {
            $r = $savings->add(
                $type, $this->option('date') ?: date('Y-m-d'),
                Money::fromDecimalString((string) $this->argument('amount'), Currency::ARS)->minor, $this->option('note') ?: null,
            );
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Registrado ({$type->value}) #{$r['entry']->id}.");
        foreach ($r['warnings'] as $w) {
            $this->warn($w);
        }

        return self::SUCCESS;
    }
}
