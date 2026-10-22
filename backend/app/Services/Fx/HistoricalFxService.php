<?php

namespace App\Services\Fx;

use App\Domain\Budge\FxConversion as Conversion;
use App\Domain\Calendar\Month;
use App\Models\FxConversion;
use Illuminate\Support\Carbon;

/**
 * "¿A cuánto estaba el dólar en esa fecha?" según lo que de verdad se convirtió (conversiones de Budge),
 * no según la cotización de hoy.
 *
 * Se usan las ventas de dólares (sell_usd: es lo que te pagaron por tus USD). Si no hay ninguna cerca
 * se devuelve null y el que llama decide el respaldo; nunca se inventa un número.
 */
final class HistoricalFxService
{
    /** Conversión de venta más cercana a la fecha, hasta $maxGapDays de distancia (a igual distancia, la anterior). */
    public function rateNear(string $date, int $maxGapDays = 45): ?HistoricalRate
    {
        $before = FxConversion::query()->where('direction', Conversion::SELL_USD)->where('occurred_on', '<=', $date)->orderByDesc('occurred_on')->orderByDesc('id')->first();
        $after = FxConversion::query()->where('direction', Conversion::SELL_USD)->where('occurred_on', '>', $date)->orderBy('occurred_on')->orderBy('id')->first();

        $gap = fn (?FxConversion $c) => $c === null ? null : abs((int) Carbon::parse($date)->diffInDays($c->occurred_on, true));
        $gb = $gap($before);
        $ga = $gap($after);

        $pick = match (true) {
            $gb === null && $ga === null => null,
            $ga === null => $before,
            $gb === null => $after,
            default => $gb <= $ga ? $before : $after,
        };
        if ($pick === null || $gap($pick) > $maxGapDays) {
            return null;
        }

        return new HistoricalRate($pick->rate, $pick->occurred_on->format('Y-m-d'), $gap($pick), 1);
    }

    /**
     * Cotización típica de un mes: promedio de las ventas de ese mes ponderado por los dólares vendidos.
     * Si ese mes no vendió dólares, cae a la conversión más cercana a mitad de mes.
     */
    public function rateForMonth(string $month, int $maxGapDays = 45): ?HistoricalRate
    {
        Month::assertValid($month);
        $rows = FxConversion::query()->where('direction', Conversion::SELL_USD)
            ->whereBetween('occurred_on', ["{$month}-01", date('Y-m-t', strtotime("{$month}-01"))])->get();

        if ($rows->isEmpty()) {
            return $this->rateNear("{$month}-15", $maxGapDays);
        }

        $weights = $rows->map(fn ($r) => $r->from_minor / (10 ** ($r->from_currency === 'USDT' ? 6 : 2)));
        $avg = $rows->map(fn ($r, $i) => (float) $r->rate * $weights[$i])->sum() / $weights->sum();

        return new HistoricalRate(number_format($avg, 4, '.', ''), $month, 0, $rows->count());
    }
}
