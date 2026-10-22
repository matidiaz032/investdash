import React, { useMemo } from 'react'
import { Alert, Card, Field } from './ui.jsx'
import { RULES } from '../utils/constants.js'
import { formatARS, formatUSD, parseNumberInput } from '../utils/formatters.js'

const n = (s) => {
  const v = parseNumberInput(s)
  return Number.isFinite(v) ? v : 0
}

export default function ParkingPlanner({ settings, rate, onUpdateSettings }) {
  const usd = Number(settings.parking_usd) || 0
  const days = Number(settings.parking_days) || 0
  const options = settings.parking || []
  const missing = Math.max(RULES.min_dcp_usd - usd, 0)

  const rows = useMemo(
    () =>
      options
        .map((o) => {
          const apy = Number(o.apy) || 0
          const earned = usd * apy * (days / 365)
          return { ...o, apy, earned, earnedARS: earned * rate }
        })
        .sort((a, b) => b.earned - a.earned),
    [options, usd, days, rate]
  )

  const patchOption = (id, patch) =>
    onUpdateSettings({ parking: options.map((o) => (o.id === id ? { ...o, ...patch } : o)) })
  const removeOption = (id) => onUpdateSettings({ parking: options.filter((o) => o.id !== id) })
  const addOption = () =>
    onUpdateSettings({
      parking: [...options, { id: String(Date.now()), name: 'Nueva opción', apy: 0, liquidity: '', notes: '' }],
    })

  const best = rows[0]
  const hasRates = rows.some((r) => r.apy > 0)

  return (
    <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
      <div className="space-y-4">
        <Card title="USD parciales en espera" subtitle="Lo que todavía no alcanza el mínimo del Dólar Corto Plazo">
          <div className="space-y-4">
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <Field label="USD a estacionar" htmlFor="p-usd">
                <input
                  id="p-usd"
                  className="input num"
                  inputMode="decimal"
                  value={settings.parking_usd}
                  onChange={(e) => onUpdateSettings({ parking_usd: n(e.target.value) })}
                />
              </Field>
              <Field label="Días hasta el próximo aporte" htmlFor="p-days">
                <input
                  id="p-days"
                  className="input num"
                  inputMode="numeric"
                  value={settings.parking_days}
                  onChange={(e) => onUpdateSettings({ parking_days: n(e.target.value) })}
                />
              </Field>
            </div>
            <dl className="space-y-1.5 text-sm">
              <div className="flex justify-between">
                <dt className="text-slate-400">Equivalente en pesos</dt>
                <dd className="num text-blue-400">{formatARS(usd * rate)}</dd>
              </div>
              <div className="flex justify-between">
                <dt className="text-slate-400">Faltan para el mínimo ({RULES.min_dcp_usd} USD)</dt>
                <dd className="num text-emerald-400">{formatUSD(missing)}</dd>
              </div>
              <div className="flex justify-between">
                <dt className="text-slate-400">Equivalente a completar</dt>
                <dd className="num text-blue-400">{formatARS(missing * rate)}</dd>
              </div>
            </dl>
          </div>
        </Card>

        <Alert level="info" title="Qué mirar además de la tasa">
          Liquidez (si podés retirar el día del aporte sin penalidad), topes por cuenta, si la tasa es promocional o
          vence, y el riesgo de contraparte. En un fondo de emergencia la disponibilidad pesa más que unos centavos de
          rendimiento.
        </Alert>
      </div>

      <Card
        title="Comparador de opciones"
        subtitle={`Rendimiento estimado sobre ${formatUSD(usd)} en ${days} días (interés simple)`}
        action={
          <button type="button" className="btn-ghost !py-1.5 !text-xs" onClick={addOption}>
            + Agregar
          </button>
        }
      >
        <div className="space-y-3">
          {options.map((o) => {
            const r = rows.find((x) => x.id === o.id)
            return (
              <div key={o.id} className="rounded-lg border border-ink-600 bg-ink-700/40 p-3">
                <div className="flex items-center gap-2">
                  <input
                    className="input !py-1.5 text-sm font-medium"
                    value={o.name}
                    onChange={(e) => patchOption(o.id, { name: e.target.value })}
                  />
                  <div className="relative w-28 shrink-0">
                    <input
                      className="input num !py-1.5 pr-9 text-right"
                      inputMode="decimal"
                      aria-label={`TNA ${o.name}`}
                      value={Math.round((Number(o.apy) || 0) * 10000) / 100}
                      onChange={(e) => patchOption(o.id, { apy: n(e.target.value) / 100 })}
                    />
                    <span className="pointer-events-none absolute right-2 top-1/2 -translate-y-1/2 text-[10px] text-slate-500">
                      % TNA
                    </span>
                  </div>
                  <button
                    type="button"
                    className="btn-danger !px-2 !py-1 !text-xs"
                    aria-label={`Quitar ${o.name}`}
                    onClick={() => removeOption(o.id)}
                  >
                    ×
                  </button>
                </div>
                <div className="mt-2 grid grid-cols-2 gap-2">
                  <input
                    className="input !py-1.5 text-xs"
                    placeholder="Liquidez (ej: inmediata)"
                    value={o.liquidity}
                    onChange={(e) => patchOption(o.id, { liquidity: e.target.value })}
                  />
                  <input
                    className="input !py-1.5 text-xs"
                    placeholder="Notas (tope, promo, riesgo…)"
                    value={o.notes}
                    onChange={(e) => patchOption(o.id, { notes: e.target.value })}
                  />
                </div>
                <p className="num mt-2 text-xs text-slate-400">
                  Rinde{' '}
                  <span className="font-semibold text-emerald-400">{formatUSD(r?.earned || 0, { decimals: 3 })}</span>{' '}
                  <span className="text-slate-500">≈ {formatARS(r?.earnedARS || 0)}</span>
                </p>
              </div>
            )
          })}
        </div>

        {hasRates && best && (
          <p className="mt-4 border-t border-ink-600 pt-3 text-xs text-slate-400">
            Con las tasas cargadas, la de mayor rendimiento es{' '}
            <span className="font-semibold text-slate-200">{best.name}</span>:{' '}
            <span className="num text-emerald-400">{formatUSD(best.earned, { decimals: 3 })}</span> en {days} días.
            La diferencia entre opciones suele ser de centavos: no la dejes pesar más que la liquidez.
          </p>
        )}
        {!hasRates && (
          <p className="mt-4 border-t border-ink-600 pt-3 text-xs text-slate-500">
            Cargá la TNA que muestra cada app hoy para ver el rendimiento estimado.
          </p>
        )}
      </Card>
    </div>
  )
}
