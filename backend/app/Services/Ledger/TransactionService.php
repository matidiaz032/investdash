<?php

namespace App\Services\Ledger;

use App\Domain\Classification\ConceptKey;
use App\Domain\Ledger\TransactionKind;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Models\Account;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\Transaction;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Alta, edición y baja de movimientos desde la app.
 *
 * Reglas que protegen la importación:
 *  - Los movimientos cargados a mano viven en un lote propio ("manual") y se pueden editar y borrar.
 *  - Los importados se pueden EDITAR (categoría, nota, monto, fecha...) pero conservan su fingerprint original:
 *    así reimportar el mismo CSV sigue reconociéndolos como ya cargados y no los duplica.
 *  - Los importados NO se borran: reimportar los traería de vuelta. Si no son consumo se clasifican como excluidos.
 */
final class TransactionService
{
    private const MANUAL_BATCH_DATE = '2000-01-01';

    /**
     * @param  array{account_id: int, category_id?: ?int, occurred_on: string, kind: string, amount: string, currency: string, description: string, note?: ?string, is_pending?: bool}  $d
     */
    public function create(array $d): Transaction
    {
        $currency = $this->currency($d['currency']);
        $kind = TransactionKind::tryFrom((string) $d['kind']) ?? throw new InvalidArgumentException("Tipo inválido '{$d['kind']}' (expense | income).");
        $money = $this->money($d['amount'], $currency);
        $this->assertPast($d['occurred_on']);

        return Transaction::query()->create([
            'import_batch_id' => $this->manualBatch()->id,
            'account_id' => Account::query()->findOrFail($d['account_id'])->id,
            'category_id' => $this->categoryId($d['category_id'] ?? null),
            'occurred_on' => $d['occurred_on'],
            'kind' => $kind,
            'amount_minor' => $money->minor,
            'currency' => $currency->value,
            'description' => $this->description($d['description']),
            'concept_key' => ConceptKey::from($d['description']),
            'note' => $d['note'] ?? null,
            'is_pending' => (bool) ($d['is_pending'] ?? false),
            'is_manual' => true,
            // Identidad propia: no colisiona con ninguna fila importada y nunca se reconcilia contra un CSV.
            'fingerprint' => hash('sha256', 'manual|' . Str::uuid()),
        ]);
    }

    /** @param  array<string, mixed>  $patch  solo los campos a cambiar */
    public function update(Transaction $t, array $patch): Transaction
    {
        $attrs = [];
        if (array_key_exists('account_id', $patch)) {
            $attrs['account_id'] = Account::query()->findOrFail($patch['account_id'])->id;
        }
        if (array_key_exists('category_id', $patch)) {
            $attrs['category_id'] = $this->categoryId($patch['category_id']);
        }
        if (array_key_exists('occurred_on', $patch)) {
            $this->assertPast($patch['occurred_on']);
            $attrs['occurred_on'] = $patch['occurred_on'];
        }
        if (array_key_exists('kind', $patch)) {
            $attrs['kind'] = TransactionKind::tryFrom((string) $patch['kind']) ?? throw new InvalidArgumentException("Tipo inválido '{$patch['kind']}'.");
        }
        if (array_key_exists('amount', $patch) || array_key_exists('currency', $patch)) {
            $currency = array_key_exists('currency', $patch) ? $this->currency($patch['currency']) : Currency::from(trim($t->currency));
            // Al cambiar solo la moneda se conserva el monto escrito; al cambiar el monto se valida con la moneda final.
            $amount = array_key_exists('amount', $patch) ? $patch['amount'] : (new Money($t->amount_minor, Currency::from(trim($t->currency))))->toDecimalString();
            $attrs['amount_minor'] = $this->money($amount, $currency)->minor;
            $attrs['currency'] = $currency->value;
        }
        if (array_key_exists('description', $patch)) {
            $attrs['description'] = $this->description($patch['description']);
            $attrs['concept_key'] = ConceptKey::from($patch['description']);
        }
        foreach (['note', 'is_pending'] as $f) {
            if (array_key_exists($f, $patch)) {
                $attrs[$f] = $patch[$f];
            }
        }

        if ($attrs !== []) {
            if (! $t->is_manual) {
                $attrs['edited_at'] = now();        // el fingerprint NO se toca: ver la doc de la clase
            }
            $t->update($attrs);
        }

        return $t->refresh();
    }

    /** @throws InvalidArgumentException si no es un movimiento cargado a mano */
    public function delete(Transaction $t): void
    {
        if (! $t->is_manual) {
            throw new InvalidArgumentException('Los movimientos importados no se borran (reimportar los traería de vuelta). Si no es consumo, clasificá su concepto como excluido; si está mal, editalo.');
        }
        $t->delete();
    }

    private function manualBatch(): ImportBatch
    {
        return ImportBatch::query()->firstOrCreate(
            ['source' => 'manual', 'exported_on' => self::MANUAL_BATCH_DATE, 'content_sha256' => hash('sha256', 'manual')],
            ['label' => 'Carga manual desde la app', 'rows_total' => 0, 'rows_new' => 0, 'rows_duplicate' => 0, 'rows_transfer' => 0, 'imported_at' => now()],
        );
    }

    private function categoryId(mixed $id): ?int
    {
        return $id === null || $id === '' ? null : Category::query()->findOrFail((int) $id)->id;
    }

    private function currency(string $c): Currency
    {
        return Currency::tryFrom(strtoupper($c)) ?? throw new InvalidArgumentException("Moneda inválida '{$c}'.");
    }

    private function money(string $amount, Currency $currency): Money
    {
        $m = Money::fromDecimalString($amount, $currency);
        if ($m->minor <= 0) {
            throw new InvalidArgumentException('El monto debe ser mayor a cero.');
        }

        return $m;
    }

    private function description(string $d): string
    {
        $d = trim($d);
        if ($d === '' || ConceptKey::from($d) === '') {
            throw new InvalidArgumentException('La descripción no puede estar vacía.');
        }

        return $d;
    }

    private function assertPast(string $date): void
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
            throw new InvalidArgumentException("Fecha inválida '{$date}' (se espera AAAA-MM-DD).");
        }
    }
}
