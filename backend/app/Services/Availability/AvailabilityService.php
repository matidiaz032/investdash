<?php

namespace App\Services\Availability;

use App\Domain\Availability\Availability;
use App\Domain\Availability\AvailabilityCalculator;
use App\Domain\Availability\AvailabilityInput;
use App\Domain\Calendar\CalendarCoverage;
use App\Domain\Calendar\Month;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Models\CardStatement;
use App\Models\Commitment;
use App\Models\FundContribution;
use App\Models\IncomeCollection;
use App\Models\Setting;
use App\Services\Commitments\CommitmentProjector;
use App\Services\Fund\FundProgressService;
use App\Services\Fx\FxQuote;
use App\Services\Fx\FxRateService;
use App\Services\Fx\HistoricalFxService;
use App\Services\Income\IncomeCalculator;
use App\Services\Income\IncomeCollectionService;
use App\Services\Income\IncomeParams;
use App\Services\Reports\SpendingReport;

/**
 * Arma el "libre" de un mes juntando las fuentes reales y delega la cuenta en AvailabilityCalculator.
 *
 *   libre = ingreso − aporte al fondo − comprometido − tarjetas − esencial
 *
 * De dónde sale cada número (todo se informa para poder auditarlo):
 *  - ingreso: el mes trabajado se cobra el mes siguiente. Cobro real cargado > factura cargada > estimación
 *    por calendario. Neto de PayPal con la comisión observada; si no hay ninguna, se advierte que es bruto.
 *  - comprometido / esencial / ocasional / gustos: lo realmente gastado en los meses de la BASE (el mes anterior, o el
 *    promedio de los últimos 3 con datos). Lo sin clasificar se cuenta como esencial (conservador) y se avisa.
 *  - tarjetas: por cada tarjeta, el resumen confirmado que vence ese mes; si todavía no llegó, sus cuotas conocidas.
 *    La categoría de pago de tarjeta ("Cards") no entra en los niveles: ya está representada por esto.
 *  - fondo: saldos de los instrumentos convertidos a pesos vs. la meta.
 * Ocasional y gustos NO se restan del libre: se informan aparte (y `left_normal` dice qué queda si se gastan como siempre).
 * La app muestra números y opciones; no decide por vos.
 */
final class AvailabilityService
{
    /** Base "mes anterior" = 1 mes; base "promedio" = 3 meses. */
    public const BASIS_PREVIOUS = 1;
    public const BASIS_AVERAGE = 3;

    private const LEVELS = ['committed', 'essential', 'occasional', 'discretionary'];

    public function __construct(
        private readonly AvailabilityCalculator $calculator,
        private readonly SpendingReport $report,
        private readonly IncomeCalculator $incomeCalculator,
        private readonly IncomeParams $incomeParams,
        private readonly IncomeCollectionService $collections,
        private readonly CommitmentProjector $commitments,
        private readonly FxRateService $fx,
        private readonly FundProgressService $fundProgress,
        private readonly HistoricalFxService $historicalFx,
        private readonly SeasonalFixedEstimator $seasonal,
    ) {
    }

    /**
     * @return array{month: string, availability: Availability, fx: FxQuote, income: array, history: array, fund: array, alerts: list<array{code: string, message: string}>, warnings: list<string>}
     *
     * @throws \App\Services\Fx\FxUnavailableException
     */
    public function forMonth(string $month, ?string $usdArs = null, ?string $today = null, int $basis = self::BASIS_AVERAGE): array
    {
        Month::assertValid($month);
        if (! in_array($basis, [self::BASIS_PREVIOUS, self::BASIS_AVERAGE], true)) {
            throw new \InvalidArgumentException('La base debe ser 1 (mes anterior) o 3 (promedio de 3 meses).');
        }
        $today ??= date('Y-m-d');
        $warnings = [];
        $quote = $this->fx->current($usdArs);

        // Con una cotización puntual pedida (what-if) todo se convierte con ella; si no, lo ya ocurrido usa las
        // cotizaciones que realmente se aplicaron (conversiones de Budge) y solo cae a la de hoy si no hay ninguna cerca.
        $useHistory = $usdArs === null;
        $income = $this->incomeFor($month, $quote, $useHistory, $warnings);
        $history = $this->spendingHistory($month, $quote, $useHistory, $basis, $warnings);
        $cards = $this->cardsFor($month, $quote, $warnings);

        $progress = $this->fundProgress->current($quote);
        $fundCurrent = $progress['current_minor'];
        $target = $progress['target_minor'];
        if ($target === 0) {
            $warnings[] = 'No hay meta del fondo cargada (fund.target_minor).';
        }
        $pct = (float) Setting::read('fund.default_invest_pct', 0.1);

        $a = $this->calculator->calculate(new AvailabilityInput(
            income: $income['net_ars_minor'], fundPct: $pct, committed: $history['committed_minor'], cards: $cards['total_minor'],
            essential: $history['essential_minor'], occasional: $history['occasional_minor'], discretionary: $history['discretionary_minor'],
            fundCurrent: $fundCurrent, fundTarget: $target,
        ));

        $alerts = [];
        if ($month <= Month::current() && $today >= "{$month}-01") {
            $contributed = FundContribution::query()->whereBetween('contributed_on', ["{$month}-01", date('Y-m-t', strtotime("{$month}-01"))])->exists();
            if (! $contributed) {
                $alerts[] = ['code' => 'no_fund_contribution', 'message' => "Todavía no hay aporte al fondo en {$month}."];
            }
        }
        if ($a->deficit) {
            $alerts[] = ['code' => 'deficit', 'message' => 'Ingreso menos aporte, comprometido, tarjetas y esencial da negativo: el mes no cierra.'];
        }

        return [
            'month' => $month,
            'basis' => $basis,
            'availability' => $a,
            'fx' => $quote,
            'income' => $income,
            'cards' => $cards,
            'history' => $history,
            'fund' => ['current_minor' => $fundCurrent, 'target_minor' => $target, 'pct' => $pct],
            'alerts' => $alerts,
            'warnings' => $warnings,
        ];
    }

