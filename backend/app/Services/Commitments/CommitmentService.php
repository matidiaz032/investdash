<?php

namespace App\Services\Commitments;

use App\Domain\Commitments\CommitmentKind;
use App\Domain\Commitments\InstallmentPlan;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Models\Commitment;
use InvalidArgumentException;

/**
 * Alta y modificación de compromisos. Antes de guardar, SIEMPRE arma el InstallmentPlan: si los datos
 * no cierran entre sí (cuota 13 de 12, cancelar antes de una cuota ya cobrada...) el dominio lo
 * rechaza y no se persiste nada. La validación "campo por campo" la hace el FormRequest; esta es la
 * validación "entre campos", que vive en el dominio para que valga también desde la consola.
 */
final class CommitmentService
{
    private const REQUIRED_ON_CREATE = ['name', 'kind', 'currency', 'installment_amount', 'total_installments', 'installment_number', 'anchor_month'];

    /**
     * @param  array<string, mixed>  $data  name, kind, currency, installment_amount ("36707.48"), total_installments,
     *                                      installment_number (qué cuota se cobró en anchor_month), anchor_month,
     *                                      [account_id, cancelled_from, notes, external_ref]
     */
    public function create(array $data): Commitment
    {
        foreach (self::REQUIRED_ON_CREATE as $field) {
            if (! array_key_exists($field, $data)) {
                throw new InvalidArgumentException("Falta el campo '{$field}'.");
            }
        }

        $attrs = $this->attributes($data, $this->currency((string) $data['currency']));
        $this->assertCoherent($attrs);

        return Commitment::query()->create($attrs);
    }

    /** @param  array<string, mixed>  $data  solo los campos a cambiar; null en un campo opcional lo borra */
    public function update(Commitment $commitment, array $data): Commitment
    {
        $currency = array_key_exists('currency', $data) ? $this->currency((string) $data['currency']) : $commitment->currencyEnum();
        $attrs = $this->attributes($data, $currency);

        $this->assertCoherent(array_merge($commitment->getAttributes(), $attrs));   // se valida el resultado FINAL, no el pedazo
        $commitment->update($attrs);

        return $commitment->refresh();
    }

    /**
     * Convierte lo recibido a columnas. Solo incluye lo que vino: así sirve igual para altas y modificaciones parciales.
     *
     * @return array<string, mixed>
     */
    private function attributes(array $data, Currency $currency): array
    {
        $attrs = [];

        if (array_key_exists('name', $data)) {
            $name = trim((string) $data['name']);
            if ($name === '') {
                throw new InvalidArgumentException('El nombre no puede estar vacío.');
            }
            $attrs['name'] = $name;
        }
        if (array_key_exists('kind', $data)) {
            $kind = CommitmentKind::tryFrom((string) $data['kind']) ?? throw new InvalidArgumentException("Tipo '{$data['kind']}' desconocido.");
            $attrs['kind'] = $kind->value;
        }
        if (array_key_exists('currency', $data)) {
            $attrs['currency'] = $currency->value;
        }
        if (array_key_exists('installment_amount', $data)) {
            $attrs['installment_minor'] = Money::fromDecimalString((string) $data['installment_amount'], $currency)->minor;
        }
        foreach (['total_installments' => 'total_installments', 'installment_number' => 'anchor_number'] as $in => $col) {
            if (array_key_exists($in, $data)) {
                $attrs[$col] = (int) $data[$in];
            }
        }
        foreach (['anchor_month', 'cancelled_from', 'notes', 'external_ref'] as $f) {
            if (array_key_exists($f, $data)) {
                $v = $data[$f] === null ? null : trim((string) $data[$f]);
                $attrs[$f] = $v === '' ? null : $v;
            }
        }
        if (array_key_exists('account_id', $data)) {
            $attrs['account_id'] = $data['account_id'] === null ? null : (int) $data['account_id'];
        }

        return $attrs;
    }

    private function currency(string $value): Currency
    {
        $c = Currency::tryFrom(strtoupper(trim($value)));
        if ($c === null || $c === Currency::USDT) {
            throw new InvalidArgumentException("Moneda '{$value}' no soportada (ARS o USD).");
        }

        return $c;
    }

    /** @param  array<string, mixed>  $a  atributos completos */
    private function assertCoherent(array $a): void
    {
        // Si el constructor no lanza, el plan es coherente.
        new InstallmentPlan(
            new Money((int) $a['installment_minor'], Currency::from(trim((string) $a['currency']))),
            (int) $a['total_installments'],
            (int) $a['anchor_number'],
            (string) $a['anchor_month'],
            $a['cancelled_from'] ?? null,
        );
    }
}
