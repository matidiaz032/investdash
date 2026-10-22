import React from 'react'
import { INSTRUMENTS } from '../utils/constants.js'
import { formatARS, formatPct, formatUnits } from '../utils/formatters.js'

/**
 * Reajusta la distribución para que siempre sume 100%: el resto se reparte
 * entre los otros instrumentos manteniendo su proporción relativa.
 */
export function rebalance(distribution, changedKey, newValue) {
  const value = Math.max(0, Math.min(1, newValue))
  const others = INSTRUMENTS.map((i) => i.key).filter((k) => k !== changedKey)
  const rest = 1 - value
  const othersSum = others.reduce((acc, k) => acc + (Number(distribution[k]) || 0), 0)

  const out = { [changedKey]: value }
  if (othersSum > 0) {
    for (const k of others) out[k] = ((Number(distribution[k]) || 0) / othersSum) * rest
  } else {
    for (const k of others) out[k] = rest / others.length
  }
  return out
}

export function DistributionSliders({ distribution, onChange, disabled }) {
  return (
    <div className="space-y-4">
      {INSTRUMENTS.map((inst) => {
        const pct = Number(distribution[inst.key]) || 0
        return (
          <div key={inst.key}>
            <div className="mb-1.5 flex items-center justify-between text-sm">
              <span className="flex items-center gap-2">
                <span className="h-2.5 w-2.5 rounded-full" style={{ backgroundColor: inst.color }} />
                <span className="text-slate-300">{inst.name}</span>
              </span>
              <span className="num font-semibold text-slate-100">{formatPct(pct, 0)}</span>
            </div>
            <input
              type="range"
              min={0}
              max={100}
              step={1}
              value={Math.round(pct * 100)}
              disabled={disabled}
              style={{ color: inst.color }}
              onChange={(e) => onChange(rebalance(distribution, inst.key, Number(e.target.value) / 100))}
            />
          </div>
        )
      })}
      <p className="text-xs text-slate-500">
        Los porcentajes se reajustan automáticamente para sumar 100%.
      </p>
    </div>
  )
}

/**
 * Carga de montos a mano en la moneda de cada instrumento. El instrumento
 * marcado como "resto" recibe lo que sobra del monto total.
 */
export function ManualAllocation({ values, onChange, remainderKey, onRemainderChange, alloc, distribution, excess, rate, balances = {} }) {
  return (
    <div className="space-y-3">
      {INSTRUMENTS.map((inst) => {
        const isRest = inst.key === remainderKey
        const a = alloc[inst.key] || { ars: 0, units: 0 }
        const held = Number(balances[inst.key]) || 0
        const missing = inst.min_amount_usd != null ? Math.max(inst.min_amount_usd - held, 0) : 0
        return (
          <div key={inst.key} className={`rounded-lg border p-3 ${isRest ? 'border-blue-800/60 bg-blue-950/20' : 'border-ink-600'}`}>
            <div className="mb-2 flex items-center justify-between gap-2 text-sm">
              <span className="flex min-w-0 items-center gap-2">
                <span className="h-2.5 w-2.5 shrink-0 rounded-full" style={{ backgroundColor: inst.color }} />
                <span className="truncate text-slate-300">{inst.name}</span>
              </span>
              <span className="num shrink-0 font-semibold text-slate-100">{formatPct(distribution[inst.key] || 0, 1)}</span>
            </div>
            {isRest ? (
              <p className="num rounded-lg border border-ink-500 bg-ink-700/60 px-3 py-2 text-slate-300">
                {formatUnits(a.units, inst.currency)} <span className="text-xs text-slate-500">(resto)</span>
              </p>
            ) : (
              <div className="relative">
                <input
                  className="input num pr-14"
                  inputMode="decimal"
                  placeholder="0"
                  value={values[inst.key] ?? ''}
                  onChange={(e) => onChange(inst.key, e.target.value)}
                />
                <span className="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-xs text-slate-500">
                  {inst.currency}
                </span>
              </div>
            )}
            <div className="mt-1.5 flex flex-wrap items-center justify-between gap-2 text-[11px]">
              <span className="num text-slate-500">
                {inst.currency !== 'ARS' && `≈ ${formatARS(a.ars)} · `}tenés {formatUnits(held, inst.currency)}
              </span>
              <span className="flex items-center gap-3">
                {!isRest && missing > 0 && held + a.units < inst.min_amount_usd && (
                  <button
                    type="button"
                    className="font-medium text-emerald-400 underline-offset-2 hover:underline"
                    onClick={() => onChange(inst.key, String(Math.round(missing * 100) / 100))}
                  >
                    Completar mínimo ({missing.toFixed(2)} USD)
                  </button>
                )}
                {!isRest && (
                  <button
                    type="button"
                    className="text-slate-400 underline-offset-2 hover:text-slate-200 hover:underline"
                    onClick={() => onRemainderChange(inst.key)}
                  >
                    Usar como resto
                  </button>
                )}
              </span>
            </div>
          </div>
        )
      })}
      {excess > 0 && (
        <p className="text-xs font-medium text-red-400">
          Los montos cargados superan el total a invertir en {formatARS(excess)} (a {formatARS(rate)} por USD).
        </p>
      )}
      <p className="text-xs text-slate-500">
        Cargá cada monto en su moneda. El instrumento marcado como resto recibe lo que sobra y los porcentajes se
        calculan solos.
      </p>
    </div>
  )
}

export function AllocationBreakdown({ alloc, rate, distribution, balances = {} }) {
  return (
    <ul className="space-y-2">
      {INSTRUMENTS.map((inst) => {
        const a = alloc[inst.key] || { ars: 0, units: 0 }
        const after = (Number(balances[inst.key]) || 0) + a.units
        const belowMin = inst.min_amount_usd != null && a.units > 0 && after < inst.min_amount_usd
        return (
          <li
            key={inst.key}
            className={`rounded-lg border p-3 ${belowMin ? 'border-amber-800/60 bg-amber-950/20' : 'border-ink-600 bg-ink-700/40'}`}
          >
            <div className="flex items-center justify-between gap-2">
              <span className="flex min-w-0 items-center gap-2">
                <span className="h-2.5 w-2.5 shrink-0 rounded-full" style={{ backgroundColor: inst.color }} />
                <span className="truncate text-sm font-medium text-slate-200">{inst.name}</span>
              </span>
              <span className="num shrink-0 text-xs text-slate-500">{formatPct(distribution[inst.key] || 0, 0)}</span>
            </div>
            <div className="mt-1.5 flex items-baseline justify-between gap-3">
              <span className="num text-base font-bold text-blue-400">{formatARS(a.ars)}</span>
              {inst.currency !== 'ARS' && (
                <span className="num text-sm font-semibold text-emerald-400">≈ {formatUnits(a.units, inst.currency)}</span>
              )}
            </div>
            <p className="mt-1 text-[11px] text-slate-500">
              {inst.platform} · liquidez {inst.liquidity} · {formatPct(inst.annual_yield, 1)} anual
              {inst.currency === 'ARS' ? ' nominal en ARS' : ' en USD'}
            </p>
            {belowMin && (
              <p className="mt-1.5 text-[11px] font-medium text-amber-400">
                Queda en {after.toFixed(1)} USD, por debajo del mínimo de {inst.min_amount_usd} USD (faltan{' '}
                {(inst.min_amount_usd - after).toFixed(1)} USD ≈ {formatARS((inst.min_amount_usd - after) * rate)}).
              </p>
            )}
          </li>
        )
      })}
    </ul>
  )
}
