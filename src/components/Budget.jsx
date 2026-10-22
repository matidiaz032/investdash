import React, { useCallback, useState } from 'react'
import Overview from './Overview.jsx'
import Transactions from './Transactions.jsx'
import Categories from './Categories.jsx'
import Commitments from './Commitments.jsx'
import Income from './Income.jsx'
import Statements from './Statements.jsx'
import SavingsView from './SavingsView.jsx'
import MonthHistory from './MonthHistory.jsx'
import Inflation from './Inflation.jsx'

/**
 * Presupuesto: todo lo que se gestiona del día a día. Cada pantalla edita lo MISMO que expone la API del backend
 * (movimientos, categorías y reglas, compromisos, cobros, tarjetas, ahorro, cotización); acá no hay nada que
 * solo se pueda hacer por consola.
 */
const VIEWS = [
  { key: 'resumen', label: 'Resumen' },
  { key: 'movimientos', label: 'Movimientos' },
  { key: 'categorias', label: 'Categorías' },
  { key: 'compromisos', label: 'Compromisos' },
  { key: 'ingreso', label: 'Ingreso y cotización' },
  { key: 'tarjetas', label: 'Tarjetas' },
  { key: 'ahorro', label: 'Ahorro' },
  { key: 'historial', label: 'Historial' },
  { key: 'inflacion', label: 'Inflación' },
]

export default function Budget() {
  const [view, setView] = useState('resumen')
  // Navegación entre pantallas con contexto: p. ej. desde una categoría del resumen a sus movimientos.
  const [ctx, setCtx] = useState({})
  const go = useCallback((next, params = {}) => {
    setCtx(params)
    setView(next)
    window.scrollTo({ top: 0 })
  }, [])

  return (
    <div className="space-y-6">
      <nav className="-mx-4 overflow-x-auto px-4 sm:mx-0 sm:px-0" aria-label="Presupuesto">
        <div className="flex gap-1">
          {VIEWS.map((v) => (
            <button key={v.key} type="button" onClick={() => go(v.key)} className={`tab ${view === v.key ? 'tab-active' : ''}`}>
              {v.label}
            </button>
          ))}
        </div>
      </nav>

      {view === 'resumen' && <Overview go={go} />}
      {view === 'movimientos' && <Transactions key={JSON.stringify(ctx)} initial={ctx} />}
      {view === 'categorias' && <Categories initial={ctx} go={go} />}
      {view === 'compromisos' && <Commitments />}
      {view === 'ingreso' && <Income />}
      {view === 'tarjetas' && <Statements go={go} />}
      {view === 'ahorro' && <SavingsView />}
      {view === 'historial' && <MonthHistory />}
      {view === 'inflacion' && <Inflation />}
    </div>
  )
}
