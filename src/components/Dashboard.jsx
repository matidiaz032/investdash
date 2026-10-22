import React from 'react'
import { Alert, Card, ProgressBar, Stat } from './ui.jsx'
import ProgressChart from './ProgressChart.jsx'
import DistributionPie from './DistributionPie.jsx'
import HistoryChart from './HistoryChart.jsx'
import ProjectionChart from './ProjectionChart.jsx'
import { formatARS, formatPct, formatUSD, monthLabel } from '../utils/formatters.js'
import { evaluateAlerts } from '../utils/calculations.js'
import { RULES } from '../utils/constants.js'

function monthsLabel(n) {
  if (n == null || !Number.isFinite(n)) return '—'
  const r = Math.ceil(n)
  return `${r} ${r === 1 ? 'mes' : 'meses'}`
}

export default function Dashboard({ proj, settings, contributions, balances, rate, includeYields, onToggleYields }) {
  const alerts = evaluateAlerts({
    amountToInvest: 0,
    alloc: {},
    monthsRemaining: proj.monthsRemainingLinear,
    rate,
  })

  const next = proj.nextMilestone
  const nextGap = next ? next.value - proj.totalARS : 0
  const nextMonths = proj.monthlyAvg > 0 ? nextGap / proj.monthlyAvg : null

  return (
    <div className="space-y-4">
      <Alert level="info" title="Esto es un fondo de emergencia, no un portfolio de inversión">
        El objetivo es disponibilidad inmediata y preservación del capital, no maximizar rendimiento. Los porcentajes
        anuales son referencia de costo de oportunidad, no una meta.
      </Alert>

      {alerts.map((a) => (
        <Alert key={a.id} level={a.level} title={a.title}>
          {a.body}
        </Alert>
      ))}

      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <Stat
          label="Acumulado en el fondo"
          value={formatARS(proj.totalARS)}
          sub={formatUSD(proj.totalUSD)}
          accent="ars"
          hint={`Cubre ${proj.coverage.toFixed(1)} meses de gastos`}
        />
        <Stat
          label="Progreso hacia la meta"
          value={formatPct(proj.progress, 1)}
          sub={`Faltan ${formatARS(proj.remaining)} de ${formatARS(proj.target)}`}
          accent="usd"
        />
        <Stat
          label="Meses restantes al ritmo actual"
          value={monthsLabel(proj.monthsToTarget ?? proj.monthsRemainingLinear)}
          sub={`Aporte promedio ${formatARS(proj.monthlyAvg)}/mes`}
          accent={
            (proj.monthsRemainingLinear ?? 0) > RULES.slow_pace_months ? 'amber' : 'slate'
          }
          hint={
            proj.current?.reachedAt
              ? `Meta estimada: ${monthLabel(proj.current.reachedAt.monthKey)}`
              : 'Registrá aportes para estimar la fecha'
          }
        />
        <Stat
          label="Próximo hito"
          value={next ? formatARS(next.value) : '¡Meta alcanzada!'}
          sub={next ? `${next.label} · faltan ${formatARS(nextGap)}` : 'Fondo completo'}
          accent="amber"
          hint={next && nextMonths != null ? `≈ ${monthsLabel(nextMonths)} al ritmo actual` : undefined}
        />
      </div>

      <Card title="Camino a la meta">
        <div className="mb-2 flex items-baseline justify-between text-sm">
          <span className="num font-semibold text-blue-400">{formatARS(proj.totalARS)}</span>
          <span className="num text-slate-500">{formatARS(proj.target)}</span>
        </div>
        <ProgressBar value={proj.progress} milestones={proj.milestones} target={proj.target} />
        <div className="mt-3 flex flex-wrap gap-x-5 gap-y-1.5 text-xs">
          {proj.milestones.map((m) => {
            const done = proj.totalARS >= m.value
            return (
              <span key={m.value} className={done ? 'text-emerald-400' : 'text-slate-500'}>
                {done ? '✓' : '○'} {m.label} · <span className="num">{formatARS(m.value)}</span>
              </span>
            )
          })}
        </div>
      </Card>

      <div className="grid grid-cols-1 gap-4 xl:grid-cols-2">
        <ProgressChart
          history={proj.history}
          scenario={proj.current}
          milestones={proj.milestones}
          target={proj.target}
        />
        <DistributionPie
          byKeyARS={proj.byKeyARS}
          balances={balances}
          total={proj.totalARS}
          rate={rate}
          targetDistribution={settings.distribution}
        />
        <HistoryChart contributions={contributions} />
        <ProjectionChart
          scenarios={proj.scenarios}
          milestones={proj.milestones}
          target={proj.target}
          includeYields={includeYields}
          onToggleYields={onToggleYields}
        />
      </div>

      {Math.abs(proj.reconciliation.totalARS) > 1 && (
        <Card title="Conciliación saldos vs. ledger">
          <p className="text-sm text-slate-400">
            Tus saldos reales están{' '}
            <span className={`num font-semibold ${proj.reconciliation.totalARS >= 0 ? 'text-emerald-400' : 'text-amber-400'}`}>
              {formatARS(Math.abs(proj.reconciliation.totalARS))}
            </span>{' '}
            {proj.reconciliation.totalARS >= 0 ? 'por encima' : 'por debajo'} de la suma de los aportes registrados. La
            diferencia corresponde a rendimientos devengados o ajustes manuales de saldo.
          </p>
        </Card>
      )}
    </div>
  )
}
