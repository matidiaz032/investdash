import { INSTRUMENTS, INSTRUMENT_BY_KEY, RULES } from './constants.js'
import { monthLabel, toMonthKey } from './formatters.js'

export const KEYS = INSTRUMENTS.map((i) => i.key)

/** Precio en ARS de una unidad del instrumento (1 para ARS, la cotización para USD/USDT). */
export function unitPrice(key, rate) {
  return INSTRUMENT_BY_KEY[key].currency === 'ARS' ? 1 : Number(rate) || 0
}

/**
 * Reparte un monto en ARS entre los instrumentos según la distribución.
 * Devuelve { [key]: { ars, units } }.
 */
export function allocate(amountARS, distribution, rate) {
  const amount = Number(amountARS) || 0
  const out = {}
  for (const key of KEYS) {
    const pct = Number(distribution?.[key]) || 0
    const ars = amount * pct
    out[key] = { ars, units: ars / (unitPrice(key, rate) || 1) }
  }
  return out
}

/**
 * Reparto con montos fijos cargados a mano, en la moneda nativa de cada
 * instrumento (ARS / USD / USDT). El instrumento `remainderKey` recibe lo que
 * sobra del monto total. Devuelve también la distribución resultante y el
 * excedente si los montos fijos superan el total.
 */
export function allocateManual(amountARS, manualUnits, remainderKey, rate) {
  const amount = Number(amountARS) || 0
  const alloc = {}
  let fixed = 0
  for (const key of KEYS) {
    if (key === remainderKey) continue
    const units = Math.max(Number(manualUnits?.[key]) || 0, 0)
    const ars = units * unitPrice(key, rate)
    alloc[key] = { ars, units }
    fixed += ars
  }
  const rest = amount - fixed
  const restARS = Math.max(rest, 0)
  alloc[remainderKey] = { ars: restARS, units: restARS / (unitPrice(remainderKey, rate) || 1) }
  const distribution = Object.fromEntries(KEYS.map((k) => [k, amount ? alloc[k].ars / amount : 0]))
  return { alloc, distribution, excess: rest < 0 ? -rest : 0 }
}

/** Valor en ARS de un mapa de saldos por instrumento. */
export function balancesToARS(balances, rate) {
  const byKey = {}
  let total = 0
  for (const key of KEYS) {
    const ars = (Number(balances?.[key]) || 0) * unitPrice(key, rate)
    byKey[key] = ars
    total += ars
  }
  return { byKey, total }
}

/** Suma de unidades aportadas por instrumento a lo largo del ledger. */
export function ledgerUnits(contributions) {
  const out = Object.fromEntries(KEYS.map((k) => [k, 0]))
  for (const c of contributions) {
    for (const key of KEYS) out[key] += Number(c.alloc?.[key]?.units) || 0
  }
  return out
}

/**
 * Diferencia entre los saldos reales y lo que suma el ledger.
 * Positiva = rendimientos devengados o ajustes manuales.
 */
export function reconciliation(contributions, balances, rate) {
  const led = ledgerUnits(contributions)
  const byKey = {}
  let totalARS = 0
  for (const key of KEYS) {
    const delta = (Number(balances?.[key]) || 0) - led[key]
    byKey[key] = delta
    totalARS += delta * unitPrice(key, rate)
  }
  return { byKey, totalARS }
}

/** Rendimiento anual ponderado por la distribución. */
export function blendedYield(distribution, yields) {
  let sum = 0
  let weight = 0
  for (const key of KEYS) {
    const w = Number(distribution?.[key]) || 0
    sum += w * (Number(yields?.[key]) || 0)
    weight += w
  }
  return weight ? sum / weight : 0
}

/** Rendimiento ponderado considerando solo los instrumentos en moneda dura. */
export function blendedYieldUSD(distribution, yields) {
  let sum = 0
  let weight = 0
  for (const key of KEYS) {
    if (INSTRUMENT_BY_KEY[key].currency === 'ARS') continue
    const w = Number(distribution?.[key]) || 0
    sum += w * (Number(yields?.[key]) || 0)
    weight += w
  }
  return weight ? sum / weight : 0
}