    /** @param  list<string>  $warnings */
    private function incomeFor(string $month, FxQuote $quote, bool $useHistory, array &$warnings): array
    {
        $work = Month::add($month, -1);
        $row = IncomeCollection::query()->where('work_month', $work)->first();
        $feeRate = $this->collections->observedFeeRate()['rate'];

        $usd = null;
        $source = 'none';
        if ($row?->received_net_minor !== null) {
            $usd = $row->received_net_minor;
            $source = 'collected';
        } elseif ($row?->invoiced_gross_minor !== null) {
            $usd = (int) round($row->invoiced_gross_minor * (1 - ($feeRate ?? 0)));
            $source = 'invoiced';
        } else {
            $e = $this->incomeCalculator->forWorkMonth($work, $this->incomeParams);
            if ($e->coverage === CalendarCoverage::Missing) {
                $warnings[] = "No hay calendario de feriados de {$work}: no se estima el ingreso.";
            } else {
                $usd = (int) round($e->gross->minor * (1 - ($feeRate ?? 0)));
                $source = 'estimated';
                if ($e->coverage === CalendarCoverage::Provisional) {
                    $warnings[] = "El ingreso de {$month} usa feriados todavía provisionales.";
                }
            }
        }
        if ($source !== 'collected' && $feeRate === null && $usd !== null) {
            $warnings[] = 'No hay comisión de PayPal observada: el ingreso se toma sin descontarla (optimista).';
        }

        // Un cobro ya recibido se valúa con la cotización de la conversión real que hiciste por esos días.
        $q = $quote;
        if ($source === 'collected' && $useHistory && $row->received_on !== null) {
            $q = $this->historicalFx->rateNear($row->received_on->format('Y-m-d'), 10)?->asQuote() ?? $quote;
        }
        $ars = $usd === null ? 0 : $this->fx->toArs(new Money($usd, Currency::USD), $q)->minor;

        return [
            'work_month' => $work, 'source' => $source, 'usd_minor' => $usd, 'net_ars_minor' => $ars, 'fee_rate' => $feeRate,
            'fx' => ['rate' => $q->buy, 'source' => $q->source, 'date' => $q->date],
        ];
    }

    /**
     * Gasto real de UN mes por nivel, en pesos. El gasto en dólares se convierte con la cotización realmente
     * aplicada ese mes (conversiones de Budge) si la hay; si no, con la de hoy (y se marca como aproximado).
     *
     * @param  bool  $excludeCards  quitar la categoría de pago de tarjeta (ya la representan los resúmenes/cuotas)
     * @return array{committed: int, essential: int, occasional: int, discretionary: int, unclassified: int, foreign_approx: int, fx: ?array{rate: string, source: string}}|null  null = mes sin datos
     */
    private function monthSpending(string $m, FxQuote $quote, bool $useHistory, bool $excludeCards): ?array
    {
        $report = $this->report->forMonth($m);
        $qm = $useHistory ? $this->historicalFx->rateForMonth($m)?->asQuote() : null;
        $real = $qm !== null;
        $qm ??= $quote;
        $cardsName = config('investdash.statements.payment_category');

        $out = ['committed' => 0, 'essential' => 0, 'occasional' => 0, 'discretionary' => 0, 'unclassified' => 0, 'foreign_approx' => 0, 'fx' => null];
        $any = false;
        foreach ($report->expenseByKind as $cur => $kinds) {
            // Lo de la categoría de tarjeta, por nivel, para restarlo si corresponde.
            $cardKinds = [];
            if ($excludeCards) {
                foreach ($report->byCategory[$cur] ?? [] as $c) {
                    if ($c['category'] === $cardsName) {
                        $cardKinds = $c['kinds'];
                    }
                }
            }
            foreach ($kinds as $kind => $minor) {
                $any = true;
                if (! array_key_exists($kind, $out) || $kind === 'foreign_approx') {
                    continue;                       // 'excluded' no es consumo
                }
                $minor = max(0, $minor - ($cardKinds[$kind] ?? 0));
                $ars = $this->fx->toArs(new Money($minor, Currency::from($cur)), $qm)->minor;
                $out[$kind] += $ars;
                if ($cur !== 'ARS') {
                    if (! $real) {
                        $out['foreign_approx'] += $ars;
                    }
                    $out['fx'] = ['rate' => $qm->buy, 'source' => $qm->source];
                }
            }
        }

        return $any ? $out : null;                  // mes sin datos (antes de que empiece el ledger): no es un mes de gasto cero
    }

