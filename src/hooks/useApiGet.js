import { useCallback, useEffect, useState } from 'react'
import { api } from '../utils/api.js'

/**
 * GET con estado { data, meta, error, loading } y `reload()`. Si `path` es null no pide nada.
 * Mientras recarga conserva el dato anterior (la pantalla no parpadea).
 */
export function useApiGet(path) {
  const [state, setState] = useState({ data: null, meta: null, error: null, loading: path != null })
  const [tick, setTick] = useState(0)
  const reload = useCallback(() => setTick((t) => t + 1), [])

  useEffect(() => {
    if (path == null) return undefined
    let off = false
    setState((s) => ({ ...s, loading: true }))
    api(path)
      .then((j) => !off && setState({ data: j.data, meta: j.meta ?? null, error: null, loading: false }))
      .catch((e) => !off && setState((s) => ({ ...s, error: e.message, loading: false })))
    return () => {
      off = true
    }
  }, [path, tick])

  return { ...state, reload }
}
