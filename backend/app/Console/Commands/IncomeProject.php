<?php

namespace App\Console\Commands;

use App\Domain\Calendar\CalendarCoverage;
use App\Services\Income\IncomeCalculator;
use App\Services\Income\IncomeParams;
use App\Support\MoneyPresenter;
use Illuminate\Console\Command;

class IncomeProject extends Command
{
    protected $signature = 'income:project {--from= : Primer mes trabajado AAAA-MM (por defecto, el actual)} {--months=12} {--usd-ars= : Cotización manual para mostrar el equivalente en pesos}';

    protected $description = 'Proyecta el ingreso bruto de Kunn por mes (días hábiles de España/Madrid) y marca el escenario conservador.';

    public function handle(IncomeCalculator $calculator, IncomeParams $params): int
    {
        $rate = $this->option('usd-ars') ?: null;
        $s = $calculator->conservative($this->option('from') ?: date('Y-m'), (int) $this->option('months'), $params);

        $rows = [];
        foreach ($s->estimates as $e) {
            $isMin = $s->minimum !== null && $e->workMonth === $s->minimum->workMonth;
            $rows[] = [
                $e->workMonth . ($isMin ? '  ◀ conservador' : ''),
                $e->workingDays,
                'USD ' . $e->gross->toDecimalString(),
                $rate === null ? '—' : 'ARS ' . number_format((int) round(MoneyPresenter::convert($e->gross, $rate)->minor / 100), 0, ',', '.'),
                $e->paidMonth,
                $e->coverage === CalendarCoverage::Provisional ? 'provisional' : 'oficial',
            ];
        }
        $this->table(['Mes trabajado', 'Días hábiles', 'Bruto', 'En pesos', 'Se cobra en', 'Feriados'], $rows);

        if ($s->skippedMonths !== []) {
            $this->warn('Sin calendario de feriados cargado (no se estiman): ' . implode(', ', $s->skippedMonths));
        }
        if ($s->hasProvisional) {
            $this->warn('Algún mes depende de feriados locales todavía no oficiales (provisional).');
        }

        return self::SUCCESS;
    }
}