/** Hitos del fondo, ordenados y sin duplicados. */
export function buildMilestones(settings) {
  const me = Number(settings.monthly_expenses) || 0
  const target = Number(settings.target_ars) || 0
  const raw = [
    { value: me, label: '1 mes de gastos' },
    { value: 1_000_000, label: '$1.000.000' },
    { value: me * 2, label: '2 meses de gastos' },
    { value: target, label: 'Meta del fondo' },
  ]
  const seen = new Set()
  return raw
    .filter((m) => m.value > 0)
    .sort((a, b) => a.value - b.value)
    .filter((m) => {
      const k = Math.round(m.value)
      if (seen.has(k)) return false
      seen.add(k)
      return true
    })
}

/** Promedio mensual de aportes sobre los últimos n meses registrados. */
export function monthlyAverage(contributions, n = 3) {
  if (!contributions.length) return 0
  const sorted = [...contributions].sort((a, b) => a.date.localeCompare(b.date))
  const slice = sorted.slice(-n)
  const sum = slice.reduce((acc, c) => acc + (Number(c.amount) || 0), 0)
  return sum / slice.length
}

function addMonths(monthKey, n) {
  const [y, m] = monthKey.split('-').map(Number)
  const d = new Date(Date.UTC(y, m - 1 + n, 1))
  return `${d.getUTCFullYear()}-${String(d.getUTCMonth() + 1).padStart(2, '0')}`
}

/**
 * Serie histórica del fondo: unidades acumuladas por mes valuadas a la
 * cotización actual, para que el último punto empalme con el saldo real.
 */
export function historicalSeries(contributions, balances, rate) {
  const sorted = [...contributions].sort((a, b) => a.date.localeCompare(b.date))
  const running = Object.fromEntries(KEYS.map((k) => [k, 0]))
  const byMonth = new Map()

  for (const c of sorted) {
    for (const key of KEYS) running[key] += Number(c.alloc?.[key]?.units) || 0
    const mk = toMonthKey(c.date)
    const point = {
      monthKey: mk,
      label: monthLabel(mk, { short: true }),
      contributed: (byMonth.get(mk)?.contributed || 0) + (Number(c.amount) || 0),
      byKey: { ...running },
    }
    byMonth.set(mk, point)
  }

  const points = [...byMonth.values()]
  if (!points.length) return []

  // El último punto absorbe rendimientos/ajustes para cerrar contra el saldo real.
  const adj = reconciliation(contributions, balances, rate).byKey
  const last = points[points.length - 1]
  for (const key of KEYS) last.byKey[key] += adj[key]

  return points.map((p) => {
    const byKeyARS = {}
    let total = 0
    for (const key of KEYS) {
      const v = p.byKey[key] * unitPrice(key, rate)
      byKeyARS[key] = v
      total += v
    }
    return { ...p, byKeyARS, total, real: total }
  })
}

/**
 * Proyecta el fondo mes a mes desde los saldos actuales.
 * Los rendimientos se aplican sobre las unidades de cada instrumento y se
 * valúan a cotización constante (escenario conservador: no asume salto del dólar).
 */
