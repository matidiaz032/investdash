<?php

namespace App\Services\Statements;

use App\Domain\Statements\ParsedStatement;
use App\Models\Account;
use App\Models\CardStatement;
use App\Models\CardStatementLine;
use Illuminate\Support\Facades\DB;

/**
 * Lee un resumen y lo guarda como PROPUESTA. Idempotente por emisor + fecha de cierre (no por nombre ni hash
 * de archivo: el mismo resumen puede bajarse dos veces con distinto nombre).
 *
 * No guarda el PDF ni su texto. Un resumen con algún control de integridad en rojo se guarda igual, pero
 * marcado (checks_ok = false) y no se confirma solo.
 */
final class StatementImportService
{
    public function __construct(
        private readonly PdfTextExtractor $extractor,
        private readonly StatementParserRegistry $parsers,
    ) {
    }

    /** @throws PdfExtractionException|StatementParseException */
    public function importFile(string $path, ?string $displayName = null): StatementImportResult
    {
        $text = $this->extractor->extract($path);

        // $displayName: al subir un archivo, el nombre temporal del servidor no dice nada; se guarda el original.
        return $this->importText($text, $displayName ?? basename($path), hash_file('sha256', $path));
    }

    /** @throws StatementParseException */
    public function importText(string $text, string $sourceName, string $sha256): StatementImportResult
    {
        $parsed = $this->parsers->parse($text);

        return DB::transaction(function () use ($parsed, $sourceName, $sha256) {
            $existing = CardStatement::query()
                ->where('issuer', $parsed->issuer->value)
                ->where('closing_on', $parsed->closingOn)
                ->first();

            if ($existing !== null) {
                $same = (int) $existing->balance_ars_minor === ($parsed->balanceDue['ARS'] ?? 0)
                    && (int) $existing->balance_usd_minor === ($parsed->balanceDue['USD'] ?? 0);

                return $same
                    ? new StatementImportResult('duplicate', $existing, $parsed, "Ya estaba cargado ({$existing->source_name}): mismo emisor, mismo cierre, mismos saldos.")
                    : new StatementImportResult('conflict', $existing, $parsed, "Ya hay un resumen de {$parsed->issuer->label()} con cierre {$parsed->closingOn} pero con otros saldos: no se pisó. Borrá el viejo si este es el correcto.");
            }

            return new StatementImportResult('created', $this->persist($parsed, $sourceName, $sha256), $parsed, 'Cargado como propuesta: falta confirmarlo.');
        });
    }

    private function persist(ParsedStatement $p, string $sourceName, string $sha256): CardStatement
    {
        $accountName = config("investdash.statements.card_accounts.{$p->issuer->value}");
        $statement = CardStatement::query()->create([
            'issuer' => $p->issuer->value,
            'account_id' => $accountName === null ? null : Account::query()->where('name', $accountName)->value('id'),
            'closing_on' => $p->closingOn,
            'due_on' => $p->dueOn,
            'status' => 'proposed',
            'checks_ok' => $p->checksPass(),
            'balance_ars_minor' => $p->balanceDue['ARS'] ?? 0,
            'balance_usd_minor' => $p->balanceDue['USD'] ?? 0,
            'previous_ars_minor' => $p->previousBalance['ARS'] ?? null,
            'previous_usd_minor' => $p->previousBalance['USD'] ?? null,
            'minimum_ars_minor' => $p->minimumPaymentArs,
            'future_installments' => $p->futureInstallments === [] ? null : $p->futureInstallments,
            'checks' => array_map(fn ($c) => [
                'name' => $c->name, 'currency' => $c->currency, 'expected_minor' => $c->expectedMinor,
                'actual_minor' => $c->actualMinor, 'ok' => $c->ok(),
            ], $p->checks),
            'warnings' => $p->warnings === [] ? null : $p->warnings,
            'file_sha256' => $sha256,
            'source_name' => $sourceName,
            'parsed_at' => now(),
        ]);

        $rows = [];
        foreach ($p->lines as $i => $l) {
            $rows[] = [
                'card_statement_id' => $statement->id,
                'position' => $i,
                'occurred_on' => $l->occurredOn,
                'description' => mb_substr($l->description, 0, 255),
                'kind' => $l->kind->value,
                'currency' => $l->currency->value,
                'amount_minor' => $l->amountMinor,
                'installment_number' => $l->installmentNumber,
                'installment_total' => $l->installmentTotal,
                'reference' => $l->reference,
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            CardStatementLine::query()->insert($chunk);
        }

        return $statement;
    }
}
