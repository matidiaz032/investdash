import React, { useState } from 'react'
import { Badge, Card, ConfirmButton, EmptyState, Field, InlineError, Modal, PageHeader, Segmented } from './ui.jsx'
import { useApiGet } from '../hooks/useApiGet.js'
import { api, amount } from '../utils/api.js'
import { formatARS, formatUSD, monthLabel, parseNumberInput } from '../utils/formatters.js'

const money = (m) => (m.currency === 'ARS' ? formatARS(amount(m), { decimals: 2 }) : formatUSD(amount(m)))
const STATE = { active: ['ok', 'En curso'], upcoming: ['neutral', 'Por empezar'], finished: ['excluded', 'Terminado'] }
const KINDS = { installment: 'Compra en cuotas', loan: 'Préstamo', other: 'Otro' }
const thisMonth = () => new Date().toISOString().slice(0, 7)

function CommitmentForm({ item, accounts, onClose, onSaved }) {
  const editing = item != null
  const [name, setName] = useState(item?.name ?? '')
  const [kind, setKind] = useState(item?.kind ?? 'installment')
  const [currency, setCurrency] = useState(item?.installment.currency ?? 'ARS')
  const [value, setValue] = useState(item ? String(amount(item.installment)).replace('.', ',') : '')
  const [total, setTotal] = useState(item?.total_installments ?? 12)
  const [number, setNumber] = useState(item?.anchor.installment_number ?? 1)
  const [anchor, setAnchor] = useState(item?.anchor.month ?? thisMonth())
  const [accountId, setAccountId] = useState(item?.account?.id ?? '')
  const [cancelled, setCancelled] = useState(item?.cancelled_from ?? '')
  const [notes, setNotes] = useState(item?.notes ?? '')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState(null)
  const parsed = parseNumberInput(value)

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError(null)
    const body = {
      name: name.trim(), kind, currency, installment_amount: parsed.toFixed(2), total_installments: Number(total), installment_number: Number(number),
      anchor_month: anchor, account_id: accountId === '' ? null : Number(accountId), cancelled_from: cancelled || null, notes: notes.trim() || null,
    }
    try {
      if (editing) await api(`/commitments/${item.id}`, { method: 'PUT', body })
      else await api('/commitments', { method: 'POST', body })
      onSaved()
    } catch (err) {
      setError(err.message)
      setBusy(false)
    }
  }

  return (
    <Modal title={editing ? 'Editar compromiso' : 'Nuevo compromiso'} onClose={onClose}
      footer={<><button type="button" className="btn-ghost" onClick={onClose}>Cancelar</button>
        <button type="submit" form="cm-form" className="btn-primary" disabled={busy || !name.trim() || !(parsed > 0)}>{editing ? 'Guardar cambios' : 'Crear compromiso'}</button></>}>
      <form id="cm-form" onSubmit={submit} className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div className="sm:col-span-2"><Field label="Nombre" htmlFor="cm-name"><input id="cm-name" className="input" autoFocus value={name} onChange={(e) => setName(e.target.value)} /></Field></div>
        <Field label="Tipo" htmlFor="cm-kind"><select id="cm-kind" className="input" value={kind} onChange={(e) => setKind(e.target.value)}>{Object.entries(KINDS).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select></Field>
        <Field label="Billetera / tarjeta" htmlFor="cm-acc">
          <select id="cm-acc" className="input" value={accountId} onChange={(e) => setAccountId(e.target.value)}>
            <option value="">Ninguna</option>
            {accounts.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
          </select>
        </Field>
        <Field label="Monto de la cuota" htmlFor="cm-amount"><input id="cm-amount" className="input num" inputMode="decimal" value={value} onChange={(e) => setValue(e.target.value)} placeholder="0,00" /></Field>
        <Field label="Moneda" htmlFor="cm-cur"><select id="cm-cur" className="input" value={currency} onChange={(e) => setCurrency(e.target.value)}><option>ARS</option><option>USD</option></select></Field>
        <Field label="Cantidad total de cuotas" htmlFor="cm-total"><input id="cm-total" type="number" min="1" className="input num" value={total} onChange={(e) => setTotal(e.target.value)} /></Field>
        <Field label="Cuota que se cobró en el mes ancla" htmlFor="cm-num" hint="Ej.: el resumen de agosto trae la cuota 10 de 12.">
          <input id="cm-num" type="number" min="1" className="input num" value={number} onChange={(e) => setNumber(e.target.value)} />
        </Field>
        <Field label="Mes ancla (vencimiento)" htmlFor="cm-anchor"><input id="cm-anchor" type="month" className="input" value={anchor} onChange={(e) => setAnchor(e.target.value)} /></Field>
        <Field label="Cancelado desde (opcional)" htmlFor="cm-cancel" hint="Si lo cancelaste antes de terminar."><input id="cm-cancel" type="month" className="input" value={cancelled} onChange={(e) => setCancelled(e.target.value)} /></Field>
        <div className="sm:col-span-2"><Field label="Notas (opcional)" htmlFor="cm-notes"><input id="cm-notes" className="input" value={notes} onChange={(e) => setNotes(e.target.value)} /></Field></div>
      </form>
      <InlineError>{error}</InlineError>
    </Modal>
  )
}

export default function Commitments() {
  const [filter, setFilter] = useState('active')
  const list = useApiGet('/commitments?include_current=1')
  const projection = useApiGet('/commitments/projection?months=12')
  const accounts = useApiGet('/accounts')
  const [editing, setEditing] = useState(null)
  const [error, setError] = useState(null)

  const all = list.data ?? []
  const shown = all.filter((c) => filter === 'all' || c.state === filter)
  const reloadAll = () => { list.reload(); projection.reload() }
  const remove = async (c) => {
    setError(null)
    try { await api(`/commitments/${c.id}`, { method: 'DELETE' }); reloadAll() } catch (e) { setError(e.message) }
  }

  const proj = projection.data
  const months = proj?.by_currency?.ARS ?? []
  const releases = proj?.releases?.ARS ?? []

  return (
    <div className="space-y-6">
      <PageHeader
        title="Compromisos"
        subtitle="Cuotas y deudas con fecha de fin. Cada una se define por un ancla (“la cuota N se cobró en el mes M”) y de ahí se deduce cuándo termina y cuánta plata libera."
        action={<button type="button" className="btn-primary" onClick={() => setEditing('new')}>+ Nuevo compromiso</button>}
      />

      <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <Card title="Peso mensual" subtitle="Próximos 12 meses, en pesos" className="lg:col-span-2">
          {projection.loading && !proj && <EmptyState>Calculando…</EmptyState>}
          {months.length > 0 && (
            <ul className="space-y-1.5">
              {(() => {
                const max = Math.max(1, ...months.map((m) => amount(m.total)))
                return months.map((m) => (
                  <li key={m.month} className="grid grid-cols-[6rem_1fr_auto] items-center gap-3 text-sm">
                    <span className="text-slate-400">{monthLabel(m.month, { short: true })}</span>
                    <span className="h-2.5 rounded-sm bg-ink-600"><span className="block h-full rounded-sm bg-primary" style={{ width: `${(amount(m.total) / max) * 100}%` }} /></span>
                    <span className="num text-slate-100">{formatARS(amount(m.total))} <span className="text-xs text-slate-500">({m.count})</span></span>
                  </li>
                ))
              })()}
            </ul>
          )}
        </Card>
        <Card tone="dark" title="Cuándo respirás" subtitle="Plata que se libera cuando termina cada cuota">
          {releases.length === 0 && <p className="text-sm text-slate-400">No hay compromisos que terminen en el horizonte.</p>}
          <ul className="space-y-3">
            {releases.map((r) => (
              <li key={r.id}>
                <p className="text-sm text-slate-100">{r.name}</p>
                <p className="num text-xs text-slate-400">desde {monthLabel(r.free_from_month)} liberás {formatARS(amount(r.freed))}/mes</p>
              </li>
            ))}
          </ul>
        </Card>
      </div>

      <div className="flex flex-wrap items-center justify-between gap-3">
        <Segmented label="Estado" value={filter} onChange={setFilter}
          options={[{ value: 'active', label: 'En curso' }, { value: 'upcoming', label: 'Por empezar' }, { value: 'finished', label: 'Terminados' }, { value: 'all', label: 'Todos' }]} />
        <span className="text-sm text-slate-400">{shown.length} de {all.length}</span>
      </div>
      <InlineError>{error ?? list.error}</InlineError>

      <Card className="!p-0 overflow-hidden">
        {list.loading && !list.data && <EmptyState>Cargando…</EmptyState>}
        {list.data && shown.length === 0 && <EmptyState>No hay compromisos en este estado.</EmptyState>}
        {shown.length > 0 && (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[52rem] text-left text-sm">
              <thead>
                <tr className="border-b border-ink-500 text-xs uppercase tracking-[0.1em] text-slate-500">
                  {['Compromiso', 'Cuota', 'Avance', 'Termina', 'Falta pagar', 'Estado', ''].map((h) => <th key={h} className="px-4 py-3 font-medium">{h}</th>)}
                </tr>
              </thead>
              <tbody>
                {shown.map((c) => (
                  <tr key={c.id} className="border-b border-ink-600 align-top">
                    <td className="px-4 py-3">
                      <span className="text-slate-100">{c.name}</span>
                      <p className="text-xs text-slate-500">{KINDS[c.kind]}{c.account ? ` · ${c.account.name}` : ''}</p>
                    </td>
                    <td className="num px-4 py-3 text-slate-200">{money(c.installment)}</td>
                    <td className="num px-4 py-3 text-slate-300">{c.current_installment ?? c.paid}/{c.total_installments}</td>
                    <td className="px-4 py-3 text-slate-300">{monthLabel(c.end_month)}{c.cancelled_early && <span className="ml-1 text-xs text-slate-500">(cancelado)</span>}</td>
                    <td className="num px-4 py-3 text-slate-300">{money(c.remaining_total)}</td>
                    <td className="px-4 py-3"><Badge tone={STATE[c.state]?.[0]}>{STATE[c.state]?.[1] ?? c.state}</Badge>{c.due_this_month && <Badge tone="warn">vence este mes</Badge>}</td>
                    <td className="whitespace-nowrap px-4 py-3 text-right">
                      <button type="button" className="btn-ghost btn-sm" onClick={() => setEditing(c)}>Editar</button>
                      <span className="ml-1.5"><ConfirmButton onConfirm={() => remove(c)}>Borrar</ConfirmButton></span>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>

      {editing && (
        <CommitmentForm item={editing === 'new' ? null : editing} accounts={accounts.data ?? []} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); reloadAll() }} />
      )}
    </div>
  )
}
