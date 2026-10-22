import React, { useMemo, useState } from 'react'
import { Alert, Card, Field } from './ui.jsx'
import { AllocationBreakdown, ManualAllocation } from './Allocation.jsx'
import { KEYS, allocate, allocateManual, evaluateAlerts } from '../utils/calculations.js'
import { formatARS, formatPct, formatUSD, monthLabel, parseNumberInput, toMonthKey, todayISO } from '../utils/formatters.js'

const n = (s) => {
  const v = parseNumberInput(s)
  return Number.isFinite(v) ? v : 0
}

export default function InvestmentForm({ settings, contributions, balances, rate, onAdd, onGoToHistory }) {
  const lastIncome = [...contributions].sort((a, b) => a.date.localeCompare(b.date)).at(-1)?.income
  const [date, setDate] = useState(todayISO())
  const [income, setIncome] = useState(lastIncome ? String(lastIncome) : '')
  const [pct, setPct] = useState(String(Math.round((settings.default_invest_pct || 0.1) * 1000) / 10))
  const [amount, setAmount] = useState(lastIncome ? String(Math.round(lastIncome * (settings.default_invest_pct || 0.1))) : '')
  const [rateStr, setRateStr] = useState(String(Math.round(rate)))
  const [custom, setCustom] = useState(false)
  const [manual, setManual] = useState({})
  const [remainderKey, setRemainderKey] = useState('money_market_pesos')
  const [saved, setSaved] = useState(null)

  const incomeNum = n(income)
  const amountNum = n(amount)
  const rateNum = n(rateStr) || rate

  const manualUnits = useMemo(() => Object.fromEntries(Object.entries(manual).map(([k, v]) => [k, n(v)])), [manual])
  const { alloc, activeDist, excess } = useMemo(() => {
    if (!custom) return { alloc: allocate(amountNum, settings.distribution, rateNum), activeDist: settings.distribution, excess: 0 }
    const r = allocateManual(amountNum, manualUnits, remainderKey, rateNum)
    return { alloc: r.alloc, activeDist: r.distribution, excess: r.excess }
  }, [custom, amountNum, settings.distribution, rateNum, manualUnits, remainderKey])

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

  // Al activar el modo manual se precargan los montos que daría la distribución configurada.
  const enableCustom = (on) => {
    setCustom(on)
    if (!on) return
    const base = allocate(amountNum, settings.distribution, rateNum)
    setManual(Object.fromEntries(KEYS.map((k) => [k, String(Math.round(base[k].units * 100) / 100)])))
  }

  const changeRemainder = (key) => {
    // El que deja de ser resto conserva el monto que tenía calculado.
    setManual((m) => ({ ...m, [remainderKey]: String(Math.round((alloc[remainderKey]?.units || 0) * 100) / 100) }))
    setRemainderKey(key)
  }

  const monthKey = toMonthKey(date)
  const duplicate = contributions.some((c) => toMonthKey(c.date) === monthKey)

  const onIncomeChange = (v) => {
    setIncome(v)
    const p = n(pct) / 100
    if (p > 0) setAmount(String(Math.round(n(v) * p)))
  }
  const onPctChange = (v) => {
    setPct(v)
    if (incomeNum > 0) setAmount(String(Math.round(incomeNum * (n(v) / 100))))
  }
  const onAmountChange = (v) => {
    setAmount(v)
    if (incomeNum > 0) setPct(String(Math.round((n(v) / incomeNum) * 1000) / 10))
  }

  const submit = (e) => {
    e.preventDefault()
    if (amountNum <= 0 || rateNum <= 0 || excess > 0) return
    const entry = {
      date,
      income: incomeNum,
      amount: amountNum,
      rate: rateNum,
      alloc: Object.fromEntries(
        Object.entries(alloc).map(([k, v]) => [k, { ars: Math.round(v.ars * 100) / 100, units: Math.round(v.units * 1e6) / 1e6 }])
      ),
    }
    onAdd(entry)
    setSaved({ ...entry, monthKey })
    setAmount('')
    setPct(String(Math.round((settings.default_invest_pct || 0.1) * 1000) / 10))
  }

  const effectivePct = incomeNum > 0 ? amountNum / incomeNum : 0

  return (
    <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
      <Card title="Registrar aporte del mes" subtitle="Se guarda en el historial y suma a los saldos del fondo">
        <form onSubmit={submit} className="space-y-4">
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Fecha del aporte" htmlFor="f-date">
              <input id="f-date" type="date" className="input" value={date} onChange={(e) => setDate(e.target.value)} />
            </Field>
            <Field label="Cotización USD del día" htmlFor="f-rate" hint="Prellenada con la cotización en uso; podés editarla.">
              <input
                id="f-rate"
                className="input num"
                inputMode="decimal"
                value={rateStr}
                onChange={(e) => setRateStr(e.target.value)}
              />
            </Field>
          </div>

          <Field label="Ingreso cobrado este mes (ARS)" htmlFor="f-income">
            <input
              id="f-income"
              className="input num"
              inputMode="decimal"
              placeholder="1.500.000"
              value={income}
              onChange={(e) => onIncomeChange(e.target.value)}
            />
          </Field>

          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="% a invertir" htmlFor="f-pct">
              <input
                id="f-pct"
                className="input num"
                inputMode="decimal"
                value={pct}
                onChange={(e) => onPctChange(e.target.value)}
              />
            </Field>
            <Field label="Monto a invertir (ARS)" htmlFor="f-amount">
              <input
                id="f-amount"
                className="input num"
                inputMode="decimal"
                placeholder="200.000"
                value={amount}
                onChange={(e) => onAmountChange(e.target.value)}
              />
            </Field>
          </div>

          <div className="rounded-lg border border-ink-600 bg-ink-700/40 p-3">
            <label className="flex cursor-pointer items-center gap-2 text-sm text-slate-300">
              <input
                type="checkbox"
                checked={custom}
                onChange={(e) => enableCustom(e.target.checked)}
                className="h-4 w-4 rounded border-ink-500 bg-ink-700 accent-blue-500"
              />
              Cargar montos a mano para este aporte
            </label>
            {custom && (
              <div className="mt-4">
                <ManualAllocation
                  values={manual}
                  onChange={(key, v) => setManual((m) => ({ ...m, [key]: v }))}
                  remainderKey={remainderKey}
                  onRemainderChange={changeRemainder}
                  alloc={alloc}
                  distribution={activeDist}
                  excess={excess}
                  rate={rateNum}
                  balances={balances}
                />
              </div>
            )}
            {!custom && (
              <p className="mt-2 text-xs text-slate-500">
                Usando la distribución configurada:{' '}
                {Object.entries(settings.distribution)
                  .map(([, v]) => formatPct(v, 0))
                  .join(' / ')}
              </p>
            )}
          </div>

          {duplicate && (
            <Alert level="info" title={`Ya hay un aporte registrado en ${monthLabel(monthKey)}`}>
              Podés registrar varios aportes en el mismo mes; se suman en el historial.
            </Alert>
          )}

          <button type="submit" className="btn-primary w-full" disabled={amountNum <= 0 || rateNum <= 0 || excess > 0}>
            Registrar aporte de {formatARS(amountNum)}
          </button>
        </form>
      </Card>

      <div className="space-y-4">
        <Card title={`Resumen · ${monthLabel(monthKey)}`}>
          <dl className="mb-4 space-y-1.5 text-sm">
            <div className="flex justify-between">
              <dt className="text-slate-400">Ingreso</dt>
              <dd className="num text-slate-100">{formatARS(incomeNum)}</dd>
            </div>
            <div className="flex justify-between">
              <dt className="text-slate-400">A invertir</dt>
              <dd className="num font-semibold text-blue-400">
                {formatARS(amountNum)}{' '}
                <span className="text-xs font-normal text-slate-500">({formatPct(effectivePct, 1)})</span>
              </dd>
            </div>
            <div className="flex justify-between">
              <dt className="text-slate-400">Cotización USD</dt>
              <dd className="num text-slate-100">{formatARS(rateNum)}</dd>
            </div>
            <div className="flex justify-between">
              <dt className="text-slate-400">Equivalente en dólares</dt>
              <dd className="num text-emerald-400">{formatUSD(rateNum ? amountNum / rateNum : 0)}</dd>
            </div>
          </dl>
          <AllocationBreakdown alloc={alloc} rate={rateNum} distribution={activeDist} balances={balances} />
        </Card>

        {alerts.map((a) => (
          <Alert key={a.id} level={a.level} title={a.title}>
            {a.body}
          </Alert>
        ))}

        {saved && (
          <Alert level="success" title={`Aporte de ${monthLabel(saved.monthKey)} registrado`}>
            {formatARS(saved.amount)} distribuidos y sumados a los saldos.{' '}
            <button type="button" onClick={onGoToHistory} className="underline underline-offset-2">
              Ver historial
            </button>
          </Alert>
        )}
      </div>
    </div>
  )
}
