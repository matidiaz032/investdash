import { useMemo } from 'react'
import {
  balancesToARS,
  blendedYield,
  blendedYieldUSD,
  buildMilestones,
  historicalSeries,
  monthlyAverage,
  monthsOfCoverage,
  projectSeries,
  reconciliation,
} from '../utils/calculations.js'
import { toMonthKey, todayISO } from '../utils/formatters.js'

export const SCENARIOS = [
  { key: 'min', label: 'Mínimo', amount: 100000, color: '#8e8b82' },
  { key: 'actual', label: 'Ritmo actual', amount: null, color: '#cc785c' },
  { key: 'opt', label: 'Optimista', amount: 300000, color: '#3f9c8a' },
]

export function useProjections({ settings, contributions, balances, rate, includeYields = true }) {
  return useMemo(() => {
    const { byKey, total } = balancesToARS(balances, rate)
    const target = Number(settings.target_ars) || 0
    const progress = target ? Math.min(total / target, 1) : 0
    const remaining = Math.max(target - total, 0)

    const avg = monthlyAverage(contributions, 3)
    const milestones = buildMilestones(settings)
    const nextMilestone = milestones.find((m) => m.value > total) || null

    const startMonth = toMonthKey(todayISO())

    const scenarios = SCENARIOS.map((s) => {
      const amount = s.amount ?? Math.round(avg)
      const result = projectSeries({
        balances,
        settings,
        monthlyContribution: amount,
        rate,
        includeYields,
        startMonth,
      })
      return { ...s, amount, ...result }
    })

    const current = scenarios.find((s) => s.key === 'actual')

    // Meses restantes al ritmo actual, ignorando rendimientos (cálculo lineal simple).
    const monthsRemainingLinear = avg > 0 ? remaining / avg : null

    const history = historicalSeries(contributions, balances, rate)
    const recon = reconciliation(contributions, balances, rate)

    return {
      totalARS: total,
      totalUSD: rate ? total / rate : 0,
      byKeyARS: byKey,
      target,
      progress,
      remaining,
      monthlyAvg: avg,
      milestones,
      nextMilestone,
      scenarios,
      current,
      monthsToTarget: current?.monthsToTarget ?? null,
      monthsRemainingLinear,
      coverage: monthsOfCoverage(total, settings.monthly_expenses),
      history,
      reconciliation: recon,
      blended: blendedYield(settings.distribution, settings.yields),
      blendedUSD: blendedYieldUSD(settings.distribution, settings.yields),
      startMonth,
    }
  }, [settings, contributions, balances, rate, includeYields])
}
