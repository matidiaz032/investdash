import React, { useMemo } from 'react'
import { Cell, Pie, PieChart, ResponsiveContainer, Tooltip } from 'recharts'
import { Card, ChartTooltip } from './ui.jsx'
import { INSTRUMENTS } from '../utils/constants.js'
import { formatARS, formatPct, formatUnits, formatUSD } from '../utils/formatters.js'

export default function DistributionPie({ byKeyARS, balances, total, rate, targetDistribution }) {
  const data = useMemo(
    () =>
      INSTRUMENTS.map((inst) => ({
        key: inst.key,
        name: inst.short,
        fullName: inst.name,
        value: Math.max(byKeyARS[inst.key] || 0, 0),
        color: inst.color,
        units: balances[inst.key] || 0,
        currency: inst.currency,
        platform: inst.platform,
        liquidity: inst.liquidity,
        share: total ? (byKeyARS[inst.key] || 0) / total : 0,
        targetShare: targetDistribution[inst.key] || 0,
      })),
    [byKeyARS, balances, total, targetDistribution]
  )

  const hasData = data.some((d) => d.value > 0)

  return (
    <Card title="Distribución del fondo" subtitle={`Total ${formatARS(total)} · ${formatUSD(rate ? total / rate : 0)}`}>
      <div className="flex flex-col items-center gap-4 sm:flex-row">
        <div className="relative h-48 w-48 shrink-0">
          {hasData ? (
            <ResponsiveContainer width="100%" height="100%">
              <PieChart>
                <Pie
                  data={data}
                  dataKey="value"
                  nameKey="name"
                  innerRadius={54}
                  outerRadius={88}
                  paddingAngle={2}
                  stroke="none"
                >
                  {data.map((d) => (
                    <Cell key={d.key} fill={d.color} />
                  ))}
                </Pie>
                <Tooltip content={<ChartTooltip formatter={(v) => formatARS(v)} />} />
              </PieChart>
            </ResponsiveContainer>
          ) : (
            <div className="flex h-full items-center justify-center rounded-full border border-dashed border-ink-500 text-xs text-slate-600">
              Sin saldos
            </div>
          )}
          <div className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center">
            <span className="text-[10px] uppercase tracking-wide text-slate-500">Total</span>
            <span className="num text-sm font-bold text-slate-100">{formatARS(total)}</span>
          </div>
        </div>

        <ul className="w-full space-y-2.5">
          {data.map((d) => {
            // Objetivo 0% = tenencia deliberada que no recibe aportes nuevos: no hay desvío que mostrar.
            const drift = d.targetShare > 0 ? d.share - d.targetShare : 0
            return (
              <li key={d.key} className="rounded-lg border border-ink-600 bg-ink-700/40 p-2.5">
                <div className="flex items-center justify-between gap-2">
                  <span className="flex min-w-0 items-center gap-2">
                    <span className="h-2.5 w-2.5 shrink-0 rounded-full" style={{ backgroundColor: d.color }} />
                    <span className="truncate text-sm font-medium text-slate-200">{d.fullName}</span>
                  </span>
                  <span className="num shrink-0 text-sm font-semibold text-slate-100">{formatPct(d.share)}</span>
                </div>
                <div className="mt-1 flex items-baseline justify-between gap-2 text-xs">
                  <span className="num text-blue-400">{formatARS(d.value)}</span>
                  <span className="num text-slate-500">
                    {d.currency === 'ARS' ? `${d.platform} · ${d.liquidity}` : formatUnits(d.units, d.currency)}
                  </span>
                </div>
                <p className="mt-1 text-[11px] text-slate-500">
                  {d.targetShare > 0 ? `Objetivo ${formatPct(d.targetShare, 0)}` : 'Sin aportes nuevos'}
                  {Math.abs(drift) >= 0.03 && (
                    <span className={drift > 0 ? 'text-amber-400' : 'text-sky-400'}>
                      {' '}
                      · {drift > 0 ? 'sobre' : 'bajo'} objetivo {formatPct(Math.abs(drift))}
                    </span>
                  )}
                </p>
              </li>
            )
          })}
        </ul>
      </div>
    </Card>
  )
}
