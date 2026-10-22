<?php

namespace App\Services\Fx;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Models\FxRate;
use App\Support\MoneyPresenter;
use InvalidArgumentException;

/**
 * Qué cotización USD→ARS se usa.
 *
 * Regla: la MÁS RECIENTE gana entre la oficial y la que cargaste a mano; a igual fecha gana la manual
 * (la oficial suele ser más alta que lo que paga Prex, por eso casi siempre cargás a mano). Un valor
 * pasado por pedido (override) pisa todo y no se guarda.
 *
 * Se usa la cotización de COMPRA: es lo que te pagan por los dólares que cobrás.
 */
final class FxRateService
{
    private const FORMAT = '/^\d+(\.\d{1,4})?$/';

    public function __construct(private readonly FxRateFetcher $fetcher)
    {
    }

    public function current(?string $override = null): FxQuote
    {
        if ($override !== null) {
            $this->assertRate($override);

            return new FxQuote($override, $override, 'override', date('Y-m-d'));
        }

        $manual = FxRate::query()->where('source', 'manual')->orderByDesc('rate_date')->orderByDesc('id')->first();
        $official = FxRate::query()->where('source', 'official')->orderByDesc('rate_date')->orderByDesc('id')->first();

        $row = match (true) {
            $manual === null => $official,
            $official === null => $manual,
            default => $manual->rate_date >= $official->rate_date ? $manual : $official,
        };
        if ($row === null) {
            throw new FxUnavailableException('No hay cotización cargada. Usá "php artisan fx:refresh" o "php artisan fx:set <valor>".');
        }

        // MySQL devuelve el decimal como string y SQLite como número: se normaliza para que el contrato no dependa del motor.
        return new FxQuote(self::fmt($row->buy), self::fmt($row->sell), $row->source, $row->rate_date->format('Y-m-d'));
    }

    public function setManual(string $rate): FxRate
    {
        $this->assertRate($rate);

        return FxRate::query()->updateOrCreate(['rate_date' => date('Y-m-d'), 'source' => 'manual'], ['buy' => $rate, 'sell' => $rate]);
    }

    public function clearManualToday(): bool
    {
        return FxRate::query()->where('source', 'manual')->where('rate_date', date('Y-m-d'))->delete() > 0;
    }

    public function refreshOfficial(): FxRate
    {
        $q = $this->fetcher->fetch();

        return FxRate::query()->updateOrCreate(['rate_date' => date('Y-m-d'), 'source' => 'official'], ['buy' => $q['buy'], 'sell' => $q['sell']]);
    }

    /** ARS equivalente de un monto en cualquier moneda. USDT se toma 1:1 con USD (simplificación declarada). */
    public function toArs(Money $m, FxQuote $q): Money
    {
        return match ($m->currency) {
            Currency::ARS => $m,
            Currency::USD => MoneyPresenter::convert($m, $q->buy),
            Currency::USDT => MoneyPresenter::convert(new Money((int) round($m->minor / 10 ** (Currency::USDT->scale() - Currency::USD->scale())), Currency::USD), $q->buy),
        };
    }

    private static function fmt(string|int|float $n): string
    {
        return number_format((float) $n, 4, '.', '');
    }

    private function assertRate(string $rate): void
    {
        if (! preg_match(self::FORMAT, $rate) || (float) $rate <= 0) {
            throw new InvalidArgumentException("Cotización inválida '{$rate}' (número positivo con hasta 4 decimales).");
        }
    }
}
