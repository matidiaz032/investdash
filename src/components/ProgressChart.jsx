import React, { useMemo } from 'react'
import {
  Area,
  CartesianGrid,
  ComposedChart,
  Line,
  ReferenceLine,
  ResponsiveContainer,
  Tooltip,
  XAxis,
  YAxis,
} from 'recharts'
import { Card, ChartTooltip } from './ui.jsx'
import { formatARS, formatCompactARS, monthLabel } from '../utils/formatters.js'
import { useChartColors } from '../utils/theme.js'

export default function ProgressChart({ history, scenario, milestones, target }) {
  const tc = useChartColors()
  const data = useMemo(() => {
    const map = new Map()
    for (const h of history) {
      map.set(h.monthKey, { monthKey: h.monthKey, label: h.label, real: h.total })
    }
    const lastReal = history[history.length - 1]
    const points = (scenario?.points || []).slice(0, 61)
    for (const p of points) {
      const prev = map.get(p.monthKey) || { monthKey: p.monthKey, label: p.label }
      map.set(p.monthKey, { ...prev, proyectado: p.total })
    }
    // Empalma la línea proyectada con el último punto real para que no quede cortada.
    if (lastReal && map.has(lastReal.monthKey)) {
      const entry = map.get(lastReal.monthKey)
      if (entry.proyectado == null) entry.proyectado = lastReal.total
    }
    return [...map.values()].sort((a, b) => a.monthKey.localeCompare(b.monthKey))
  }, [history, scenario])

  const maxY = Math.max(target, ...data.map((d) => Math.max(d.real || 0, d.proyectado || 0)))

  return (
    <Card
      title="Progreso del fondo"
      subtitle={`Acumulado real vs. proyección al ritmo actual (${formatARS(scenario?.amount || 0)}/mes)`}
    >
      <div className="h-72 w-full">
        <ResponsiveContainer width="100%" height="100%">
          <ComposedChart data={data} margin={{ top: 8, right: 8, bottom: 0, left: 0 }}>
            <defs>
              <linearGradient id="realFill" x1="0" y1="0" x2="0" y2="1">
                <stop offset="0%" stopColor="#cc785c" stopOpacity={0.45} />
                <stop offset="100%" stopColor="#cc785c" stopOpacity={0.02} />
              </linearGradient>
            </defs>
            <CartesianGrid stroke={tc.grid} vertical={false} />
            <XAxis
              dataKey="label"
              tick={{ fill: tc.tick, fontSize: 11 }}
              tickLine={false}
              axisLine={{ stroke: tc.grid }}
              minTickGap={24}
            />
            <YAxis
              tickFormatter={formatCompactARS}
              tick={{ fill: tc.tick, fontSize: 11 }}
              tickLine={false}
              axisLine={false}
              width={62}
              domain={[0, Math.ceil(maxY * 1.08)]}
            />
            <Tooltip content={<ChartTooltip formatter={(v) => formatARS(v)} />} />
            {milestones.map((m) => (
              <ReferenceLine
                key={m.value}
                y={m.value}
                stroke={m.value === target ? '#3f9c8a' : tc.tickStrong}
                strokeDasharray="4 4"
                label={{
                  value: `${m.label} · ${formatCompactARS(m.value)}`,
                  position: 'insideTopLeft',
                  fill: m.value === target ? '#3f9c8a' : tc.tick,
                  fontSize: 10,
                }}
              />
            ))}
            <Area
              type="monotone"
              dataKey="real"
              name="Acumulado real"
              stroke="#cc785c"
              strokeWidth={2}
              fill="url(#realFill)"
              connectNulls
            />
            <Line
              type="monotone"
              dataKey="proyectado"
              name="Proyección"
              stroke={tc.muted}
              strokeWidth={2}
              strokeDasharray="5 5"
              dot={false}
              connectNulls
            />
          </ComposedChart>
        </ResponsiveContainer>
      </div>
      {scenario?.reachedAt && (
        <p className="mt-3 text-xs text-slate-400">
          Al ritmo actual llegás a la meta en{' '}
          <span className="font-semibold text-emerald-400">{monthLabel(scenario.reachedAt.monthKey)}</span> (
          {scenario.reachedAt.monthIndex} meses).
        </p>
      )}
    </Card>
  )
}
