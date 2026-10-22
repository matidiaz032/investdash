import React, { useRef, useState } from 'react'
import { Alert, Badge, Card, ConfirmButton, EmptyState, InlineError, PageHeader, Segmented } from './ui.jsx'
import { useApiGet } from '../hooks/useApiGet.js'
import { api, amount } from '../utils/api.js'
import { formatARS, formatDate, formatUSD } from '../utils/formatters.js'

const money = (m) => (m.currency === 'ARS' ? formatARS(amount(m), { decimals: 2 }) : formatUSD(amount(m)))
const PAY = { matched: ['ok', 'Pagado'], mismatch: ['warn', 'Monto distinto'], missing: ['warn', 'Sin pago en el ledger'], pending: ['neutral', 'Pendiente'], no_data: ['neutral', 'Sin datos del período'] }
const KIND = { purchase: 'Consumo', installment: 'Cuota', fee: 'Comisión', tax: 'Impuesto', interest: 'Interés', payment: 'Pago', credit: 'Crédito', balance: 'Saldo', other: 'Otro' }

function Detail({ id, onChanged }) {
  const d = useApiGet(`/statements/${id}`)
  const s = d.data
  const [error, setError] = useState(null)
  const confirm = async (force) => {
    setError(null)
    try { await api(`/statements/${id}/confirm`, { method: 'POST', body: force ? { force: true } : {} }); d.reload(); onChanged() } catch (e) { setError(e.message) }
  }
  if (d.loading && !s) return <EmptyState>Cargando…</EmptyState>
  if (!s) return <InlineError>{d.error}</InlineError>

  return (
    <div className="space-y-5 border-t border-ink-600 pt-5">
      {s.failed_checks.length > 0 && (
        <Alert level="danger" title="Hay controles de integridad en rojo">
          {s.failed_checks.map((c) => c.name ?? c).join(' · ')}
        </Alert>
      )}
      {s.warnings.length > 0 && <Alert level="warning" title="Avisos del lector">{s.warnings.join(' · ')}</Alert>}

      <div>
        <p className="label">Controles de integridad</p>
        <ul className="grid gap-1 text-sm sm:grid-cols-2">
          {s.checks.map((c) => (
            <li key={c.name} className="flex items-center justify-between gap-3 rounded-md bg-canvas px-3 py-1.5">
              <span className="text-slate-300">{c.name}</span>
              <Badge tone={c.ok ? 'ok' : 'warn'}>{c.ok ? 'OK' : `${money(c.actual)} ≠ ${money(c.expected)}`}</Badge>
            </li>
          ))}
        </ul>
      </div>

      <div>
        <p className="label">Detalle</p>
        <div className="-mx-4 max-h-96 overflow-auto sm:mx-0">
          <table className="w-full min-w-[34rem] text-left text-sm">
            <tbody>
              {s.lines.filter((l) => l.kind !== 'balance').map((l, i) => (
                <tr key={i} className="border-b border-ink-600">
                  <td className="num whitespace-nowrap px-3 py-1.5 text-slate-500">{l.occurred_on ? formatDate(l.occurred_on) : ''}</td>
                  <td className="px-3 py-1.5 text-slate-100">{l.description}{l.installment && <span className="ml-1 text-xs text-slate-500">cuota {l.installment.number}/{l.installment.of}</span>}</td>
                  <td className="px-3 py-1.5 text-xs text-slate-500">{KIND[l.kind] ?? l.kind}</td>
                  <td className="num px-3 py-1.5 text-right text-slate-200">{money(l.amount)}</td>
                  <td className="px-3 py-1.5">{l.ledger_transaction && <Badge tone="ok" title="Ya figura como gasto en el ledger">en el ledger</Badge>}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>

      <div className="flex flex-wrap items-center gap-2">
        {s.status === 'proposed' && (
          s.checks_ok
            ? <button type="button" className="btn-primary" onClick={() => confirm(false)}>Confirmar resumen</button>
            : <ConfirmButton className="btn-ghost" confirmLabel="Sí, confirmar igual" onConfirm={() => confirm(true)}>Confirmar igual (forzar)</ConfirmButton>
        )}
        {s.status === 'confirmed' && <Badge tone="ok">Confirmado {s.confirmed_at ? formatDate(s.confirmed_at.slice(0, 10)) : ''}</Badge>}
      </div>
      <InlineError>{error}</InlineError>
    </div>
  )
}

function Upload({ onDone }) {
  const input = useRef(null)
  const [busy, setBusy] = useState(false)
  const [msg, setMsg] = useState(null)
  const [error, setError] = useState(null)

  const send = async (file) => {
    if (!file) return
    setBusy(true)
    setError(null)
    setMsg(null)
    const body = new FormData()
    body.append('file', file)
    try {
      const j = await api('/statements', { method: 'POST', body })
      setMsg(j.meta?.action === 'duplicate' ? 'Ese resumen ya estaba cargado (mismo emisor y fecha de cierre): no se duplicó.' : 'Resumen leído. Revisá los controles y confirmalo.')
      onDone()
    } catch (e) {
      setError(e.message)
    } finally {
      setBusy(false)
      if (input.current) input.current.value = ''
    }
  }

  return (
    <div>
      <input ref={input} type="file" accept="application/pdf" className="hidden" onChange={(e) => send(e.target.files?.[0])} />
      <button type="button" className="btn-primary" disabled={busy} onClick={() => input.current?.click()}>{busy ? 'Leyendo el PDF…' : '+ Subir resumen (PDF)'}</button>
      {msg && <p className="mt-2 text-sm text-emerald-400">{msg}</p>}
      <InlineError>{error}</InlineError>
    </div>
  )
}

export default function Statements({ go }) {
  const [filter, setFilter] = useState('')
  const list = useApiGet(`/statements${filter ? `?status=${filter}` : ''}`)
  const recon = useApiGet('/statements/reconciliation')
  const [open, setOpen] = useState(null)
  const [error, setError] = useState(null)
  const reloadAll = () => { list.reload(); recon.reload() }

  const remove = async (s) => {
    setError(null)
    try { await api(`/statements/${s.id}`, { method: 'DELETE' }); setOpen(null); reloadAll() } catch (e) { setError(e.message) }
  }
  const unrecorded = recon.data?.unrecorded ?? []
  const cards = list.data ?? []

  return (
    <div className="space-y-6">
      <PageHeader
        title="Tarjetas"
        subtitle="Subí el PDF del resumen: la app lo lee, te muestra los controles y vos confirmás. Al confirmar se enlaza el pago, se evitan contar dos veces los consumos y las cuotas pasan a ser compromisos."
        action={<Upload onDone={reloadAll} />}
      />

      {unrecorded.length > 0 && (
        <Alert level="warning" title={`${unrecorded.length} pago(s) que muestra el resumen y no están en tu ledger`}>
          <span className="mt-2 flex flex-col gap-2">
            {unrecorded.map((u) => (
              <span key={`${u.statement_id}-${u.paid_on}`} className="flex flex-wrap items-center gap-3">
                <span className="num">{formatDate(u.paid_on)} · {u.issuer} · {money(u.amount)}</span>
                <button type="button" className="btn-ghost btn-sm" onClick={() => go('movimientos', { newTx: { date: u.paid_on, amount: amount(u.amount), currency: u.amount.currency, description: `Pago tarjeta ${u.issuer}`, account: u.amount.currency === 'USD' ? 'Banco provincia USD' : 'Banco provincia Pesos', category: 'Cards' } })}>
                  Cargar como movimiento
                </button>
              </span>
            ))}
          </span>
        </Alert>
      )}

      <div className="flex items-center justify-between gap-3">
        <Segmented label="Estado" value={filter} onChange={setFilter} options={[{ value: '', label: 'Todos' }, { value: 'proposed', label: 'Por confirmar' }, { value: 'confirmed', label: 'Confirmados' }]} />
        <span className="text-sm text-slate-400">{cards.length} resúmenes</span>
      </div>
      <InlineError>{error ?? list.error}</InlineError>
      {list.loading && !list.data && <EmptyState>Cargando…</EmptyState>}
      {list.data && cards.length === 0 && <EmptyState>Todavía no subiste ningún resumen.</EmptyState>}

      <div className="space-y-3">
        {cards.map((s) => (
          <Card key={s.id}>
            <div className="flex flex-wrap items-center justify-between gap-3">
              <button type="button" className="text-left" onClick={() => setOpen(open === s.id ? null : s.id)}>
                <p className="font-display text-2xl text-slate-100">{s.issuer_label} <span className="text-slate-500">· cierre {formatDate(s.closing_on)}</span></p>
                <p className="num text-sm text-slate-400">
                  vence {formatDate(s.due_on)} · saldo {Object.values(s.balance).map(money).join(' + ')} · mínimo {s.minimum_payment ? money(s.minimum_payment) : '—'}
                </p>
              </button>
              <div className="flex flex-wrap items-center gap-2">
                <Badge tone={s.status === 'confirmed' ? 'ok' : 'warn'}>{s.status === 'confirmed' ? 'Confirmado' : 'Por confirmar'}</Badge>
                {!s.checks_ok && <Badge tone="warn">controles en rojo</Badge>}
                {s.payments.map((p) => <Badge key={p.currency} tone={PAY[p.status]?.[0]}>{p.currency}: {PAY[p.status]?.[1] ?? p.status}</Badge>)}
                <button type="button" className="btn-ghost btn-sm" onClick={() => setOpen(open === s.id ? null : s.id)}>{open === s.id ? 'Cerrar' : 'Ver detalle'}</button>
                <ConfirmButton onConfirm={() => remove(s)}>Borrar</ConfirmButton>
              </div>
            </div>
            {open === s.id && <div className="mt-4"><Detail id={s.id} onChanged={reloadAll} /></div>}
          </Card>
        ))}
      </div>
    </div>
  )
}
