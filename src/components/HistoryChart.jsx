import React, { useMemo } from 'react'
import {
  Bar,
  CartesianGrid,
  ComposedChart,
  Line,
  ResponsiveContainer,
  Tooltip,
  XAxis,
  YAxis,
} from 'recharts'
import { Card, ChartTooltip, EmptyState } from './ui.jsx'
import { formatARS, formatCompactARS, monthLabel, toMonthKey } from '../utils/formatters.js'
import { useChartColors } from '../utils/theme.js'

export default function HistoryChart({ contributions }) {
  const tc = useChartColors()
  const data = useMemo(() => {
    const byMonth = new Map()
    for (const c of contributions) {
      const mk = toMonthKey(c.date)
      byMonth.set(mk, (byMonth.get(mk) || 0) + (Number(c.amount) || 0))
    }
    let running = 0
    return [...byMonth.entries()]
      .sort((a, b) => a[0].localeCompare(b[0]))
      .map(([mk, aporte]) => {
        running += aporte
        return { monthKey: mk, label: monthLabel(mk, { short: true }), aporte, acumulado: running }
      })
  }, [contributions])

  if (!data.length) {
    return (
      <Card title="Historial de aportes">
        <EmptyState>Todavía no registraste aportes. Cargá el primero desde la pestaña “Aporte mensual”.</EmptyState>
      </Card>
    )
  }

  const totalAportado = data[data.length - 1].acumulado

  return (
    <Card title="Historial de aportes" subtitle={`${data.length} meses · ${formatARS(totalAportado)} aportados`}>
      <div className="h-64 w-full">
        <ResponsiveContainer width="100%" height="100%">
          <ComposedChart data={data} margin={{ top: 8, right: 8, bottom: 0, left: 0 }}>
            <CartesianGrid stroke={tc.grid} vertical={false} />
            <XAxis
              dataKey="label"
              tick={{ fill: tc.tick, fontSize: 11 }}
              tickLine={false}
              axisLine={{ stroke: tc.grid }}
            />
            <YAxis
              yAxisId="left"
              tickFormatter={formatCompactARS}
              tick={{ fill: tc.tick, fontSize: 11 }}
              tickLine={false}
              axisLine={false}
              width={58}
            />
            <YAxis
              yAxisId="right"
              orientation="right"
              tickFormatter={formatCompactARS}
              tick={{ fill: tc.tickStrong, fontSize: 11 }}
              tickLine={false}
              axisLine={false}
              width={58}
            />
            <Tooltip cursor={{ fill: tc.cursor }} content={<ChartTooltip formatter={(v) => formatARS(v)} />} />
            <Bar yAxisId="left" dataKey="aporte" name="Aporte del mes" fill="#cc785c" radius={[4, 4, 0, 0]} maxBarSize={48} />
            <Line
              yAxisId="right"
              type="monotone"
              dataKey="acumulado"
              name="Acumulado aportado"
              stroke="#3f9c8a"
              strokeWidth={2}
              dot={{ r: 3, fill: '#3f9c8a' }}
            />
          </ComposedChart>
        </ResponsiveContainer>
      </div>
    </Card>
  )
}
