<?php

namespace App\Domain\Budge;

use App\Domain\Money\Currency;
use App\Domain\Money\Money;

/**
 * Saca de un export de Budge las conversiones entre monedas (USD ↔ ARS). Función pura.
 *
 * En Budge una transferencia son dos filas "Transfer to <destino> (Out|In)", una en cada cuenta. Cuando las
 * monedas difieren, los dos montos dan la cotización realmente aplicada. Para encontrar el par:
 *  1. por (fecha, destino) se juntan las patas;
 *  2. las patas de igual moneda e igual monto se cancelan entre sí (transferencias normales);
 *  3. si sobra EXACTAMENTE una salida y una entrada de monedas distintas, es una conversión.
 * Si sobra algo ambiguo (dos conversiones el mismo día al mismo destino, un monto mal tipeado) NO se adivina:
 * se informa en `warnings` y se omite.
 *
 * Un número fuera de rango (cotización implausible) también se omite con aviso: es casi seguro un error de carga.
 */
final class ConversionExtractor
{
    private const PATTERN = '/^Transfer to (.+) \((In|Out)\)$/iu';
    public const MIN_RATE = 100.0;
    public const MAX_RATE = 100000.0;

    /** @return array{conversions: list<FxConversion>, warnings: list<string>} */
    public function extract(BudgeExport $export): array
    {
        /** @var array<string, array{in: list<BudgeRow>, out: list<BudgeRow>}> $groups */
        $groups = [];
        foreach ($export->rows as $row) {
            if (mb_strtolower($row->category) !== 'transfer' || ! preg_match(self::PATTERN, $row->payment, $m)) {
                continue;
            }
            $groups[$row->date . '|' . mb_strtolower($m[1])][strtolower($m[2])][] = $row;
        }

        $conversions = [];
        $warnings = [];
        foreach ($groups as $key => $g) {
            $in = $g['in'] ?? [];
            $out = $g['out'] ?? [];

            // 2. Cancelar pares de igual moneda y monto.
            foreach ($out as $i => $o) {
                foreach ($in as $j => $n) {
                    if ($n->amount->currency === $o->amount->currency && $n->amount->minor === -$o->amount->minor) {
                        unset($out[$i], $in[$j]);

                        continue 2;
                    }
                }
            }
            $in = array_values($in);
            $out = array_values($out);
            if ($in === [] && $out === []) {
                continue;
            }

            [$date] = explode('|', $key);
            if (count($in) === 1 && count($out) === 1 && $in[0]->amount->currency !== $out[0]->amount->currency) {
                $c = new FxConversion($date, $out[0]->account, $in[0]->account, new Money(abs($out[0]->amount->minor), $out[0]->amount->currency), new Money(abs($in[0]->amount->minor), $in[0]->amount->currency));
                $isArsPair = ($c->from->currency === Currency::ARS) !== ($c->to->currency === Currency::ARS);
                $rate = (float) $c->rate();
                if ($isArsPair && $rate >= self::MIN_RATE && $rate <= self::MAX_RATE) {
                    $conversions[] = $c;
                } else {
                    $warnings[] = "Conversión omitida ({$key}): cotización implícita {$c->rate()} fuera de rango o monedas no ARS/USD.";
                }

                continue;
            }

            // Restos de una sola moneda (monto mal tipeado, patas que no coinciden) no son conversiones: ya los
            // reporta el clasificador del ledger, acá no se repite el aviso.
            $currencies = array_unique(array_map(fn ($r) => $r->amount->currency->value, array_merge($in, $out)));
            if (count($currencies) === 1) {
                continue;
            }

            $warnings[] = "Transferencia sin emparejar de forma segura ({$key}): " . count($in) . ' entrada(s) y ' . count($out) . ' salida(s) restantes; no se usó para cotizar.';
        }

        return ['conversions' => $conversions, 'warnings' => $warnings];
    }
}
