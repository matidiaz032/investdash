import React, { useState } from 'react'
import Dashboard from './components/Dashboard.jsx'
import InvestmentForm from './components/InvestmentForm.jsx'
import Calculator from './components/Calculator.jsx'
import HistoryTable from './components/HistoryTable.jsx'
import Settings from './components/Settings.jsx'
import ParkingPlanner from './components/ParkingPlanner.jsx'
import DolarWidget from './components/DolarWidget.jsx'
import Budget from './components/Budget.jsx'
import { useInvestments } from './hooks/useInvestments.js'
import { useDolarRate } from './hooks/useDolarRate.js'
import { useProjections } from './hooks/useProjections.js'
import { Alert } from './components/ui.jsx'
import { formatARS, formatPct } from './utils/formatters.js'
import { useTheme } from './utils/theme.js'

const SYNC_LABEL = {
  loading: { text: 'Sincronizando…', dot: 'bg-slate-600 animate-pulse' },
  saving: { text: 'Guardando…', dot: 'bg-amber-500 animate-pulse' },
  ok: { text: 'Guardado en el backend', dot: 'bg-emerald-500' },
  conflict: { text: 'Guardado en el backend', dot: 'bg-emerald-500' },
  error: { text: 'Error al guardar en el backend', dot: 'bg-red-500' },
  offline: { text: 'Backend sin conexión', dot: 'bg-red-500' },
  empty: { text: 'Backend sin datos del fondo', dot: 'bg-amber-500' },
}

// Dos áreas que conviven pero no se mezclan: el fondo de emergencia y el presupuesto mensual.
const AREAS = [
  { key: 'fondo', label: 'Fondo de emergencia' },
  { key: 'presupuesto', label: 'Presupuesto' },
]

const FUND_TABS = [
  { key: 'dashboard', label: 'Resumen' },
  { key: 'aporte', label: 'Aporte mensual' },
  { key: 'calculadora', label: 'Calculadora' },
  { key: 'parcial', label: 'USD parcial' },
  { key: 'historial', label: 'Historial' },
  { key: 'config', label: 'Configuración' },
]

/** Claro / oscuro / según el sistema. La preferencia queda guardada en el navegador. */
function ThemeToggle() {
  const { mode, setMode } = useTheme()
  const ICON = {
    light: <path d="M12 4V2m0 20v-2M4 12H2m20 0h-2M5.6 5.6 4.2 4.2m15.6 15.6-1.4-1.4M5.6 18.4l-1.4 1.4M19.8 4.2l-1.4 1.4M12 7a5 5 0 100 10 5 5 0 000-10z" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" fill="none" />,
    dark: <path d="M20 14.5A8 8 0 019.5 4 8 8 0 1020 14.5z" stroke="currentColor" strokeWidth="1.8" strokeLinejoin="round" fill="none" />,
    system: <path d="M4 5h16v11H4zM9 20h6M12 16v4" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" fill="none" />,
  }
  const LABEL = { light: 'Claro', dark: 'Oscuro', system: 'Según el sistema' }
  return (
    <div className="inline-flex gap-0.5 rounded-md bg-ink-700 p-0.5" role="group" aria-label="Tema">
      {['light', 'dark', 'system'].map((m) => (
        <button
          key={m}
          type="button"
          title={LABEL[m]}
          aria-label={LABEL[m]}
          aria-pressed={mode === m}
          onClick={() => setMode(m)}
          className={`flex h-8 w-8 items-center justify-center rounded transition ${mode === m ? 'bg-canvas text-slate-100' : 'text-slate-500'}`}
        >
          <svg viewBox="0 0 24 24" className="h-4 w-4" aria-hidden="true">{ICON[m]}</svg>
        </button>
      ))}
    </div>
  )
}

/** Marca: asterisco de 4 rayos (el "spike" de DESIGN.md) + nombre en serif. */
function Wordmark() {
  return (
    <div className="flex items-center gap-2.5">
      <svg viewBox="0 0 24 24" className="h-6 w-6 text-primary" aria-hidden="true" fill="currentColor">
        <path d="M12 1.5l1.9 8.1 8.1 1.9-8.1 1.9L12 21.5l-1.9-8.1L2 11.5l8.1-1.9z" />
      </svg>
      <span className="font-display text-2xl font-medium tracking-tight text-slate-100">InvestDash</span>
    </div>
  )
}

