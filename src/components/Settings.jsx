import React, { useState } from 'react'
import { Alert, Card, Field } from './ui.jsx'
import { DistributionSliders } from './Allocation.jsx'
import { INSTRUMENTS } from '../utils/constants.js'
import { formatARS, formatPct, formatUSD, parseNumberInput } from '../utils/formatters.js'
import { balancesToARS } from '../utils/calculations.js'

const n = (s) => {
  const v = parseNumberInput(s)
  return Number.isFinite(v) ? v : 0
}

export default function Settings({ settings, balances, rate, onUpdateSettings, onUpdateBalances, onClear }) {
  const [autoTarget, setAutoTarget] = useState(true)
  const [confirm, setConfirm] = useState(null)

  const setExpenses = (value) => {
    const expenses = n(value)
    const patch = { monthly_expenses: expenses }
    if (autoTarget) patch.target_ars = expenses * (Number(settings.months_of_coverage) || 3)
    onUpdateSettings(patch)
  }

  const setCoverage = (value) => {
    const months = n(value)
    const patch = { months_of_coverage: months }
    if (autoTarget) patch.target_ars = (Number(settings.monthly_expenses) || 0) * months
    onUpdateSettings(patch)
  }

  const { total } = balancesToARS(balances, rate)

  return (
    <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
      <Card title="Meta del fondo">
        <div className="space-y-4">
          <Field label="Gasto mensual base (ARS)" htmlFor="s-expenses">
            <input
              id="s-expenses"
              className="input num"
              inputMode="decimal"
              value={settings.monthly_expenses}
              onChange={(e) => setExpenses(e.target.value)}
            />
          </Field>
          <Field label="Meses de cobertura" htmlFor="s-coverage">
            <input
              id="s-coverage"
              className="input num"
              inputMode="decimal"
              value={settings.months_of_coverage}
              onChange={(e) => setCoverage(e.target.value)}
            />
          </Field>
          <label className="flex cursor-pointer items-center gap-2 text-sm text-slate-300">
            <input
              type="checkbox"
              checked={autoTarget}
              onChange={(e) => setAutoTarget(e.target.checked)}
              className="h-4 w-4 rounded border-ink-500 bg-ink-700 accent-blue-500"
            />
            Recalcular la meta automáticamente (gasto × meses)
          </label>
          <Field
            label="Meta total (ARS)"
            htmlFor="s-target"
            hint={`Equivale a ${formatUSD(rate ? (Number(settings.target_ars) || 0) / rate : 0)} a la cotización actual.`}
          >
            <input
              id="s-target"
              className="input num text-lg"
              inputMode="decimal"
              disabled={autoTarget}
              value={settings.target_ars}
              onChange={(e) => onUpdateSettings({ target_ars: n(e.target.value) })}
            />
          </Field>
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Fecha de inicio del fondo" htmlFor="s-start">
              <input
                id="s-start"
                type="date"
                className="input"
                value={settings.start_date}
                onChange={(e) => onUpdateSettings({ start_date: e.target.value })}
              />
            </Field>
            <Field label="% a invertir por defecto" htmlFor="s-pct">
              <input
                id="s-pct"
                className="input num"
                inputMode="decimal"
                value={Math.round((Number(settings.default_invest_pct) || 0) * 1000) / 10}
                onChange={(e) => onUpdateSettings({ default_invest_pct: n(e.target.value) / 100 })}
              />
            </Field>
          </div>
        </div>
      </Card>

      <Card title="Distribución objetivo" subtitle="Se aplica por defecto a cada aporte nuevo">
        <DistributionSliders
          distribution={settings.distribution}
          onChange={(patch) => onUpdateSettings({ distribution: { ...settings.distribution, ...patch } })}
        />
        <div className="mt-6 border-t border-ink-600 pt-4">
          <p className="label">Rendimiento anual estimado por instrumento</p>
          <div className="space-y-3">
            {INSTRUMENTS.map((inst) => (
              <div key={inst.key} className="flex items-center gap-3">
                <span className="flex min-w-0 flex-1 items-center gap-2 text-sm">
                  <span className="h-2.5 w-2.5 shrink-0 rounded-full" style={{ backgroundColor: inst.color }} />
                  <span className="truncate text-slate-300">{inst.short}</span>
                  <span className="shrink-0 text-xs text-slate-600">({inst.currency})</span>
                </span>
                <div className="relative w-28">
                  <input
                    className="input num !py-1.5 pr-7 text-right"
                    inputMode="decimal"
                    value={Math.round((Number(settings.yields[inst.key]) || 0) * 10000) / 100}
                    onChange={(e) =>
                      onUpdateSettings({ yields: { ...settings.yields, [inst.key]: n(e.target.value) / 100 } })
                    }
                  />
                  <span className="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-xs text-slate-500">
                    %
                  </span>
                </div>
              </div>
            ))}
          </div>
          <Alert level="info">
            El 30% del Money Market es TNA nominal en pesos: no representa ganancia real frente a la inflación. Los
            rendimientos en USD sí son en moneda dura.
          </Alert>
        </div>
      </Card>

      <Card
        title="Saldos actuales por instrumento"
        subtitle={`Total ${formatARS(total)} · ${formatUSD(rate ? total / rate : 0)}`}
      >
        <p className="mb-4 text-xs text-slate-500">
          Ajustalos con lo que ves en Balanz y BingX. Los aportes que registres suman sobre estos valores; la diferencia
          contra el ledger se muestra como rendimiento devengado.
        </p>
        <div className="space-y-3">
          {INSTRUMENTS.map((inst) => (
            <Field
              key={inst.key}
              label={`${inst.name} (${inst.currency})`}
              htmlFor={`b-${inst.key}`}
              hint={
                inst.currency === 'ARS'
                  ? inst.note
                  : `≈ ${formatARS((Number(balances[inst.key]) || 0) * rate)} a ${formatARS(rate)}`
              }
            >
              <input
                id={`b-${inst.key}`}
                className="input num"
                inputMode="decimal"
                value={balances[inst.key] ?? 0}
                onChange={(e) => onUpdateBalances({ [inst.key]: n(e.target.value) })}
              />
            </Field>
          ))}
        </div>
      </Card>

      <Card title="Datos" subtitle="Los datos viven en la base del backend (MySQL). Cada guardado deja una copia del estado anterior.">
        <div className="space-y-3">
          <div className="rounded-lg border border-red-900/50 bg-red-950/20 p-3">
            <p className="text-sm font-medium text-red-200">Empezar de cero</p>
            <p className="mt-0.5 text-xs text-red-300/70">
              Borra todos los aportes y pone los saldos en cero en la base. Solo se recupera desde las copias del backend.
            </p>
            {confirm === 'clear' ? (
              <div className="mt-2 flex gap-2">
                <button type="button" className="btn-danger !py-1.5 !text-xs" onClick={() => { onClear(); setConfirm(null) }}>
                  Sí, borrar todo
                </button>
                <button type="button" className="btn-ghost !py-1.5 !text-xs" onClick={() => setConfirm(null)}>
                  Cancelar
                </button>
              </div>
            ) : (
              <button type="button" className="btn-danger mt-2 !py-1.5 !text-xs" onClick={() => setConfirm('clear')}>
                Borrar todo
              </button>
            )}
          </div>
        </div>

        <dl className="mt-4 space-y-1.5 border-t border-ink-600 pt-4 text-xs">
          <div className="flex justify-between">
            <dt className="text-slate-500">Distribución actual</dt>
            <dd className="num text-slate-300">
              {INSTRUMENTS.map((i) => formatPct(settings.distribution[i.key] || 0, 0)).join(' / ')}
            </dd>
          </div>
          <div className="flex justify-between">
            <dt className="text-slate-500">Cotización en uso</dt>
            <dd className="num text-slate-300">{formatARS(rate)}</dd>
          </div>
        </dl>
      </Card>
    </div>
  )
}
