import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { DEFAULT_SETTINGS, SEED_DATA } from '../utils/constants.js'
import { KEYS, contributionsToRows, ledgerUnits } from '../utils/calculations.js'

const STORE_URL = '/api/v1/fund/state'

function initialState() {
  return {
    version: 1,
    settings: { ...DEFAULT_SETTINGS },
    contributions: SEED_DATA.contributions.map((c) => ({ ...c })),
    balances: { ...SEED_DATA.balances },
  }
}

function normalize(parsed) {
  return {
    version: 1,
    settings: {
      ...DEFAULT_SETTINGS,
      ...parsed?.settings,
      distribution: { ...DEFAULT_SETTINGS.distribution, ...parsed?.settings?.distribution },
      yields: { ...DEFAULT_SETTINGS.yields, ...parsed?.settings?.yields },
    },
    contributions: Array.isArray(parsed?.contributions) ? parsed.contributions : [],
    balances: { ...SEED_DATA.balances, ...parsed?.balances },
  }
}

/**
 * Fuente de verdad: la base del backend Laravel (GET/PUT /api/v1/fund/state, con control de revisión).
 * Ya no hay caché en localStorage ni archivo JSON: una copia local desactualizada fue justo lo que hizo
 * perder el historial. Mientras el backend no responda, la app NO muestra datos de ejemplo ni deja editar
 * (status 'loading' | 'offline' | 'empty'); el estado de arranque es solo un marcador que nunca se guarda.
 */
export function useInvestments() {
  const [state, setState] = useState(initialState)
  const [sync, setSync] = useState({ status: 'loading', savedAt: null, notice: null, detail: null })
  const revRef = useRef(0)
  const syncedRef = useRef(null) // JSON del último estado que coincide con el servidor
  const readyRef = useRef(false)

  const adopt = useCallback((store, status = 'ok', notice = null) => {
    const next = normalize(store.state)
    revRef.current = store.rev
    syncedRef.current = JSON.stringify(next)
    setState(next)
    setSync({ status, savedAt: store.updated_at ?? null, notice, detail: null })
  }, [])

  // Carga inicial: lo que diga el backend manda.
  useEffect(() => {
    let cancelled = false
    ;(async () => {
      try {
        const res = await fetch(STORE_URL, { headers: { Accept: 'application/json' } })
        if (cancelled) return
        if (res.ok) {
          adopt((await res.json()).data)
          readyRef.current = true
        } else if (res.status === 404) {
          const j = await res.json().catch(() => ({}))
          setSync({ status: 'empty', savedAt: null, notice: null, detail: j.message ?? null })
        } else {
          throw new Error(`HTTP ${res.status}`)
        }
      } catch {
        if (!cancelled) setSync({ status: 'offline', savedAt: null, notice: null, detail: null })
      }
    })()
    return () => {
      cancelled = true
    }
  }, [adopt])

  // Guardado en el backend, con debounce.
  useEffect(() => {
    if (!readyRef.current) return undefined
    const json = JSON.stringify(state)
    if (json === syncedRef.current) return undefined
    const t = setTimeout(async () => {
      setSync((s) => ({ ...s, status: 'saving' }))
      try {
        const res = await fetch(STORE_URL, {
          method: 'PUT',
          headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
          body: JSON.stringify({ rev: revRef.current, state }),
        })
        if (res.status === 409) {
          // Otra pestaña o navegador guardó antes: se descarta el cambio local y se adopta lo nuevo.
          adopt(
            (await res.json()).data,
            'conflict',
            'Los datos se habían actualizado desde otra pestaña o navegador. Se recargó la versión más nueva; repetí el último cambio si no lo ves.'
          )
          return
        }
        if (res.status === 422) {
          const j = await res.json().catch(() => ({}))
          setSync((s) => ({ ...s, status: 'error', detail: j.message ?? 'El backend rechazó el cambio.' }))
          return
        }
        if (!res.ok) throw new Error(`HTTP ${res.status}`)
        const j = (await res.json()).data
        revRef.current = j.rev
        syncedRef.current = json
        setSync({ status: 'ok', savedAt: j.updated_at, notice: null, detail: null })
      } catch {
        setSync((s) => ({ ...s, status: 'error', detail: null }))
      }
    }, 400)
    return () => clearTimeout(t)
  }, [state, adopt])

  const dismissNotice = useCallback(() => setSync((s) => ({ ...s, notice: null })), [])

  const addContribution = useCallback((entry) => {
    setState((s) => {
      const id = Date.now()
      const balances = { ...s.balances }
      for (const key of KEYS) balances[key] = (Number(balances[key]) || 0) + (Number(entry.alloc?.[key]?.units) || 0)
      return { ...s, contributions: [...s.contributions, { ...entry, id }], balances }
    })
  }, [])

  const updateContribution = useCallback((id, patch) => {
    setState((s) => {
      const prev = s.contributions.find((c) => c.id === id)
      if (!prev) return s
      const next = { ...prev, ...patch }
      const balances = { ...s.balances }
      // El saldo se mueve por el delta de unidades para no perder los rendimientos ya devengados.
      for (const key of KEYS) {
        const before = Number(prev.alloc?.[key]?.units) || 0
        const after = Number(next.alloc?.[key]?.units) || 0
        balances[key] = (Number(balances[key]) || 0) + (after - before)
      }
      return { ...s, contributions: s.contributions.map((c) => (c.id === id ? next : c)), balances }
    })
  }, [])

  const removeContribution = useCallback((id) => {
    setState((s) => {
      const prev = s.contributions.find((c) => c.id === id)
      if (!prev) return s
      const balances = { ...s.balances }
      for (const key of KEYS) balances[key] = (Number(balances[key]) || 0) - (Number(prev.alloc?.[key]?.units) || 0)
      return { ...s, contributions: s.contributions.filter((c) => c.id !== id), balances }
    })
  }, [])

  const updateSettings = useCallback((patch) => {
    setState((s) => ({ ...s, settings: { ...s.settings, ...patch } }))
  }, [])

  const updateBalances = useCallback((patch) => {
    setState((s) => ({ ...s, balances: { ...s.balances, ...patch } }))
  }, [])

  const clearAll = useCallback(() => {
    setState({ version: 1, settings: { ...DEFAULT_SETTINGS }, contributions: [], balances: Object.fromEntries(KEYS.map((k) => [k, 0])) })
  }, [])

  const rows = useMemo(() => contributionsToRows(state.contributions), [state.contributions])
  const ledger = useMemo(() => ledgerUnits(state.contributions), [state.contributions])

  return {
    settings: state.settings,
    contributions: state.contributions,
    balances: state.balances,
    rows,
    ledger,
    sync,
    dismissNotice,
    addContribution,
    updateContribution,
    removeContribution,
    updateSettings,
    updateBalances,
    clearAll,
  }
}
