<?php

namespace App\Services\Statements;

use App\Domain\Classification\ConceptKey;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Models\CardStatement;
use App\Models\CardStatementLine;
use App\Models\Commitment;
use App\Services\Commitments\CommitmentService;
use Illuminate\Support\Facades\DB;

/**
 * Convierte las cuotas de un resumen confirmado en compromisos (fase 4). Idempotente.
 *
 * La identidad de un plan NO es el resumen (la misma compra aparece en 12 resúmenes seguidos) sino la compra:
 * emisor + fecha de compra + comprobante/cupón + cantidad de cuotas. Esa es la external_ref. Así el segundo
 * resumen que trae el mismo plan lo reconoce en vez de duplicarlo.
 *
 * Adopción: si ya existe un compromiso cargado a mano con la misma moneda, monto, cantidad de cuotas y nombre,
 * se lo reconoce como el mismo plan (y se le asigna la ref canónica) en lugar de crear uno repetido.
 */
final class CommitmentsFromStatements
{
    public function __construct(private readonly CommitmentService $commitments)
    {
    }

    /** @return array{created: int, existing: int, adopted: int, warnings: list<string>} */
    public function sync(CardStatement $statement): array
    {
        $result = ['created' => 0, 'existing' => 0, 'adopted' => 0, 'warnings' => []];

        DB::transaction(function () use ($statement, &$result) {
            foreach ($statement->lines()->whereNotNull('installment_total')->where('installment_total', '>', 1)->get() as $line) {
                /** @var CardStatementLine $line */
                $ref = $this->ref($statement, $line);
                $dueMonth = $statement->due_on->format('Y-m');

                $existing = Commitment::query()->where('external_ref', $ref)->first();
                if ($existing === null && ($adopt = $this->adoptable($line)) !== null) {
                    $adopt->update(['external_ref' => $ref]);
                    $existing = $adopt;
                    $result['adopted']++;
                }

                if ($existing !== null) {
                    $result['existing']++;
                    $result['warnings'] = array_merge($result['warnings'], $this->consistency($existing, $line, $dueMonth, $statement));

                    continue;
                }

                $this->commitments->create([
                    'name' => $line->description,
                    'kind' => 'installment',
                    'currency' => trim($line->currency),
                    'installment_amount' => (new Money($line->amount_minor, Currency::from(trim($line->currency))))->toDecimalString(),
                    'total_installments' => $line->installment_total,
                    'installment_number' => $line->installment_number,
                    'anchor_month' => $dueMonth,
                    'account_id' => $statement->account_id,
                    'external_ref' => $ref,
                    'notes' => "Resumen {$statement->issuer->label()} con cierre {$statement->closing_on->format('d/m/Y')} (vence {$statement->due_on->format('d/m/Y')})",
                ]);
                $result['created']++;
            }
        });

        return $result;
    }

    private function ref(CardStatement $statement, CardStatementLine $line): string
    {
        $purchase = $line->occurred_on?->toDateString() ?? '-';
        $id = $line->reference ?: ConceptKey::from($line->description);

        return "stmt:{$statement->issuer->value}:{$purchase}:{$id}:{$line->installment_total}";
    }

    /** Un compromiso cargado a mano que es este mismo plan (y todavía no tiene la ref canónica). */
    private function adoptable(CardStatementLine $line): ?Commitment
    {
        return Commitment::query()
            ->where('currency', trim($line->currency))
            ->where('installment_minor', $line->amount_minor)
            ->where('total_installments', $line->installment_total)
            ->where(fn ($q) => $q->whereNull('external_ref')->orWhere('external_ref', 'not like', 'stmt:%'))
            ->get()
            ->first(fn (Commitment $c) => ConceptKey::from($c->name) === ConceptKey::from($line->description));
    }

    /** @return list<string> advertencias si este resumen no cierra con lo que ya sabíamos del plan */
    private function consistency(Commitment $c, CardStatementLine $line, string $dueMonth, CardStatement $statement): array
    {
        $warnings = [];
        $expected = $c->plan()->numberAt($dueMonth);
        if ($expected !== null && $expected !== (int) $line->installment_number) {
            $warnings[] = "{$c->name}: el resumen {$statement->issuer->label()} {$statement->closing_on->format('d/m/Y')} dice cuota {$line->installment_number}/{$line->installment_total} pero el compromiso #{$c->id} esperaba la {$expected}.";
        }
        if ((int) $c->installment_minor !== (int) $line->amount_minor) {
            $warnings[] = "{$c->name}: la cuota del resumen ({$line->amount_minor}) difiere de la cargada ({$c->installment_minor}).";
        }

        return $warnings;
    }
}
