import { useCallback, useEffect, useState } from 'react'
import { api } from '../utils/api.js'

/**
 * Inflación por categoría: la proyección del backend ya trae, por categoría, la tendencia propia, la tasa
 * que fijaste vos y la que se usa. Acá solo se pide y se dispara lo que decide el usuario (fijar / quitar una tasa).
 */
export function useInflation(months = 12) {
  const [state, setState] = useState({ data: null, error: null, loading: true })
  const [tick, setTick] = useState(0)
  const reload = useCallback(() => setTick((t) => t + 1), [])

  useEffect(() => {
    let off = false
    api(`/inflation/projection?months=${months}`)
      .then((j) => !off && setState({ data: j.data, error: null, loading: false }))
      .catch((e) => !off && setState({ data: null, error: e.message, loading: false }))
    return () => {
      off = true
    }
  }, [months, tick])

  /** annualPercent: 30 = 30% anual (puede ser negativa). */
  const setRate = useCallback(async ({ category_id, currency }, annualPercent, note) => {
    await api('/inflation/overrides', {
      method: 'PUT',
      body: { category_id, currency, annual_percent: annualPercent, ...(note ? { note } : {}) },
    })
    reload()
  }, [reload])

  const clearRate = useCallback(async ({ category_id, currency }) => {
    await api('/inflation/overrides', { method: 'DELETE', body: { category_id, currency } })
    reload()
  }, [reload])

  return { ...state, setRate, clearRate, reload }
}
