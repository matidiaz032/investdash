import React, { useMemo, useState } from 'react'
import { CartesianGrid, Line, LineChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import { Alert, Card, ChartTooltip, EmptyState } from './ui.jsx'
import { useInflation } from '../hooks/useInflation.js'
import { amount } from '../utils/api.js'
import { formatARS, formatCompactARS, formatUSD, monthLabel, parseNumberInput } from '../utils/formatters.js'
import { useChartColors } from '../utils/theme.js'

const STATUS = {
  ok: { label: 'creíble', cls: 'text-emerald-300 border-emerald-800/60' },
  implausible: { label: 'sospechosa: no se usa', cls: 'text-amber-300 border-amber-800/60' },
  insufficient: { label: 'pocos datos', cls: 'text-slate-400 border-ink-500' },
}
const SOURCE = { override: 'tu tasa', trend: 'tendencia propia', none: 'plano (0%)' }

const pct = (v) => (v == null ? '—' : `${v.toLocaleString('es-AR', { minimumFractionDigits: 1, maximumFractionDigits: 1 })}%`)

function RateEditor({ line, onSet, onClear }) {
  const [value, setValue] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState(null)
  const parsed = parseNumberInput(value)

  const run = async (fn) => {
    setBusy(true)
    setError(null)
    try {
      await fn()
      setValue('')
    } catch (e) {
      setError(e.message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <div>
      <div className="flex items-center gap-1.5">
        <input
          className="input num !w-20 !py-1 !text-xs"
          inputMode="decimal"
          placeholder={line.override ? String(line.override.annual_percent) : '% anual'}
          value={value}
          onChange={(e) => setValue(e.target.value)}
          aria-label={`Inflación anual de ${line.category}`}
        />
        <button
          type="button"
          className="btn-ghost !px-2 !py-1 !text-xs"
          disabled={busy || !Number.isFinite(parsed)}
          onClick={() => run(() => onSet(line, parsed))}
        >
          Fijar
        </button>
        {line.override && (
          <button type="button" className="text-xs text-slate-500 hover:text-red-300" disabled={busy} onClick={() => run(() => onClear(line))}>
            Quitar
          </button>
        )}
      </div>
      {error && <p className="mt-1 text-xs text-red-300">{error}</p>}
    </div>
  )
}

function CurrencyBlock({ currency, c, firstMonth, onSet, onClear }) {
  const tc = useChartColors()
  const money = (m) => (currency === 'ARS' ? formatARS(amount(m)) : formatUSD(amount(m)))
  const chartData = useMemo(
    () => c.monthly_total.map((m, i) => {
      const [y, mo] = firstMonth.split('-').map(Number)
      const idx = y * 12 + (mo - 1) + i
      return { label: monthLabel(`${Math.floor(idx / 12)}-${String((idx % 12) + 1).padStart(2, '0')}`, { short: true }), total: amount(m) }
    }),
    [c, firstMonth]
  )
  const lines = [...c.categories].sort((a, b) => amount(b.base_monthly) - amount(a.base_monthly))

  return (
    <div className="space-y-4">
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        {c.horizons.map((h) => (
          <div key={h.months} className="rounded-lg border border-ink-600 bg-ink-700/40 p-3">
            <p className="label">Próximos {h.months} meses</p>
            <p className="num text-xl font-bold text-slate-100">{money(h.projected)}</p>
            <p className="num mt-1 text-xs text-slate-500">
              sin inflación {money(h.without_inflation)} · la inflación suma{' '}
              <span className={amount(h.inflation_effect) > 0 ? 'text-amber-300' : 'text-emerald-300'}>{money(h.inflation_effect)}</span>
            </p>
          </div>
        ))}
      </div>

      <div className="h-56 w-full">
        <ResponsiveContainer width="100%" height="100%">
          <LineChart data={chartData} margin={{ top: 8, right: 8, bottom: 0, left: 0 }}>
            <CartesianGrid stroke={tc.grid} vertical={false} />
            <XAxis dataKey="label" tick={{ fill: tc.tick, fontSize: 11 }} tickLine={false} axisLine={{ stroke: tc.grid }} minTickGap={20} />
            <YAxis
              tickFormatter={currency === 'ARS' ? formatCompactARS : (v) => formatUSD(v, { decimals: 0 })}
              tick={{ fill: tc.tick, fontSize: 11 }}
              tickLine={false}
              axisLine={false}
              width={62}
            />
            <Tooltip content={<ChartTooltip formatter={(v) => (currency === 'ARS' ? formatARS(v) : formatUSD(v))} />} />
            <Line type="monotone" dataKey="total" name="Gasto proyectado" stroke="#cc785c" strokeWidth={2} dot={false} />
          </LineChart>
        </ResponsiveContainer>
      </div>

      <div className="-mx-4 overflow-x-auto sm:mx-0">
        <table className="w-full min-w-[44rem] text-left text-xs">
          <thead>
            <tr className="border-b border-ink-600 text-slate-500">
              <th className="px-4 py-2 font-medium sm:px-2">Categoría</th>
              <th className="px-2 py-2 font-medium">Gasto/mes</th>
              <th className="px-2 py-2 font-medium">Tendencia propia (anual)</th>
              <th className="px-2 py-2 font-medium">Tu tasa (anual)</th>
              <th className="px-2 py-2 font-medium">Se usa</th>
            </tr>
          </thead>
          <tbody>
            {lines.map((l) => {
              const st = STATUS[l.own_trend.status] ?? STATUS.insufficient
              return (
                <tr key={`${l.category_id}-${l.currency}`} className="border-b border-ink-700 align-top">
                  <td className="px-4 py-2 text-slate-200 sm:px-2">{l.category}</td>
                  <td className="num px-2 py-2 text-slate-300">{money(l.base_monthly)}</td>
                  <td className="px-2 py-2">
                    <span className="num text-slate-200">{pct(l.own_trend.annual_percent)}</span>
                    <span className={`ml-2 rounded-full border px-1.5 py-0.5 text-[10px] ${st.cls}`}>{st.label}</span>
                  </td>
                  <td className="px-2 py-2">
                    <RateEditor line={l} onSet={onSet} onClear={onClear} />
                  </td>
                  <td className="px-2 py-2">
                    <span className="num font-semibold text-slate-100">{pct(l.effective.annual_percent)}</span>
                    <span className="block text-slate-500">{SOURCE[l.effective.source]}{l.override?.note ? ` · ${l.override.note}` : ''}</span>
                  </td>
                </tr>
              )
            })}
          </tbody>
        </table>
      </div>
    </div>
  )
}

export default function Inflation() {
  const inf = useInflation(12)
  const d = inf.data
  const currencies = d ? Object.keys(d.by_currency) : []

  return (
    <div className="space-y-4">
      <Card
        title="Inflación por categoría"
        subtitle="Compara el gasto de los últimos 3 meses completos contra los 3 anteriores. Mezcla precio y cantidad: es tu inflación propia, no un índice. Podés pisarla con tu propia tasa."
      >
        <Alert level="info" title="Cómo se elige la tasa">
          Tu tasa, si la fijaste; si no, la tendencia propia cuando es creíble (menos de ±10% por mes); si no, 0%. Una tendencia
          sospechosa se muestra pero no se usa hasta que decidas vos.
        </Alert>
        {inf.error && <p className="mt-3 text-xs text-red-300">{inf.error}</p>}
        {inf.loading && !d && <EmptyState>Calculando…</EmptyState>}
        {d && currencies.length === 0 && <EmptyState>No hay gasto en los últimos meses completos: nada que proyectar.</EmptyState>}
        {d && (
          <p className="mt-3 text-xs text-slate-500">
            Base: meses completos hasta {monthLabel(d.last_complete_month)} · proyección desde {monthLabel(d.first_projected_month)}.
            No incluye cuotas ni el pago agregado de tarjeta.
          </p>
        )}
      </Card>

      {d &&
        currencies.map((cur) => (
          <Card key={cur} title={`Gasto proyectado en ${cur}`}>
            <CurrencyBlock currency={cur} c={d.by_currency[cur]} firstMonth={d.first_projected_month} onSet={inf.setRate} onClear={inf.clearRate} />
          </Card>
        ))}
    </div>
  )
}
