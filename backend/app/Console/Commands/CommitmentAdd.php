<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\Commitment;
use App\Services\Commitments\CommitmentService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class CommitmentAdd extends Command
{
    protected $signature = 'commitments:add
        {name : Nombre del compromiso (p. ej. "Posadas Refrigeración")}
        {amount : Monto de cada cuota (36707.48)}
        {total : Cantidad total de cuotas}
        {--number= : Número de cuota que se cobró en --month (obligatorio)}
        {--month= : Mes de VENCIMIENTO de esa cuota, AAAA-MM (obligatorio)}
        {--currency=ARS}
        {--kind=installment : installment | loan | other}
        {--account= : Nombre de la cuenta o tarjeta}
        {--ref= : Clave única para no duplicar (p. ej. naranja-x:2026-07:posadas)}
        {--note=}';

    protected $description = 'Da de alta un compromiso en cuotas a partir de "la cuota N se cobró en el mes M". Con --ref es idempotente.';

    public function handle(CommitmentService $service): int
    {
        if (! $this->option('number') || ! $this->option('month')) {
            $this->error('Hacen falta --number y --month: qué cuota se cobró en qué mes de vencimiento (así figura en el resumen: "cuota 10/12").');

            return self::FAILURE;
        }

        $accountId = null;
        if ($this->option('account')) {
            $accountId = Account::query()->where('name', $this->option('account'))->value('id');
            if ($accountId === null) {
                $this->error("No existe la cuenta '{$this->option('account')}'.");

                return self::FAILURE;
            }
        }

        if ($ref = $this->option('ref')) {
            if (Commitment::query()->where('external_ref', $ref)->exists()) {
                $this->info("Ya existe un compromiso con ref '{$ref}': no se hizo nada.");

                return self::SUCCESS;
            }
        }

        try {
            $c = $service->create([
                'name' => $this->argument('name'),
                'kind' => $this->option('kind'),
                'currency' => $this->option('currency'),
                'installment_amount' => $this->argument('amount'),
                'total_installments' => $this->argument('total'),
                'installment_number' => $this->option('number'),
                'anchor_month' => $this->option('month'),
                'account_id' => $accountId,
                'external_ref' => $this->option('ref') ?: null,
                'notes' => $this->option('note') ?: null,
            ]);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $plan = $c->plan();
        $this->info("Creado #{$c->id}: {$c->name} · {$plan->startMonth()} → {$plan->endMonth()} · libera desde {$plan->freeFromMonth()}");

        return self::SUCCESS;
    }
}
