import React, { useMemo, useState } from 'react'
import { Alert, Card, Field, Stat } from './ui.jsx'
import { AllocationBreakdown, DistributionSliders } from './Allocation.jsx'
import { KEYS, allocate, blendedYield, blendedYieldUSD, evaluateAlerts, projectSeries } from '../utils/calculations.js'
import { formatARS, formatPct, formatUSD, monthLabel, parseNumberInput } from '../utils/formatters.js'

const n = (s) => {
  const v = parseNumberInput(s)
  return Number.isFinite(v) ? v : 0
}

export default function Calculator({ settings, balances, rate, proj, includeYields }) {
  const [amount, setAmount] = useState('200000')
  const [rateStr, setRateStr] = useState(String(Math.round(rate)))
  const [dist, setDist] = useState(settings.distribution)

  const amountNum = n(amount)
  const rateNum = n(rateStr) || rate

  const alloc = useMemo(() => allocate(amountNum, dist, rateNum), [amountNum, dist, rateNum])
  const alerts = useMemo(
    () =>
      evaluateAlerts({
        amountToInvest: amountNum,
        alloc,
        monthsRemaining: null,
        rate: rateNum,
        currentDcpUsd: balances?.dolar_corto_plazo,
      }),
    [amountNum, alloc, rateNum, balances]
  )

  const blended = blendedYield(dist, settings.yields)
  const blendedHard = blendedYieldUSD(dist, settings.yields)

  // Cuánto acorta el plazo a la meta hacer este aporte extra hoy.
  const impact = useMemo(() => {
    const monthly = proj.monthlyAvg
    const base = projectSeries({ balances, settings, monthlyContribution: monthly, rate: rateNum, includeYields })
    const boosted = { ...balances }
    for (const key of KEYS) boosted[key] = (Number(boosted[key]) || 0) + alloc[key].units
    const withExtra = projectSeries({ balances: boosted, settings, monthlyContribution: monthly, rate: rateNum, includeYields })
    const saved =
      base.monthsToTarget != null && withExtra.monthsToTarget != null
        ? base.monthsToTarget - withExtra.monthsToTarget
        : null
    return { base, withExtra, saved }
  }, [balances, settings, rateNum, includeYields, alloc, proj.monthlyAvg])

  const coverageAdded = settings.monthly_expenses ? amountNum / settings.monthly_expenses : 0

  return (
    <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
      <div className="space-y-4">
        <Card title="Calculadora de inversión" subtitle="Simulá un aporte sin registrarlo en el historial">
          <div className="space-y-4">
            <Field label="Monto disponible para invertir (ARS)" htmlFor="c-amount">
              <input
                id="c-amount"
                className="input num text-lg"
                inputMode="decimal"
                value={amount}
                onChange={(e) => setAmount(e.target.value)}
              />
            </Field>
            <Field
              label="Cotización USD"
              htmlFor="c-rate"
              hint={`Automática en uso: ${formatARS(rate)}. Editala para simular otro escenario.`}
            >
              <input
                id="c-rate"
                className="input num"
                inputMode="decimal"
                value={rateStr}
                onChange={(e) => setRateStr(e.target.value)}
              />
            </Field>
            <div className="border-t border-ink-600 pt-4">
              <p className="label">Distribución personalizada</p>
              <DistributionSliders distribution={dist} onChange={(patch) => setDist((d) => ({ ...d, ...patch }))} />
              <button
                type="button"
                className="btn-ghost mt-3 !py-1.5 !text-xs"
                onClick={() => setDist(settings.distribution)}
              >
                Restaurar distribución configurada
              </button>
            </div>
          </div>
        </Card>

        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <Stat
            label="Rendimiento anual ponderado"
            value={formatPct(blended, 2)}
            sub={`En moneda dura: ${formatPct(blendedHard, 2)}`}
            accent="amber"
            hint="Mezcla TNA nominal en ARS con rendimientos en USD: es una referencia, no una tasa comparable."
          />
          <Stat
            label="Meses de gastos que agrega"
            value={coverageAdded.toFixed(2)}
            sub={`Sobre ${formatARS(settings.monthly_expenses)}/mes`}
            accent="usd"
          />
        </div>
      </div>

      <div className="space-y-4">
        <Card title="Resultado del reparto" subtitle={`${formatARS(amountNum)} · ${formatUSD(rateNum ? amountNum / rateNum : 0)}`}>
          <AllocationBreakdown alloc={alloc} rate={rateNum} distribution={dist} balances={balances} />
        </Card>

        {alerts.map((a) => (
          <Alert key={a.id} level={a.level} title={a.title}>
            {a.body}
          </Alert>
        ))}

        <Card title="Impacto en la proyección">
          {impact.base.monthsToTarget == null ? (
            <p className="text-sm text-slate-400">
              Con el aporte mensual promedio actual ({formatARS(proj.monthlyAvg)}) la meta no se alcanza dentro del
              horizonte de 10 años. Aumentá el aporte recurrente para tener una fecha estimada.
            </p>
          ) : (
            <dl className="space-y-2 text-sm">
              <div className="flex justify-between">
                <dt className="text-slate-400">Meta sin este aporte</dt>
                <dd className="text-slate-100">
                  {monthLabel(impact.base.reachedAt.monthKey)}{' '}
                  <span className="num text-slate-500">({impact.base.monthsToTarget} meses)</span>
                </dd>
              </div>
              <div className="flex justify-between">
                <dt className="text-slate-400">Meta con este aporte</dt>
                <dd className="text-emerald-400">
                  {monthLabel(impact.withExtra.reachedAt.monthKey)}{' '}
                  <span className="num text-slate-500">({impact.withExtra.monthsToTarget} meses)</span>
                </dd>
              </div>
              <div className="flex justify-between border-t border-ink-600 pt-2">
                <dt className="font-medium text-slate-300">Adelanto</dt>
                <dd className="num font-bold text-emerald-400">
                  {impact.saved > 0 ? `${impact.saved} ${impact.saved === 1 ? 'mes' : 'meses'}` : 'menos de 1 mes'}
                </dd>
              </div>
            </dl>
          )}
          <p className="mt-3 text-xs text-slate-500">
            Simulación sobre el aporte mensual promedio de {formatARS(proj.monthlyAvg)} y cotización constante de{' '}
            {formatARS(rateNum)}.
          </p>
        </Card>
      </div>
    </div>
  )
}
