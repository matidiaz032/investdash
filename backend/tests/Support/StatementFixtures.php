<?php

namespace Tests\Support;

/**
 * Genera texto de resúmenes con el MISMO formato (columnas alineadas por posición) que los PDF reales, pero con
 * datos inventados. Los totales se calculan solos, así que por defecto los controles de integridad cierran;
 * cada generador acepta una opción `break` para forzar un total incorrecto y probar que el control salta.
 *
 * Las posiciones salen del análisis de resúmenes reales: en Visa los montos de pesos terminan en la columna 103
 * y los de dólares en la 121; MasterCard usa otras columnas en cada bloque.
 */
final class StatementFixtures
{
    // ---------------------------------------------------------------- formato de números

    /** 4356274 => "43.562,74" (Visa y Naranja X separan miles con punto) */
    public static function ar(int $minor): string
    {
        $neg = $minor < 0;
        $abs = abs($minor);

        return ($neg ? '-' : '') . number_format(intdiv($abs, 100), 0, ',', '.') . ',' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    /** 2828242 => "28282,42" (MasterCard no separa miles) */
    public static function plain(int $minor): string
    {
        $neg = $minor < 0;
        $abs = abs($minor);

        return ($neg ? '-' : '') . intdiv($abs, 100) . ',' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Pone el texto y deja que el monto TERMINE en la columna $arsEnd (y el de dólares en $usdEnd). */
    private static function row(string $left, ?string $ars, ?string $usd, int $arsEnd, int $usdEnd): string
    {
        $line = $left;
        if ($ars !== null) {
            $line = str_pad($line, $arsEnd - strlen($ars)) . $ars;
        }
        if ($usd !== null) {
            $line = str_pad($line, $usdEnd - strlen($usd)) . $usd;
        }

        return $line;
    }

    // ---------------------------------------------------------------- VISA

    /**
     * @param  array{
     *   closing?: string, due?: string, previous?: array{0:int,1:int}, payments?: list<array{0:string,1:int,2?:string}>,
     *   items?: list<array{0:string,1:string,2:string,3:?string,4:int,5?:string}>, taxes?: list<array{0:string,1:string,2:int}>,
     *   minimum?: int, break?: bool
     * }  $o
     *   payments: [fecha, monto en pesos (positivo), 'ARS'|'USD']   items: [fecha, comprobante, detalle, 'NN/NN'|null, monto, 'ARS'|'USD']
     */
    public static function visa(array $o = []): string
    {
        $closing = $o['closing'] ?? '23 Jul 26';
        $due = $o['due'] ?? '03 Ago 26';
        [$prevArs, $prevUsd] = $o['previous'] ?? [4043380, 0];
        $payments = $o['payments'] ?? [['06.07.26', 4043380, 'ARS']];
        $items = $o['items'] ?? [
            ['08.08.24', '001735*', 'PROVINCIA COMPRAS - CEVEN', '24/24', 323491],
            ['26.06.26', '002341*', 'KIOSCO DEL CENTRO', null, 1000000],
        ];
        $taxes = $o['taxes'] ?? [['23.07.26', 'IMPUESTO DE SELLOS', 43276], ['23.07.26', 'INTERESES FINANCIACION', 42827]];

        $ars = $prevArs;
        $usd = $prevUsd;
        $consArs = $consUsd = 0;
        $body = [];
        $body[] = self::row('                               SALDO ANTERIOR', self::ar($prevArs), self::ar($prevUsd), 103, 121);

        foreach ($payments as $p) {
            $cur = $p[2] ?? 'ARS';
            $label = '       ' . $p[0] . '                SU PAGO EN PESOS';
            $body[] = $cur === 'ARS' ? self::row($label, self::ar($p[1]) . '-', null, 104, 121) : self::row($label, null, self::ar($p[1]) . '-', 104, 122);
            $cur === 'ARS' ? $ars -= $p[1] : $usd -= $p[1];
        }
        foreach ($items as $it) {
            $cur = $it[5] ?? 'ARS';
            $cuota = $it[3] !== null ? '    Cuota  ' . $it[3] : '';
            $label = sprintf('       %s     %s    %-26s%s', $it[0], $it[1], $it[2], $cuota);
            $body[] = $cur === 'ARS' ? self::row($label, self::ar($it[4]), null, 103, 121) : self::row($label, null, self::ar($it[4]), 103, 121);
            if ($cur === 'ARS') {
                $ars += $it[4];
                $consArs += $it[4];
            } else {
                $usd += $it[4];
                $consUsd += $it[4];
            }
        }
        $body[] = self::row('       Tarjeta 9515 Total Consumos de M DIAZ', self::ar($consArs), self::ar($consUsd), 103, 121);
        foreach ($taxes as $t) {
            $body[] = self::row('       ' . $t[0] . '                ' . $t[1], self::ar($t[2]), null, 103, 121);
            $ars += $t[2];
        }

        $final = $o['break'] ?? false ? $ars + 12345 : $ars;
        $minimum = $o['minimum'] ?? 642600;
        $footer = '                                                                 SALDO ACTUAL       $         ' . self::ar($final) . ($usd !== 0 ? '  U$S         ' . self::ar($usd) : '');

        return implode("\n", array_merge([
            '<<<PAGE 1>>>', 'PAGINA:', 'TITULAR DE CUENTA:', "CIERRE ACTUAL: {$closing}",
            'VENCIMIENTO SALDO $ SALDO U$S PAGO MIN.$ PAGO MIN.U$S',
            "{$due} " . self::ar($final) . ' ' . self::ar($usd) . ' ' . self::ar($minimum) . ' -,--',
            'VISA CLASSIC', 'TITULAR DE PRUEBA',
            '           FECHA   COMPROBANTE          DETALLE DE TRANSACCION                                                                 PESOS                  DOLARES',
        ], $body, [
            $footer,
            '                                                                 PAGO MINIMO        $          ' . self::ar($minimum),
            '                DEBITAREMOS DE SU CTA 00000000000000 LA SUMA DE $      ' . $final,
        ])) . "\n";
    }

    // ---------------------------------------------------------------- MASTERCARD

    /**
     * @param  array{
     *   closing?: string, due?: string, previous?: array{0:int,1:int}, payments?: list<array{0:string,1:int,2:string}>,
     *   purchases?: list<array{0:string,1:string,2:string,3:int,4:string}>, installments?: list<array{0:string,1:string,2:string,3:int}>,
     *   fees?: list<array{0:string,1:int,2:int}>, minimum?: int, break?: bool
     * }  $o
     *   purchases: [fecha, detalle, cupón, monto, 'ARS'|'USD']   installments: [fecha, detalle, 'NN/NN', monto]   fees: [etiqueta, pesos, dólares]
     */
    public static function mastercard(array $o = []): string
    {
        $closing = $o['closing'] ?? '01-Oct-26';
        $due = $o['due'] ?? '13-Oct-26';
        [$prevArs, $prevUsd] = $o['previous'] ?? [-867934, 323];
        $payments = $o['payments'] ?? [['09-Sep-26', 323, 'USD']];
        $purchases = $o['purchases'] ?? [['27-Ago-26', 'ANTHROPIC* CLAUD(USA,USD,       20,00)', '00924', 2000, 'USD'], ['22-Sep-26', 'DISNEY PLUS', '01100', 1839900, 'ARS']];
        $installments = $o['installments'] ?? [['08-Ago-24', 'PROVINCIA COMPRAS - CE', '22/24', 208333]];
        $fees = $o['fees'] ?? [['COMI. MENSUAL MANT CUENTA', 950000, 0], ['IMPUESTO DE SELLOS', 0, 57]];

        $ars = $prevArs;
        $usd = $prevUsd;
        $cons = ['ARS' => 0, 'USD' => 0];
        foreach ($purchases as $p) {
            $cons[$p[4]] += $p[3];
        }
        foreach ($installments as $i) {
            $cons['ARS'] += $i[3];
        }

        $consolidated = [self::row('              SALDO ANTERIOR', self::plain($prevArs), self::plain($prevUsd), 113, 128)];
        foreach ($payments as $p) {
            $label = $p[0] . '   SU PAGO ' . ($p[2] === 'USD' ? 'U$S' : '');
            $consolidated[] = $p[2] === 'USD' ? self::row($label, null, self::plain(-$p[1]), 113, 128) : self::row($label, self::plain(-$p[1]), null, 113, 128);
            $p[2] === 'USD' ? $usd -= $p[1] : $ars -= $p[1];
        }
        $consolidated[] = self::row('            TOTAL CONSUMOS DEL MES', self::plain($cons['ARS']), self::plain($cons['USD']), 113, 128);
        $ars += $cons['ARS'];
        $usd += $cons['USD'];
        foreach ($fees as $f) {
            $consolidated[] = self::row('            ' . $f[0], $f[1] ? self::plain($f[1]) : null, $f[2] ? self::plain($f[2]) : null, 113, 128);
            $ars += $f[1];
            $usd += $f[2];
        }
        $final = $o['break'] ?? false ? $ars + 5000 : $ars;
        $consolidated[] = self::row('              SALDO ACTUAL', self::plain($final), self::plain($usd), 113, 128);

        $detail = ['            COMPRAS DEL MES'];
        foreach ($purchases as $p) {
            $detail[] = self::row(sprintf('%s   %s         %s', $p[0], $p[1], $p[2]), $p[4] === 'ARS' ? self::plain($p[3]) : null, $p[4] === 'USD' ? self::plain($p[3]) : null, 111, 126);
        }
        if ($installments !== []) {
            $detail[] = '            CUOTAS DEL MES';
            foreach ($installments as $i) {
                $detail[] = self::row(sprintf('%s   %-22s %s        %s', $i[0], $i[1], $i[2], '07015'), self::plain($i[3]), null, 111, 126);
            }
        }
        $detail[] = self::row('                                  TOTAL TITULAR   TITULAR DE PRUEBA', self::plain($cons['ARS']), self::plain($cons['USD']), 111, 126);

        $minimum = $o['minimum'] ?? 3062000;

        return implode("\n", array_merge([
            '<<<PAGE 1>>>',
            "Estado del cuenta al:      {$closing}         Saldo actual:            $        " . self::plain($final) . '  U$S        ' . self::plain($usd),
            "Vencimiento actual:        {$due}         Pago Mínimo:             $        " . self::plain($minimum),
            '  RESUMEN CONSOLIDADO                                                                                       PESOS        DOLARES',
        ], $consolidated, [
            '', '            PAGO MINIMO                                                                                ' . self::plain($minimum),
            '2', '          TITULAR DE PRUEBA                                         Hoja 1/', '          MASTERCARD INTERNACIONAL',
            'DETALLE DEL MES', 'FECHA                                                    NRO CUPON                                        PESOS        DOLARES',
        ], $detail, ['INFORMACION INSTITUCIONAL'])) . "\n";
    }

    // ---------------------------------------------------------------- NARANJA X

    /**
     * @param  array{
     *   due?: string, closing?: string, plans?: list<array{0:string,1:string,2:string,3:int}>, singles?: list<array{0:string,1:string,2:int}>,
     *   fee?: int, iva?: int, sellos?: int, future?: array<string,int>, previous?: int, break?: bool, brokenFuture?: bool
     * }  $o
     *   plans: [fecha compra, detalle, 'NN/NN', monto]   singles: [fecha, detalle, monto]
     */
    public static function naranja(array $o = []): string
    {
        $due = $o['due'] ?? '10/08/26';
        $closing = $o['closing'] ?? '27/07';
        $plans = $o['plans'] ?? [['06/10/25', 'POSADAS REFRIGERACION', '10/12', 3670748], ['01/12/25', 'ANYWAY', '08/12', 1879500]];
        $singles = $o['singles'] ?? [['14/07/26', 'help.hbomax.com', 580195]];
        $fee = $o['fee'] ?? 884297;
        $iva = $o['iva'] ?? 185702;
        $sellos = $o['sellos'] ?? 134019;
        $previous = $o['previous'] ?? 32444675;

        $lines = [];
        $consumption = 0;
        foreach ($plans as $p) {
            $lines[] = sprintf('%s Naranja X    %5d %-36s %s         %s', $p[0], 100 + strlen($p[1]), $p[1], $p[2], self::ar($p[3]));
            $consumption += $p[3];
        }
        foreach ($singles as $s) {
            $lines[] = sprintf('%s Naranja X    %5d %-36s 01          %s', $s[0], 200 + strlen($s[1]), $s[1], self::ar($s[2]));
            $consumption += $s[2];
        }
        $lines[] = sprintf('27/07/26                     *COMISION POR MANTENIMIENTO DE CUENTA                       %s', self::ar($fee));
        $consumption += $fee;
        $total = $consumption + $iva + $sellos;
        $headline = ($o['break'] ?? false) ? $total + 777 : $total;

        // Cronograma de "Cuotas futuras" del banco: por defecto, exactamente lo que proyectan las cuotas.
        $dueMonth = '20' . substr($due, 6, 2) . '-' . substr($due, 3, 2);
        $future = $o['future'] ?? [];
        if ($future === []) {
            for ($k = 1; $k <= 4; $k++) {
                $sum = 0;
                foreach ($plans as $p) {
                    [$n, $of] = array_map('intval', explode('/', $p[2]));
                    $sum += $n + $k <= $of ? $p[3] : 0;
                }
                $future[$k] = $sum;
            }
        }
        $monthNames = [1 => 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
        $futureLines = [];
        foreach ($future as $k => $minor) {
            if (($o['brokenFuture'] ?? false) && $k === 1) {
                $minor += 99900;   // el banco "informa" $999 de más
            }
            $idx = ((int) substr($dueMonth, 0, 4)) * 12 + (int) substr($dueMonth, 5, 2) - 1 + $k;
            $futureLines[] = $monthNames[($idx % 12) + 1] . '/' . substr((string) intdiv($idx, 12), 2) . ' $' . self::ar($minor) . '.';
        }

        return implode("\n", array_merge([
            '<<<PAGE 1>>>', 'Hoja  1', 'TITULAR DE PRUEBA', '¡Hola!', 'Tu total a pagar es $' . self::ar($headline), "y vence el {$due}.",
            'Accedé a más información en www.naranjax.com o App Naranja X.',
            '<<<PAGE 2>>>', 'Hoja  2', 'Del mes', 'pasado: Tu cuenta está al día.', 'Detalle de', 'consumos:', 'Consumos tarjeta de crédito de Titular',
            '$ ' . self::ar($consumption), 'TITULAR DE PRUEBA, Titular',
            'FECHA         TARJETA                  CUPON   DETALLE                                                                                                            CUOTA/PLAN                             $                       U$S',
        ], $lines, [
            'Otros', 'cargos:', 'IVA Operaciones Identificadas con *',
            '(Base Imponible $' . self::ar($fee) . ')                                               ' . self::ar($iva),
            'Impuesto de Sellos                                                       ' . self::ar($sellos),
            'Total', '$ ' . self::ar($total),
            'Para que', 'tengas en', 'cuenta:', 'Fechas importantes',
            "Tu resumen anterior cerró el 27/06,", "venció el 10/07, por $" . self::ar($previous) . '.',
            "El resumen actual cerró el {$closing}.", 'Cuotas futuras',
        ], $futureLines, [
            'Agrupados desde Febrero/27 y meses', 'posteriores $0,00.',
            'Pago del resumen anterior', 'FECHA              DETALLE                                                                $',
            '10/07/26   PAGO EN PESOS                                                          ' . self::ar($previous),
        ])) . "\n";
    }
}
