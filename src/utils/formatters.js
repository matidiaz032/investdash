const arsFmt = new Intl.NumberFormat('es-AR', {
  minimumFractionDigits: 0,
  maximumFractionDigits: 0,
})
const arsFmt2 = new Intl.NumberFormat('es-AR', {
  minimumFractionDigits: 2,
  maximumFractionDigits: 2,
})

export function formatARS(value, { decimals = 0, sign = true } = {}) {
  const n = Number(value) || 0
  const abs = Math.abs(n)
  const body = decimals ? arsFmt2.format(abs) : arsFmt.format(Math.round(abs))
  const minus = n < 0 && (decimals ? abs >= 0.005 : Math.round(abs) > 0) ? '-' : ''
  return sign ? `${minus}$${body}` : `${minus}${body}`
}

export function formatUSD(value, { decimals = 2, symbol = 'US$' } = {}) {
  const n = Number(value) || 0
  const fmt = new Intl.NumberFormat('es-AR', {
    minimumFractionDigits: decimals,
    maximumFractionDigits: decimals,
  })
  return `${symbol}${fmt.format(n)}`
}

export function formatUnits(value, currency) {
  if (currency === 'ARS') return formatARS(value)
  if (currency === 'USDT') return `${new Intl.NumberFormat('es-AR', { maximumFractionDigits: 2 }).format(Number(value) || 0)} USDT`
  return formatUSD(value)
}

/** Abrevia montos grandes para ejes de gráficos: 2850000 -> "$2,85 M" */
export function formatCompactARS(value) {
  const n = Number(value) || 0
  const abs = Math.abs(n)
  if (abs >= 1_000_000) return `$${new Intl.NumberFormat('es-AR', { maximumFractionDigits: 2 }).format(n / 1_000_000)} M`
  if (abs >= 1_000) return `$${new Intl.NumberFormat('es-AR', { maximumFractionDigits: 0 }).format(n / 1_000)} K`
  return `$${arsFmt.format(n)}`
}

export function formatPct(value, decimals = 1) {
  const n = (Number(value) || 0) * 100
  return `${new Intl.NumberFormat('es-AR', {
    minimumFractionDigits: decimals,
    maximumFractionDigits: decimals,
  }).format(n)}%`
}

const MONTHS_ES = [
  'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio',
  'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre',
]
const MONTHS_ES_SHORT = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic']

/** "2026-08" o "2026-08-10" -> "Agosto 2026" */
export function monthLabel(iso, { short = false } = {}) {
  if (!iso) return ''
  const [y, m] = String(iso).split('-')
  const idx = Number(m) - 1
  const names = short ? MONTHS_ES_SHORT : MONTHS_ES
  if (idx < 0 || idx > 11) return iso
  return `${names[idx]} ${y}`
}

/** "2026-08-10" -> "10/08/2026" */
export function formatDate(iso) {
  if (!iso) return ''
  const [y, m, d] = String(iso).split('-')
  return d ? `${d}/${m}/${y}` : `${m}/${y}`
}

export function toMonthKey(iso) {
  return String(iso || '').slice(0, 7)
}

export function todayISO() {
  const d = new Date()
  const pad = (n) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}

/**
 * Parsea entrada numérica en formato argentino ("1.234.567,89") o plano
 * ("1234567.89"). Devuelve NaN si no hay número válido.
 */
export function parseNumberInput(raw) {
  if (typeof raw === 'number') return raw
  if (raw == null) return NaN
  let s = String(raw).trim().replace(/\s|\$|US\$/g, '')
  if (!s) return NaN
  const hasComma = s.includes(',')
  const hasDot = s.includes('.')
  if (hasComma && hasDot) {
    // El último separador que aparece es el decimal.
    s = s.lastIndexOf(',') > s.lastIndexOf('.') ? s.replace(/\./g, '').replace(',', '.') : s.replace(/,/g, '')
  } else if (hasComma) {
    s = s.replace(',', '.')
  } else if (hasDot) {
    // "1.500" con 3 dígitos después del punto = separador de miles.
    if (/^\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, '')
  }
  const n = Number(s)
  return Number.isFinite(n) ? n : NaN
}
