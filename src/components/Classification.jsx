import React, { useState } from 'react'
import { Alert, Card, EmptyState } from './ui.jsx'
import { amount } from '../utils/api.js'
import { formatARS, formatUSD, formatPct } from '../utils/formatters.js'

const KINDS = [
  { key: 'committed', label: 'Compr.', hint: 'Monto exacto y conocido: servicios, cuotas, resúmenes' },
  { key: 'essential', label: 'Esencial', hint: 'Todos los meses, monto variable: súper, farmacia, transporte' },
  { key: 'occasional', label: 'Ocasional', hint: 'De a ratos: casa, materiales, electrodomésticos' },
  { key: 'discretionary', label: 'Gustos', hint: 'Lo primero que se recorta: extra food, ropa, regalos' },
  { key: 'excluded', label: 'Excluir', hint: 'No es consumo (ahorro, inversión)' },
]
const KIND_LABEL = { committed: 'comprometido', essential: 'esencial', occasional: 'ocasional', discretionary: 'gustos', excluded: 'excluir' }
const SHOWN = 12

function Item({ item, onMark }) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState(null)
  const isConcept = item.scope === 'concept'
  const ev = item.evidence
  const suggested = item.suggestion?.kind

  const mark = async (kind) => {
    setBusy(true)
    setError(null)
    try {
      await onMark(item, kind)
    } catch (e) {
      setError(e.message)
      setBusy(false)
    }
  }

  const avg = isConcept ? amount(ev.average_monthly) : null
  const money = (v) => (item.currency === 'USD' || item.currency === 'USDT' ? formatUSD(v) : formatARS(v))

  return (
    <li className="rounded-lg border border-ink-600 bg-ink-700/40 p-3">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div className="min-w-0">
          <p className="truncate text-sm font-medium text-slate-100">
            {item.category.name}
            {isConcept && <span className="text-slate-500"> › </span>}
            {isConcept && item.concept.sample}
          </p>
          <p className="num mt-0.5 text-xs text-slate-500">
            {isConcept
              ? `${ev.months_present}/${ev.window_months} meses · prom. ${money(avg)}/mes · variación ${formatPct(ev.variation, 0)}`
              : `${ev.transactions} movimientos`}
          </p>
          {suggested && (
            <p className="mt-0.5 text-xs text-sky-300/80">
              Sugerencia: {KIND_LABEL[suggested]} — {item.suggestion.reason}
            </p>
          )}
        </div>
        <div className="flex gap-1.5">
          {KINDS.map((k) => (
            <button
              key={k.key}
              type="button"
              title={k.hint}
              disabled={busy}
              onClick={() => mark(k.key)}
              className={`btn !px-2.5 !py-1 !text-xs ${suggested === k.key ? 'btn-primary' : 'btn-ghost'}`}
            >
              {k.label}
            </button>
          ))}
        </div>
      </div>
      {error && <p className="mt-2 text-xs text-red-300">{error}</p>}
    </li>
  )
}

export default function Classification({ pending, onMark }) {
  const [scope, setScope] = useState('concept')
  const [all, setAll] = useState(false)

  const items = pending.items.filter((i) => i.scope === scope)
  const shown = all ? items : items.slice(0, SHOWN)
  const count = (s) => pending.items.filter((i) => i.scope === s).length

  return (
    <Card
      title="Gastos sin clasificar"
      subtitle="Elegí el nivel de cada concepto. Mientras no lo hagas, cuenta como esencial (conservador)."
      action={
        <div className="flex gap-1 text-xs">
          {['concept', 'category'].map((s) => (
            <button
              key={s}
              type="button"
              onClick={() => { setScope(s); setAll(false) }}
              className={`rounded-md px-2 py-1 ${scope === s ? 'bg-ink-600 text-white' : 'text-slate-400 hover:text-slate-200'}`}
            >
              {s === 'concept' ? 'Conceptos' : 'Categorías'} ({count(s)})
            </button>
          ))}
        </div>
      }
    >
      {pending.error && <Alert level="warning" title="No se pudieron traer las sugerencias">{pending.error}</Alert>}
      {pending.loading && <EmptyState>Cargando…</EmptyState>}
      {!pending.loading && !pending.error && items.length === 0 && <EmptyState>Todo está clasificado.</EmptyState>}
      {shown.length > 0 && (
        <ul className="space-y-2">
          {shown.map((it) => (
            <Item key={`${it.scope}-${it.category.id}-${it.concept?.key ?? ''}-${it.currency ?? ''}`} item={it} onMark={onMark} />
          ))}
        </ul>
      )}
      {items.length > SHOWN && (
        <button type="button" className="btn-ghost mt-3 !text-xs" onClick={() => setAll((v) => !v)}>
          {all ? 'Ver menos' : `Ver los ${items.length}`}
        </button>
      )}
    </Card>
  )
}
