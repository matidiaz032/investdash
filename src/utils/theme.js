import { useSyncExternalStore } from 'react'

/**
 * Tema claro / oscuro. La preferencia ('light' | 'dark' | 'system') se guarda en el navegador y se aplica como la
 * clase `dark` en <html>; los colores salen de variables CSS (index.css), así que ningún componente cambia.
 * Por defecto arranca en oscuro. El script de index.html aplica la clase antes del primer pintado (sin destello).
 */
const KEY = 'investdash.theme'
const listeners = new Set()
const media = typeof window !== 'undefined' && window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null

function readMode() {
  try {
    const v = localStorage.getItem(KEY)
    return v === 'light' || v === 'dark' || v === 'system' ? v : 'dark'
  } catch {
    return 'dark'
  }
}

let mode = readMode()

const resolve = (m) => (m === 'system' ? (media?.matches ? 'dark' : 'light') : m)

function apply() {
  const r = resolve(mode)
  document.documentElement.classList.toggle('dark', r === 'dark')
  document.querySelector('meta[name="theme-color"]')?.setAttribute('content', r === 'dark' ? '#141312' : '#faf9f5')
  // Snapshot nuevo para useSyncExternalStore (debe cambiar de identidad cuando cambia el tema).
  snapshot = { mode, resolved: r }
  listeners.forEach((l) => l())
}

let snapshot = { mode, resolved: resolve(mode) }

export function setThemeMode(next) {
  mode = next
  try {
    localStorage.setItem(KEY, next)
  } catch {
    /* sin almacenamiento: el tema vale solo para esta sesión */
  }
  apply()
}

media?.addEventListener?.('change', () => mode === 'system' && apply())
if (typeof document !== 'undefined') apply()

const subscribe = (cb) => {
  listeners.add(cb)
  return () => listeners.delete(cb)
}

/** { mode, resolved, setMode } — `resolved` es 'light' o 'dark' (lo que realmente se ve). */
export function useTheme() {
  const s = useSyncExternalStore(subscribe, () => snapshot)
  return { ...s, setMode: setThemeMode }
}

const CHART = {
  light: { grid: '#e6dfd8', tick: '#8e8b82', tickStrong: '#77746c', axis: '#c4baa9', cursor: '#e6dfd899', muted: '#8e8b82', ink: '#141413' },
  dark: { grid: '#2e2c28', tick: '#8e8b82', tickStrong: '#a09d96', axis: '#544f49', cursor: '#2e2c2899', muted: '#a09d96', ink: '#faf9f5' },
}

/** Colores de los gráficos (Recharts no lee variables CSS) según el tema vigente. */
export function useChartColors() {
  return CHART[useTheme().resolved]
}
