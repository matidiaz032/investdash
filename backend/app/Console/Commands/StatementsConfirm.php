<?php

namespace App\Console\Commands;

use App\Models\CardStatement;
use App\Services\Statements\StatementConfirmationService;
use Illuminate\Console\Command;
use RuntimeException;

class StatementsConfirm extends Command
{
    protected $signature = 'statements:confirm
        {id? : ID del resumen}
        {--all-clean : Confirma todos los propuestos que pasan TODOS los controles}
        {--force : Confirma aunque algún control esté en rojo (a propósito)}';

    protected $description = 'Confirma resúmenes: los enlaza con sus pagos y consumos del ledger y convierte sus cuotas en compromisos.';

    public function handle(StatementConfirmationService $confirm): int
    {
        if ($this->option('all-clean')) {
            $targets = CardStatement::query()->where('status', 'proposed')->where('checks_ok', true)->orderBy('due_on')->get();
        } elseif ($this->argument('id')) {
            $one = CardStatement::query()->find($this->argument('id'));
            if ($one === null) {
                $this->error('No existe ese resumen.');

                return self::FAILURE;
            }
            $targets = collect([$one]);
        } else {
            $this->error('Indicá un id o --all-clean.');

            return self::FAILURE;
        }

        $rows = [];
        $warnings = [];
        foreach ($targets as $s) {
            try {
                $r = $confirm->confirm($s, (bool) $this->option('force'));
            } catch (RuntimeException $e) {
                $this->error("#{$s->id}: " . $e->getMessage());

                return self::FAILURE;
            }
            $rows[] = [
                $s->id, $s->issuer->label(), $s->due_on->format('d/m/Y'),
                implode(', ', array_map(fn ($p) => "{$p['currency']} {$p['status']}", $r['payments'])) ?: '—',
                $r['linked_lines']['purchases'] . ' consumos · ' . $r['linked_lines']['payments'] . ' pagos', $r['commitments']['created'], $r['commitments']['existing'],
            ];
            $warnings = array_merge($warnings, $r['commitments']['warnings']);
        }

        $this->table(['ID', 'Emisor', 'Vence', 'Pago (ledger)', 'Enlaces con el ledger', 'Compromisos nuevos', 'Ya existían'], $rows);
        foreach (array_unique($warnings) as $w) {
            $this->warn($w);
        }

        return self::SUCCESS;
    }
}