    /**
     * Gasto por nivel de la BASE elegida: el mes anterior (1) o el promedio de los últimos 3 meses con datos.
     * Los comprometidos ESTACIONALES (luz) no se promedian: se estiman con el mismo mes del año anterior o, si todavía
     * no hay un año de historia, con el máximo de los últimos 12 meses (ver SeasonalFixedEstimator).
     *
     * @param  list<string>  $warnings
     */
    private function spendingHistory(string $month, FxQuote $quote, bool $useHistory, int $basis, array &$warnings): array
    {
        $sum = ['committed' => 0, 'essential' => 0, 'occasional' => 0, 'discretionary' => 0, 'unclassified' => 0];
        $used = $foreignApprox = $seasonalSum = 0;
        $months = [];
        $fxByMonth = [];
        // Un mes cuyo ledger todavía no llega a fin de mes (p. ej. el último export cortó el 13) NO sirve de base: parecería
        // que gastaste poco. Se saltea y se toma el anterior (por eso se miran hasta basis+1 meses hacia atrás).
        $lastDate = \App\Models\Transaction::query()->max('occurred_on');
        $lastDate = $lastDate === null ? null : substr((string) $lastDate, 0, 10);
        for ($i = 1; $i <= $basis + 1 && $used < $basis; $i++) {
            $m = Month::add($month, -$i);
            if ($lastDate !== null && substr($lastDate, 0, 7) === $m && $lastDate < date('Y-m-t', strtotime("{$m}-01"))) {
                $warnings[] = "El ledger de {$m} llega solo hasta el " . date('d/m', strtotime($lastDate)) . ': no se usa como base (el mes está incompleto).';

                continue;
            }
            $k = $this->monthSpending($m, $quote, $useHistory, true);
            if ($k === null) {
                continue;
            }
            $used++;
            $months[] = $m;
            foreach ($sum as $level => $_) {
                $sum[$level] += $k[$level];
            }
            $foreignApprox += $k['foreign_approx'];
            if ($k['fx'] !== null) {
                $fxByMonth[$m] = $k['fx'];
            }
            $seasonalSum += $this->seasonal->monthTotal($m, $quote);
        }
        if ($used === 0) {
            $warnings[] = 'No hay meses con gastos para estimar comprometido, esencial, ocasional y gustos.';
        }
        $avg = fn (int $x) => $used === 0 ? 0 : (int) round($x / $used);
        if ($avg($sum['unclassified']) > 0) {
            $warnings[] = 'Hay gasto sin clasificar: se cuenta como esencial (conservador) hasta que lo asignes a un nivel.';
        }
        if ($foreignApprox > 0) {
            $warnings[] = 'Incluye gasto en dólares de meses sin conversiones cercanas en Budge: se convirtió a la cotización de hoy (aproximación).';
        }

        $committed = $avg($sum['committed']);
        $seasonal = null;
        if ($used > 0 && ($est = $this->seasonal->estimate($month, $quote)) !== null) {
            $seasonal = ['average_minor' => $avg($seasonalSum), 'estimate_minor' => $est['estimate'], 'basis' => $est['basis'], 'concepts' => $this->seasonal->names()];
            $committed = $committed - $seasonal['average_minor'] + $est['estimate'];
            $warnings[] = 'Comprometidos estacionales (' . implode(', ', $seasonal['concepts']) . '): '
                . ($est['basis'] === 'last_year'
                    ? 'se usó el mismo mes del año pasado.'
                    : 'todavía no hay un año de historia, se usó el máximo de los últimos 12 meses (conservador).');
        }

        return [
            'months_used' => $months,
            'committed_minor' => $committed,
            'essential_minor' => $avg($sum['essential'] + $sum['unclassified']),
            'occasional_minor' => $avg($sum['occasional']),
            'discretionary_minor' => $avg($sum['discretionary']),
            'unclassified_minor' => $avg($sum['unclassified']),
            'fx' => $fxByMonth,
            'seasonal' => $seasonal,
        ];
    }