export default function App() {
  const [area, setArea] = useState('presupuesto')
  const [tab, setTab] = useState('dashboard')
  const [includeYields, setIncludeYields] = useState(true)

  const inv = useInvestments()
  const fundBlocked = ['loading', 'offline', 'empty'].includes(inv.sync.status)
  const dolar = useDolarRate()
  const proj = useProjections({
    settings: inv.settings,
    contributions: inv.contributions,
    balances: inv.balances,
    rate: dolar.rate,
    includeYields,
  })
  const sync = SYNC_LABEL[inv.sync.status]

  return (
    <div className="min-h-screen bg-ink-900">
      {/* top-nav: canvas, 64px, hairline inferior */}
      <header className="sticky top-0 z-20 border-b border-ink-600 bg-ink-900/95 backdrop-blur">
        <div className="mx-auto flex min-h-16 max-w-[1200px] flex-wrap items-center justify-between gap-x-4 gap-y-1 px-4 py-2 sm:px-6">
          <Wordmark />
          <nav className="flex items-center gap-1 overflow-x-auto" aria-label="Áreas">
            {AREAS.map((a) => (
              <button key={a.key} type="button" onClick={() => setArea(a.key)} className={`tab ${area === a.key ? 'tab-active' : ''}`}>
                {a.label}
              </button>
            ))}
          </nav>
          <div className="flex items-center gap-4">
            <p className="hidden items-center gap-2 text-xs text-slate-500 md:flex">
              <span className={`inline-block h-1.5 w-1.5 rounded-full ${sync.dot}`} />
              <span title={inv.sync.savedAt ? `Último guardado: ${new Date(inv.sync.savedAt).toLocaleString('es-AR')}` : undefined}>
                {sync.text}
              </span>
            </p>
            <ThemeToggle />
          </div>
        </div>
      </header>

      <main className="mx-auto max-w-[1200px] space-y-6 px-4 py-8 sm:px-6">
        {inv.sync.notice && (
          <div>
            <Alert level="warning" title="Datos actualizados desde otro lado">
              {inv.sync.notice}
            </Alert>
            <button type="button" className="btn-ghost btn-sm mt-2" onClick={inv.dismissNotice}>
              Entendido
            </button>
          </div>
        )}
        {inv.sync.status === 'error' && (
          <Alert level="danger" title="No se pudo guardar en el backend">
            {inv.sync.detail ?? 'El cambio no se guardó. Revisá que el backend (php artisan serve) siga corriendo y recargá.'}
          </Alert>
        )}

        {area === 'presupuesto' && <Budget />}

        {area === 'fondo' && (
          <>
            <div className="flex flex-wrap items-end justify-between gap-4">
              <div>
                <h1 className="text-4xl sm:text-5xl">Fondo de emergencia</h1>
                <p className="mt-1 text-sm text-slate-400">Disponibilidad inmediata y preservación del capital; no es un portfolio de inversión.</p>
              </div>
              <div className="flex items-center gap-6 text-right">
                <div>
                  <p className="label !mb-0">Acumulado</p>
                  <p className="num text-base font-medium text-slate-100">{fundBlocked ? '···' : formatARS(proj.totalARS)}</p>
                </div>
                <div>
                  <p className="label !mb-0">Progreso</p>
                  <p className="num text-base font-medium text-emerald-400">{fundBlocked ? '···' : formatPct(proj.progress, 1)}</p>
                </div>
                <div>
                  <p className="label !mb-0">USD</p>
                  <p className="num text-base font-medium text-slate-100">{dolar.status === 'loading' ? '···' : formatARS(dolar.rate)}</p>
                </div>
              </div>
            </div>

            <nav className="-mx-4 overflow-x-auto px-4 sm:mx-0 sm:px-0" aria-label="Fondo">
              <div className="flex gap-1">
                {FUND_TABS.map((t) => (
                  <button key={t.key} type="button" onClick={() => setTab(t.key)} className={`tab ${tab === t.key ? 'tab-active' : ''}`}>
                    {t.label}
                  </button>
                ))}
              </div>
            </nav>

            {fundBlocked && inv.sync.status !== 'loading' && (
              <Alert level="danger" title={inv.sync.status === 'empty' ? 'El backend no tiene datos del fondo' : 'No hay conexión con el backend'}>
                {inv.sync.status === 'empty'
                  ? inv.sync.detail
                  : 'Levantá el backend con "php artisan serve" (en la carpeta backend) y recargá. Mientras tanto la app no muestra ni guarda datos del fondo.'}
              </Alert>
            )}
            {fundBlocked && inv.sync.status === 'loading' && (
              <div className="rounded-lg border border-dashed border-ink-500 p-8 text-center text-sm text-slate-500">Conectando con el backend…</div>
            )}

            {!fundBlocked && <DolarWidget dolar={dolar} />}

            {!fundBlocked && tab === 'dashboard' && (
              <Dashboard
                proj={proj}
                settings={inv.settings}
                contributions={inv.contributions}
                balances={inv.balances}
                rate={dolar.rate}
                includeYields={includeYields}
                onToggleYields={setIncludeYields}
              />
            )}

            {!fundBlocked && tab === 'aporte' && (
              <InvestmentForm
                settings={inv.settings}
                contributions={inv.contributions}
                balances={inv.balances}
                rate={dolar.rate}
                onAdd={inv.addContribution}
                onGoToHistory={() => setTab('historial')}
              />
            )}

            {!fundBlocked && tab === 'calculadora' && (
              <Calculator settings={inv.settings} balances={inv.balances} rate={dolar.rate} proj={proj} includeYields={includeYields} />
            )}

            {!fundBlocked && tab === 'parcial' && <ParkingPlanner settings={inv.settings} rate={dolar.rate} onUpdateSettings={inv.updateSettings} />}

            {!fundBlocked && tab === 'historial' && <HistoryTable rows={inv.rows} onUpdate={inv.updateContribution} onRemove={inv.removeContribution} />}

            {!fundBlocked && tab === 'config' && (
              <Settings
                settings={inv.settings}
                balances={inv.balances}
                rate={dolar.rate}
                onUpdateSettings={inv.updateSettings}
                onUpdateBalances={inv.updateBalances}
                onClear={inv.clearAll}
              />
            )}
          </>
        )}
      </main>

      {/* footer: superficie oscura que cierra la página */}
      <footer className="mt-16 bg-surface-dark">
        <div className="mx-auto max-w-[1200px] px-4 py-10 text-sm text-on-dark-soft sm:px-6">
          <p className="font-display text-xl text-on-dark">InvestDash</p>
          <p className="mt-2 max-w-2xl">
            Los datos viven en la base del backend (MySQL), no en el navegador. Herramienta de seguimiento personal, no es asesoramiento financiero.
          </p>
        </div>
      </footer>
    </div>
  )
}
