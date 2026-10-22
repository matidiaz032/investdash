import React, { useMemo } from 'react'
import {
  CartesianGrid,
  Legend,
  Line,
  LineChart,
  ReferenceLine,
  ResponsiveContainer,
  Tooltip,
  XAxis,
  YAxis,
} from 'recharts'
import { Card, ChartTooltip } from './ui.jsx'
import { formatARS, formatCompactARS, monthLabel } from '../utils/formatters.js'
import { monthForMilestone } from '../utils/calculations.js'
import { useChartColors } from '../utils/theme.js'

const MAX_MONTHS = 60

export default function ProjectionChart({ scenarios, milestones, target, includeYields, onToggleYields }) {
  const tc = useChartColors()
  const data = useMemo(() => {
    const horizon = Math.min(
      MAX_MONTHS,
      Math.max(...scenarios.map((s) => (s.reachedAt ? s.reachedAt.monthIndex + 1 : s.points.length - 1)), 12)
    )
    const rows = []
    for (let i = 0; i <= horizon; i++) {
      const row = { monthIndex: i, label: scenarios[0].points[i]?.label ?? '' }
      for (const s of scenarios) {
        const p = s.points[i]
        // Una vez alcanzada la meta la serie se corta: no tiene sentido seguir proyectando.
        if (p && (!s.reachedAt || i <= s.reachedAt.monthIndex)) row[s.key] = p.total
      }
      rows.push(row)
    }
    return rows
  }, [scenarios])

  return (
    <Card
      title="Proyección temporal"
      subtitle="Escenarios de aporte mensual sobre los saldos actuales"
      action={
        <label className="flex cursor-pointer items-center gap-2 text-xs text-slate-400">
          <input
            type="checkbox"
            checked={includeYields}
            onChange={(e) => onToggleYields(e.target.checked)}
            className="h-3.5 w-3.5 rounded border-ink-500 bg-ink-700 accent-blue-500"
          />
          Incluir rendimientos
        </label>
      }
    >
      <div className="h-72 w-full">
        <ResponsiveContainer width="100%" height="100%">
          <LineChart data={data} margin={{ top: 8, right: 8, bottom: 0, left: 0 }}>
            <CartesianGrid stroke={tc.grid} vertical={false} />
            <XAxis
              dataKey="label"
              tick={{ fill: tc.tick, fontSize: 11 }}
              tickLine={false}
              axisLine={{ stroke: tc.grid }}
              minTickGap={28}
            />
            <YAxis
              tickFormatter={formatCompactARS}
              tick={{ fill: tc.tick, fontSize: 11 }}
              tickLine={false}
              axisLine={false}
              width={62}
            />
            <Tooltip content={<ChartTooltip formatter={(v) => formatARS(v)} />} />
            <Legend
              wrapperStyle={{ fontSize: 12, paddingTop: 8 }}
              formatter={(value) => <span className="text-slate-400">{value}</span>}
            />
            <ReferenceLine
              y={target}
              stroke="#3f9c8a"
              strokeDasharray="4 4"
              label={{ value: `Meta ${formatCompactARS(target)}`, position: 'insideTopLeft', fill: '#3f9c8a', fontSize: 10 }}
            />
            {scenarios.map((s) => (
              <Line
                key={s.key}
                type="monotone"
                dataKey={s.key}
                name={`${s.label} (${formatARS(s.amount)}/mes)`}
                stroke={s.color}
                strokeWidth={2}
                dot={false}
                connectNulls={false}
              />
            ))}
          </LineChart>
        </ResponsiveContainer>
      </div>

      <div className="mt-4 -mx-4 overflow-x-auto sm:mx-0">
        <table className="w-full min-w-[34rem] text-left text-xs">
          <thead>
            <tr className="border-b border-ink-600 text-slate-500">
              <th className="px-4 py-2 font-medium sm:px-2">Escenario</th>
              {milestones.map((m) => (
                <th key={m.value} className="px-2 py-2 font-medium">
                  {m.label}
                  <span className="num block font-normal text-slate-600">{formatCompactARS(m.value)}</span>
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            {scenarios.map((s) => (
              <tr key={s.key} className="border-b border-ink-700/60 last:border-0">
                <td className="px-4 py-2 sm:px-2">
                  <span className="flex items-center gap-2">
                    <span className="h-2 w-2 rounded-full" style={{ backgroundColor: s.color }} />
                    <span className="text-slate-300">{s.label}</span>
                  </span>
                  <span className="num text-slate-600">{formatARS(s.amount)}/mes</span>
                </td>
                {milestones.map((m) => {
                  const mk = monthForMilestone(s.points, m.value)
                  return (
                    <td key={m.value} className="px-2 py-2">
                      {mk ? (
                        <span className={m.value === target ? 'font-semibold text-emerald-400' : 'text-slate-300'}>
                          {monthLabel(mk, { short: true })}
                        </span>
                      ) : (
                        <span className="text-slate-600">+5 años</span>
                      )}
                    </td>
                  )
                })}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </Card>
  )
}