    /**
     * Lo que vence de tarjetas en el mes, tarjeta por tarjeta: el resumen CONFIRMADO que vence ese mes si ya llegó;
     * si no, las cuotas conocidas (compromisos) de esa tarjeta. Los compromisos sin tarjeta asignada se suman aparte.
     *
     * @param  list<string>  $warnings
     * @return array{total_minor: int, by_issuer: array<string, array{label: string, source: string, amount_minor: int}>, other_minor: int}
     */
    private function cardsFor(string $month, FxQuote $quote, array &$warnings): array
    {
        $statements = CardStatement::query()->where('status', 'confirmed')
            ->whereBetween('due_on', ["{$month}-01", date('Y-m-t', strtotime("{$month}-01"))])->get()->groupBy(fn ($s) => $s->issuer->value);

        // Cuotas del mes por nombre de cuenta (en pesos).
        $byAccount = [];
        $unassigned = 0;
                foreach (Commitment::query()->with('account:id,name')->get() as $c) {
            $n = $c->plan()->numberAt($month);
            if ($n === null) {
                continue;
            }
            $ars = $this->fx->toArs(new Money($c->plan()->installment->minor, $c->currencyEnum()), $quote)->minor;
            if ($c->account === null) {
                $unassigned += $ars;
            } else {
                $byAccount[$c->account->name] = ($byAccount[$c->account->name] ?? 0) + $ars;
            }
        }

        $accounts = config('investdash.statements.card_accounts');
        $by = [];
        $total = 0;
        $missing = [];
        foreach (\App\Domain\Statements\StatementIssuer::cases() as $issuer) {
            $rows = $statements[$issuer->value] ?? collect();
            if ($rows->isNotEmpty()) {
                $amount = 0;
                foreach ($rows as $st) {
                    $amount += $st->balance_ars_minor + $this->fx->toArs(new Money((int) $st->balance_usd_minor, Currency::USD), $quote)->minor;
                }
                $by[$issuer->value] = ['label' => $issuer->label(), 'source' => 'statement', 'amount_minor' => $amount];
            } else {
                $amount = $byAccount[$accounts[$issuer->value] ?? ''] ?? 0;
                $by[$issuer->value] = ['label' => $issuer->label(), 'source' => 'commitments', 'amount_minor' => $amount];
                $missing[] = $issuer->label();
            }
            $total += $amount;
        }
        $total += $unassigned;
        if ($missing !== []) {
            $warnings[] = 'Todavía no está el resumen de ' . implode(', ', $missing) . ' que vence en ' . $month . ': se usan solo sus cuotas conocidas. Subí el resumen cuando llegue.';
        }

        return ['total_minor' => $total, 'by_issuer' => $by, 'other_minor' => $unassigned];
    }

    /**
     * Mes a mes: lo que la app calculaba como libre contra lo que de verdad se gastó. Sirve para ver qué meses
     * tuvieron holgura y cuáles no. El mes en curso se marca como parcial (todavía no terminó).
     *
     * @return list<array{month: string, partial: bool, income: int, fund_contribution: int, available: int, actual: array<string, int>, actual_total: ?int, real_left: ?int}>
     */
    public function history(int $months, ?string $usdArs = null, ?string $today = null, int $basis = self::BASIS_AVERAGE): array
    {
        if ($months < 1 || $months > 24) {
            throw new \InvalidArgumentException('El historial debe ser de 1 a 24 meses.');
        }
        $today ??= date('Y-m-d');
        $current = substr($today, 0, 7);
        $quote = $this->fx->current($usdArs);

        $rows = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $m = Month::add($current, -$i);
            $a = $this->forMonth($m, $usdArs, $today, $basis)['availability'];
            // El gasto REAL incluye los pagos de tarjeta del ledger (por eso acá no se excluye "Cards").
            $actual = $this->monthSpending($m, $quote, $usdArs === null, false);
            $total = $actual === null ? null : $actual['committed'] + $actual['essential'] + $actual['occasional'] + $actual['discretionary'] + $actual['unclassified'];

            $rows[] = [
                'month' => $m,
                'partial' => $m === $current,
                'income' => $a->income,
                'fund_contribution' => $a->fundContribution,
                'available' => $a->available,
                'actual' => $actual === null ? [] : array_intersect_key($actual, array_flip([...self::LEVELS, 'unclassified'])),
                'actual_total' => $total,
                // Lo que quedó de verdad: ingreso − aporte − todo lo gastado ese mes.
                'real_left' => $total === null ? null : $a->income - $a->fundContribution - $total,
            ];
        }

        return $rows;
    }
}