export function projectSeries({
  balances,
  settings,
  monthlyContribution,
  rate,
  includeYields = true,
  maxMonths = 120,
  startMonth,
}) {
  const target = Number(settings.target_ars) || 0
  const dist = settings.distribution
  const yields = settings.yields
  const units = Object.fromEntries(KEYS.map((k) => [k, Number(balances?.[k]) || 0]))
  const start = startMonth || toMonthKey(new Date().toISOString())
  const contribution = Number(monthlyContribution) || 0

  const points = []
  let reachedAt = null
  let contributedTotal = 0

  const valueOf = () => KEYS.reduce((acc, k) => acc + units[k] * unitPrice(k, rate), 0)

  points.push({ monthKey: start, label: monthLabel(start, { short: true }), monthIndex: 0, total: valueOf(), contributed: 0 })

  for (let i = 1; i <= maxMonths; i++) {
    if (includeYields) {
      for (const key of KEYS) units[key] *= 1 + (Number(yields?.[key]) || 0) / 12
    }
    if (contribution > 0) {
      const alloc = allocate(contribution, dist, rate)
      for (const key of KEYS) units[key] += alloc[key].units
      contributedTotal += contribution
    }
    const total = valueOf()
    const mk = addMonths(start, i)
    points.push({
      monthKey: mk,
      label: monthLabel(mk, { short: true }),
      monthIndex: i,
      total,
      contributed: contributedTotal,
      byKey: { ...units },
    })
    if (reachedAt === null && total >= target && target > 0) reachedAt = { monthIndex: i, monthKey: mk }
    if (reachedAt && i >= reachedAt.monthIndex + 2) break
    if (contribution <= 0 && !includeYields) break
  }

  return { points, reachedAt, monthsToTarget: reachedAt ? reachedAt.monthIndex : null }
}

/** Mes en que un escenario alcanza un hito determinado. */
export function monthForMilestone(points, value) {
  const hit = points.find((p) => p.total >= value)
  return hit ? hit.monthKey : null
}

/**
 * Reglas de negocio de la UI. Devuelve una lista de alertas tipadas.
 * `level`: 'warning' | 'info' | 'success'
 */
export function evaluateAlerts({ amountToInvest, alloc, monthsRemaining, rate, currentDcpUsd = 0 }) {
  const alerts = []
  const dcpUsd = alloc?.dolar_corto_plazo?.units ?? 0
  // El mínimo se evalúa sobre la tenencia resultante: saldo actual + lo que se suma este mes.
  const dcpAfter = (Number(currentDcpUsd) || 0) + dcpUsd

  if (amountToInvest > 0 && dcpUsd > 0 && dcpAfter < RULES.min_dcp_usd) {
    const faltanUsd = RULES.min_dcp_usd - dcpAfter
    alerts.push({
      id: 'dcp-min',
      level: 'warning',
      title: 'Dólar Corto Plazo no alcanza el mínimo de 100 USD',
      body: `Con este aporte quedás en ${dcpAfter.toFixed(1)} USD y faltan ${faltanUsd.toFixed(1)} USD (≈ $${Math.round(
        faltanUsd * (Number(rate) || 0)
      ).toLocaleString('es-AR')}). Considerá reasignar desde USDT para completar la suscripción.`,
    })
  }

  if (amountToInvest > 0 && amountToInvest < RULES.min_three_layers_ars) {
    alerts.push({
      id: 'three-layers',
      level: 'info',
      title: 'Con este monto es difícil mantener las 3 capas',
      body: 'Priorizá Money Market Pesos este mes y acumulá para entrar al Dólar Corto Plazo el mes que viene.',
    })
  }

  if (monthsRemaining != null && monthsRemaining > RULES.slow_pace_months) {
    alerts.push({
      id: 'pace',
      level: 'warning',
      title: `Al ritmo actual tardás ${Math.round(monthsRemaining)} meses (más de 2 años)`,
      body: 'Considerá aumentar el aporte mensual o revisar la meta para acortar el plazo.',
    })
  }

  return alerts
}

/** Cuántos meses de gastos cubre el fondo hoy. */
export function monthsOfCoverage(totalARS, monthlyExpenses) {
  const me = Number(monthlyExpenses) || 0
  return me ? (Number(totalARS) || 0) / me : 0
}

/** Convierte contribuciones a filas planas para CSV / tabla. */
export function contributionsToRows(contributions) {
  return [...contributions]
    .sort((a, b) => a.date.localeCompare(b.date))
    .map((c, idx, arr) => {
      const runningTotal = arr.slice(0, idx + 1).reduce((acc, x) => acc + (Number(x.amount) || 0), 0)
      return { ...c, runningTotal }
    })
}
