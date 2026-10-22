import React, { useState } from 'react'
import { Alert, Card, EmptyState, Field } from './ui.jsx'
import { amount } from '../utils/api.js'
import { formatARS, formatDate, formatPct, parseNumberInput, todayISO } from '../utils/formatters.js'

const TYPES = [
  { key: 'contribution', label: 'Aporte', hint: 'Plata que ponés en este ahorro' },
  { key: 'withdrawal', label: 'Retiro', hint: 'Plata que sacás' },
  { key: 'valuation', label: 'Tasación', hint: 'Cuánto vale TODO el ahorro hoy (lo cargás vos)' },
]
const TYPE_LABEL = Object.fromEntries(TYPES.map((t) => [t.key, t.label]))

function AddForm({ onAdd }) {
  const [type, setType] = useState('contribution')
  const [value, setValue] = useState('')
  const [date, setDate] = useState(todayISO())
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState(null)
  const [warnings, setWarnings] = useState([])
  const parsed = parseNumberInput(value)

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError(null)
    setWarnings([])
    try {
      setWarnings(await onAdd({ type, date, amount: parsed.toFixed(2), note: note || undefined }))
      setValue('')
      setNote('')
    } catch (err) {
      setError(err.message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit} className="space-y-3">
      <div className="flex gap-1">
        {TYPES.map((t) => (
          <button
            key={t.key}
            type="button"
            title={t.hint}
            onClick={() => setType(t.key)}
            className={`btn !px-3 !py-1.5 !text-xs ${type === t.key ? 'btn-primary' : 'btn-ghost'}`}
          >
            {t.label}
          </button>
        ))}
      </div>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <Field label={type === 'valuation' ? 'Valor total hoy (ARS)' : 'Monto (ARS)'} htmlFor="sv-amount">
          <input id="sv-amount" className="input num" inputMode="decimal" value={value} onChange={(e) => setValue(e.target.value)} />
        </Field>
        <Field label="Fecha" htmlFor="sv-date">
          <input id="sv-date" type="date" className="input" value={date} max={todayISO()} onChange={(e) => setDate(e.target.value)} />
        </Field>
        <Field label="Nota (opcional)" htmlFor="sv-note">
          <input id="sv-note" className="input" value={note} onChange={(e) => setNote(e.target.value)} />
        </Field>
      </div>
      <button type="submit" className="btn-primary" disabled={busy || !(parsed >= 0) || (type !== 'valuation' && !(parsed > 0))}>
        Registrar
      </button>
      {error && <p className="text-xs text-red-300">{error}</p>}
      {warnings.map((w) => (
        <Alert key={w} level="warning" title={w} />
      ))}
    </form>
  )
}

export default function Savings({ savings, onAdd, onRemove }) {
  const d = savings.data
  const gain = d?.gain ? amount(d.gain) : null

  return (
    <Card
      title="Ahorro de mayor riesgo"
      subtitle="Un solo balde, sin instrumentos concretos: registrás lo que aportás, lo que retirás y cuánto vale hoy."
    >
      <Alert level="info" title="Es plata que podrías perder y no reemplaza al fondo de emergencia.">
        La app solo lleva el registro; no recomienda dónde ponerla.
      </Alert>

      {savings.error && <p className="mt-3 text-xs text-red-300">{savings.error}</p>}
      {d && (
        <div className="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
          <div>
            <p className="label">Aportado</p>
            <p className="num text-lg font-bold text-slate-100">{formatARS(amount(d.contributed))}</p>
          </div>
          <div>
            <p className="label">Retirado</p>
            <p className="num text-lg font-bold text-slate-100">{formatARS(amount(d.withdrawn))}</p>
          </div>
          <div>
            <p className="label">Valor actual</p>
            <p className="num text-lg font-bold text-slate-100">{d.current_value ? formatARS(amount(d.current_value)) : '—'}</p>
            <p className="text-xs text-slate-500">{d.valuation_date ? `tasado el ${formatDate(d.valuation_date)}` : 'sin tasación'}</p>
          </div>
          <div>
            <p className="label">Resultado</p>
            <p className={`num text-lg font-bold ${gain == null ? 'text-slate-500' : gain < 0 ? 'text-red-400' : 'text-emerald-400'}`}>
              {gain == null ? '—' : formatARS(gain)}
            </p>
            {d.gain_pct != null && <p className="num text-xs text-slate-500">{formatPct(d.gain_pct / 100, 1)}</p>}
          </div>
        </div>
      )}

      <div className="mt-5 border-t border-ink-600 pt-4">
        <AddForm onAdd={onAdd} />
      </div>

      <div className="mt-5">
        {d && d.entries.length === 0 && <EmptyState>Todavía no registraste movimientos.</EmptyState>}
        {d && d.entries.length > 0 && (
          <ul className="divide-y divide-ink-600 text-sm">
            {d.entries.map((e) => (
              <li key={e.id} className="flex items-center justify-between gap-3 py-2">
                <span className="text-slate-400">
                  {formatDate(e.date)} · <span className="text-slate-200">{TYPE_LABEL[e.type]}</span>
                  {e.note && <span className="text-slate-500"> — {e.note}</span>}
                </span>
                <span className="flex items-center gap-3">
                  <span className="num text-slate-100">{formatARS(amount(e.amount))}</span>
                  <button type="button" className="text-xs text-slate-500 hover:text-red-300" onClick={() => onRemove(e.id)}>
                    Borrar
                  </button>
                </span>
              </li>
            ))}
          </ul>
        )}
      </div>
    </Card>
  )
}
