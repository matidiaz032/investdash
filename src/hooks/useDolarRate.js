import { useCallback, useEffect, useRef, useState } from 'react'
import { FALLBACK_RATE } from '../utils/constants.js'
import { api } from '../utils/api.js'
import { parseNumberInput } from '../utils/formatters.js'

const MANUAL_KEY = 'investdash.manualRate'

const EMPTY = { cripto: null, mep: null, blue: null, oficial: null }

function num(v) {
  if (typeof v === 'number') return Number.isFinite(v) ? v : null
  const n = parseNumberInput(v)
  return Number.isFinite(n) && n > 0 ? n : null
}

function quote(compra, venta) {
  const c = num(compra)
  const v = num(venta)
  if (c == null && v == null) return null
  return { compra: c ?? v, venta: v ?? c }
}

/** Normaliza la respuesta de dolarito.ar (objeto con claves por tipo de dólar). */
function parseDolarito(data) {
  if (!data || typeof data !== 'object') return null
  const pick = (...names) => {
    for (const n of names) {
      const entry = data[n]
      if (entry && typeof entry === 'object') {
        const q = quote(entry.buy ?? entry.compra ?? entry.value, entry.sell ?? entry.venta ?? entry.value)
        if (q) return q
      }
    }
    return null
  }
  const out = {
    cripto: pick('cripto', 'crypto', 'bitcoin'),
    mep: pick('mep', 'bolsa', 'dolarBolsa'),
    blue: pick('informal', 'blue'),
    oficial: pick('oficial', 'nacion', 'bna'),
  }
  return Object.values(out).some(Boolean) ? out : null
}

/** Normaliza la respuesta de dolarapi.com (array de casas). */
function parseDolarApi(data) {
  if (!Array.isArray(data)) return null
  const byCasa = Object.fromEntries(data.map((d) => [d.casa, d]))
  const q = (casa) => (byCasa[casa] ? quote(byCasa[casa].compra, byCasa[casa].venta) : null)
  const out = {
    cripto: q('cripto'),
    mep: q('bolsa'),
    blue: q('blue'),
    oficial: q('oficial'),
  }
  if (!Object.values(out).some(Boolean)) return null
  const ts = data.find((d) => d.fechaActualizacion)?.fechaActualizacion
  return { ...out, updatedAt: ts }
}

const SOURCES = [
  { name: 'dolarito.ar', url: '/api/dolarito', parse: parseDolarito },
  { name: 'dolarapi.com', url: 'https://dolarapi.com/v1/dolares', parse: parseDolarApi },
]

/**
 * Cotizaciones del dólar.
 *  - `rate` (la que usan los cálculos del fondo) sale del BACKEND: es la misma que usa la pantalla Mes
 *    (manual de Prex u oficial de compra, la más reciente). Cargarla o quitarla acá la guarda en el backend.
 *  - `quotes` (cripto, MEP, blue, oficial) son referencia de mercado que se consulta desde el navegador.
 * Si el backend no tiene cotización, se cae a la de mercado y, en último caso, a FALLBACK_RATE.
 */
export function useDolarRate() {
  const [quotes, setQuotes] = useState(EMPTY)
  const [source, setSource] = useState(null)
  const [status, setStatus] = useState('loading') // loading | ok | error
  const [error, setError] = useState(null)
  const [updatedAt, setUpdatedAt] = useState(null)
  const [backend, setBackend] = useState(null) // { buy, sell, source: manual|official, date }
  const abortRef = useRef(null)

  const loadBackend = useCallback(async () => {
    try {
      setBackend((await api('/fx')).data)
    } catch {
      setBackend(null)
    }
  }, [])

  const refresh = useCallback(async () => {
    abortRef.current?.abort()
    const ctrl = new AbortController()
    abortRef.current = ctrl
    setStatus('loading')
    setError(null)

    // La oficial también se actualiza en el backend (si falla, se sigue con la que haya).
    await api('/fx/refresh', { method: 'POST' }).catch(() => null)
    await loadBackend()

    const failures = []
    for (const src of SOURCES) {
      try {
        const res = await fetch(src.url, { signal: ctrl.signal, headers: { Accept: 'application/json' } })
        if (!res.ok) throw new Error(`HTTP ${res.status}`)
        const json = await res.json()
        const parsed = src.parse(json)
        if (!parsed) throw new Error('respuesta sin cotizaciones reconocibles')
        if (ctrl.signal.aborted) return
        setQuotes({ cripto: parsed.cripto, mep: parsed.mep, blue: parsed.blue, oficial: parsed.oficial })
        setSource(src.name)
        setUpdatedAt(parsed.updatedAt || new Date().toISOString())
        setStatus('ok')
        return
      } catch (err) {
        if (err.name === 'AbortError') return
        failures.push(`${src.name}: ${err.message}`)
      }
    }

    if (ctrl.signal.aborted) return
    setError(failures.join(' · '))
    setStatus('error')
  }, [loadBackend])

  useEffect(() => {
    // La manual vieja del navegador ya no se usa: la fuente es el backend.
    try {
      localStorage.removeItem(MANUAL_KEY)
    } catch {
      /* sin almacenamiento: no hay nada que limpiar */
    }
    loadBackend()
    refresh()
    return () => abortRef.current?.abort()
  }, [refresh, loadBackend])

  /** value: número (guarda la manual de hoy en el backend) o null (quita la manual de hoy). Lanza error si el backend rechaza. */
  const setManualRate = useCallback(async (value) => {
    if (value == null) {
      await api('/fx/manual', { method: 'DELETE' }).catch((e) => {
        if (e.status !== 404) throw e
      })
    } else {
      const n = num(value)
      if (n == null) throw new Error('Cotización inválida.')
      await api('/fx/manual', { method: 'PUT', body: { rate: n.toFixed(2) } })
    }
    await loadBackend()
  }, [loadBackend])

  const market = quotes.cripto?.venta ?? quotes.mep?.venta ?? quotes.blue?.venta ?? quotes.oficial?.venta ?? null
  const backendRate = backend ? Number(backend.buy) : null
  const rate = backendRate ?? market ?? FALLBACK_RATE
  const rateSource = backendRate != null ? backend.source : market != null ? source : 'fallback'
  const manualRate = backend?.source === 'manual' ? backendRate : null

  return { quotes, rate, rateSource, source, status, error, updatedAt, refresh, manualRate, setManualRate, backend }
}
