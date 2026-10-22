import React, { useEffect, useMemo, useState } from 'react'
import { Bar, BarChart, CartesianGrid, Legend, ReferenceLine, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import { Alert, Card, ChartTooltip, EmptyState } from './ui.jsx'
import { api, amount } from '../utils/api.js'
import { formatARS, formatCompactARS, monthLabel } from '../utils/formatters.js'
import { useChartColors } from '../utils/theme.js'

/**
 * Mes a mes: el disponible que daba la cuenta contra lo que de verdad se gastó. "Quedó" es
 * ingreso − aporte − todo lo gastado ese mes (las cuotas ya van dentro de los pagos de tarjeta): negativo = ese mes no cerró.
 */
export default function MonthHistory() {
  const tc = useChartColors()
  const [months, setMonths] = useState(6)
  const [state, setState] = useState({ data: null, error: null, loading: true })

  useEffect(() => {
    let off = false
    setState((s) => ({ ...s, loading: true }))
    api(`/availability/history?months=${months}`)
      .then((j) => !off && setState({ data: j.data, error: null, loading: false }))
      .catch((e) => !off && setState({ data: null, error: e.message, loading: false }))
    return () => {
      off = true
    }
  }, [months])

  const rows = state.data ?? []
  const chart = useMemo(
    () => rows.map((r) => ({
      label: monthLabel(r.month, { short: true }) + (r.partial ? '*' : ''),
      disponible: amount(r.available),
      gastado: r.actual_total ? amount(r.actual_total) : null,
      quedo: r.real_left ? amount(r.real_left) : null,
    })),
    [rows]
  )
  const closed = rows.filter((r) => !r.partial && r.real_left)
  const short = closed.filter((r) => amount(r.real_left) < 0).length

  return (
    <div className="space-y-4">
      <Card
        title="Historial: disponible vs. gasto real"
        subtitle="Para cada mes: lo que daba la cuenta y lo que realmente pasó. El mes en curso (*) todavía no terminó."
        action={
          <select className="input !w-auto !py-1 !text-xs" value={months} onChange={(e) => setMonths(Number(e.target.value))} aria-label="Meses a mostrar">
            {[3, 6, 12].map((n) => (
              <option key={n} value={n}>
                Últimos {n} meses
              </option>
            ))}
          </select>
        }
      >
        {state.error && <Alert level="warning" title="No se pudo armar el historial">{state.error}</Alert>}
        {state.loading && !state.data && <EmptyState>Calculando…</EmptyState>}
        {closed.length > 0 && (
          <p className="mb-3 text-sm text-slate-300">
            {short === 0
              ? `Los ${closed.length} meses cerrados terminaron con plata a favor.`
              : `${short} de ${closed.length} meses cerrados no cerraron: se gastó más de lo que entraba.`}
          </p>
        )}
        {rows.length > 0 && (
          <div className="h-64 w-full">
            <ResponsiveContainer width="100%" height="100%">
              <BarChart data={chart} margin={{ top: 8, right: 8, bottom: 0, left: 0 }}>
                <CartesianGrid stroke={tc.grid} vertical={false} />
                <XAxis dataKey="label" tick={{ fill: tc.tick, fontSize: 11 }} tickLine={false} axisLine={{ stroke: tc.grid }} />
                <YAxis tickFormatter={formatCompactARS} tick={{ fill: tc.tick, fontSize: 11 }} tickLine={false} axisLine={false} width={62} />
                <Tooltip content={<ChartTooltip formatter={(v) => formatARS(v)} />} />
                <Legend wrapperStyle={{ fontSize: 12, paddingTop: 8 }} formatter={(v) => <span className="text-slate-400">{v}</span>} />
                <ReferenceLine y={0} stroke={tc.axis} />
                <Bar dataKey="disponible" name="Disponible (cuenta)" fill="#cc785c" radius={[3, 3, 0, 0]} />
                <Bar dataKey="gastado" name="Gastado" fill="#e8a55a" radius={[3, 3, 0, 0]} />
                <Bar dataKey="quedo" name="Quedó" fill="#3f9c8a" radius={[3, 3, 0, 0]} />
              </BarChart>
            </ResponsiveContainer>
          </div>
        )}
      </Card>

      {rows.length > 0 && (
        <Card title="Detalle por mes">
          <div className="-mx-4 overflow-x-auto sm:mx-0">
            <table className="w-full min-w-[46rem] text-left text-xs">
              <thead>
                <tr className="border-b border-ink-600 text-slate-500">
                  {['Mes', 'Ingreso', 'Aporte', 'Comprom.', 'Esencial', 'Ocasional', 'Gustos', 'Gastado', 'Quedó'].map((h) => (
                    <th key={h} className="px-2 py-2 font-medium first:px-4 sm:first:px-2">{h}</th>
                  ))}
                </tr>
              </thead>
              <tbody>
                {rows.map((r) => {
                  const left = r.real_left ? amount(r.real_left) : null
                  return (
                    <tr key={r.month} className="num border-b border-ink-700 text-slate-300">
                      <td className="px-4 py-2 font-sans text-slate-200 sm:px-2">
                        {monthLabel(r.month)}
                        {r.partial && <span className="ml-1 text-slate-500">(en curso)</span>}
                      </td>
                      <td className="px-2 py-2">{formatARS(amount(r.income))}</td>
                      <td className="px-2 py-2">{formatARS(amount(r.fund_contribution))}</td>
                      {['committed', 'essential', 'occasional', 'discretionary'].map((k) => (
                        <td key={k} className="px-2 py-2">{r.actual[k] ? formatARS(amount(r.actual[k])) : '—'}</td>
                      ))}
                      <td className="px-2 py-2">{r.actual_total ? formatARS(amount(r.actual_total)) : '—'}</td>
                      <td className={`px-2 py-2 font-semibold ${left == null ? 'text-slate-500' : left < 0 ? 'text-red-400' : 'text-emerald-400'}`}>
                        {left == null ? '—' : formatARS(left)}
                      </td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>
          <p className="mt-3 text-xs text-slate-500">
            Quedó = ingreso − aporte − todo lo gastado; las cuotas no se restan aparte porque ya están dentro de los
            pagos de tarjeta. El ingreso de cada mes es el cobro del mes anterior trabajado, valuado a la cotización real de la conversión. Los meses
            sin ingreso cargado aparecen en $0: no es que no cobraste, es que falta el dato.
          </p>
        </Card>
      )}
    </div>
  )
}
