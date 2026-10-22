import React, { useState } from 'react'
import { Alert, Badge, Card, EmptyState, Field, InlineError, Modal, PageHeader } from './ui.jsx'
import { useApiGet } from '../hooks/useApiGet.js'
import { api, amount } from '../utils/api.js'
import { formatARS, formatDate, formatUSD, monthLabel, parseNumberInput } from '../utils/formatters.js'

const FX_SOURCE = { manual: 'cargada a mano', official: 'oficial' }
const RECON = { ok: ['ok', 'Cierra'], implied: ['neutral', 'Comisión deducida'], incomplete: ['warn', 'Falta un dato'], mismatch: ['warn', 'No cierra'] }

function FxPanel() {
  const fx = useApiGet('/fx')
  const history = useApiGet('/fx/conversions')
  const [value, setValue] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState(null)
  const parsed = parseNumberInput(value)
  const act = async (fn) => {
    setBusy(true)
    setError(null)
    try { await fn(); fx.reload(); history.reload() } catch (e) { setError(e.message) } finally { setBusy(false) }
  }
  const monthly = history.data ? Object.entries(history.data.monthly) : []

  return (
    <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
      <Card tone="dark" title="Cotización USD → ARS" subtitle="Se usa la de compra (lo que te pagan por tus dólares). Gana la más reciente; a igual fecha, la manual.">
        {fx.data ? (
          <p className="display-num text-6xl text-on-dark">
            {formatARS(Number(fx.data.buy), { decimals: 2 })}
            <span className="ml-3 font-sans text-sm text-on-dark-soft">{FX_SOURCE[fx.data.source] ?? fx.data.source} · {formatDate(fx.data.date)}</span>
          </p>
        ) : (
          <p className="text-sm text-on-dark-soft">{fx.error ?? 'Todavía no hay cotización cargada.'} Sin ella no se puede convertir tu ingreso.</p>
        )}
        <div className="mt-5 flex flex-wrap items-end gap-2">
          <div className="min-w-[10rem] flex-1">
            <label className="label" htmlFor="fx-manual">Cargar a mano (ARS por USD)</label>
            <input id="fx-manual" className="input num" inputMode="decimal" placeholder="1550" value={value} onChange={(e) => setValue(e.target.value)} />
          </div>
          <button type="button" className="btn-primary" disabled={busy || !(parsed > 0)} onClick={() => act(async () => { await api('/fx/manual', { method: 'PUT', body: { rate: parsed.toFixed(2) } }); setValue('') })}>Guardar</button>
          <button type="button" className="btn bg-surface-dark-elevated text-on-dark" disabled={busy} onClick={() => act(() => api('/fx/refresh', { method: 'POST' }))}>Traer oficial</button>
          <button type="button" className="btn bg-surface-dark-elevated text-on-dark" disabled={busy} onClick={() => act(() => api('/fx/manual', { method: 'DELETE' }).catch((e) => { if (e.status !== 404) throw e }))}>Quitar la manual de hoy</button>
        </div>
        <InlineError>{error}</InlineError>
      </Card>

      <Card title="Cotización real por mes" subtitle="Lo que realmente te pagaron al vender dólares (conversiones de Budge, ponderado por monto). Con esto se valúan los meses cerrados.">
        {monthly.length === 0 && <EmptyState>Sin conversiones. Corré <code>php artisan fx:import-conversions</code> con tus CSV de Budge.</EmptyState>}
        {monthly.length > 0 && (
          <ul className="divide-y divide-ink-600 text-sm">
            {monthly.map(([month, m]) => (
              <li key={month} className="flex items-center justify-between py-2">
                <span className="text-slate-300">{monthLabel(month)}</span>
                <span className="num text-slate-100">{formatARS(Number(m.sell_rate), { decimals: 2 })} <span className="text-xs text-slate-500">{m.conversions} {m.conversions === 1 ? 'venta' : 'ventas'}</span></span>
              </li>
            ))}
          </ul>
        )}
      </Card>
    </div>
  )
}

function CollectionForm({ row, onClose, onSaved }) {
  const [invoiced, setInvoiced] = useState(row.invoiced_gross ? String(amount(row.invoiced_gross)).replace('.', ',') : '')
  const [fee, setFee] = useState(row.paypal_fee ? String(amount(row.paypal_fee)).replace('.', ',') : '')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState(null)
  const num = (s) => (s.trim() === '' ? null : parseNumberInput(s))
  const bad = (s) => s.trim() !== '' && !(num(s) >= 0)

  const submit = async () => {
    setBusy(true)
    setError(null)
    try {
      await api(`/income/collections/${row.work_month}`, { method: 'PUT', body: { invoiced_gross: num(invoiced)?.toFixed(2) ?? null, paypal_fee: num(fee)?.toFixed(2) ?? null } })
      onSaved()
    } catch (e) {
      setError(e.message)
      setBusy(false)
    }
  }

  return (
    <Modal title={`Cobro de ${monthLabel(row.work_month)}`} onClose={onClose}
      footer={<><button className="btn-ghost" onClick={onClose}>Cancelar</button><button className="btn-primary" disabled={busy || bad(invoiced) || bad(fee)} onClick={submit}>Guardar</button></>}>
      <p className="mb-4 text-sm text-slate-400">
        Recibido neto: <b className="num text-slate-100">{row.received_net ? formatUSD(amount(row.received_net)) : '—'}</b>
        {row.received_on && ` el ${formatDate(row.received_on)}`}. Dejá un campo vacío para borrar el dato.
      </p>
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <Field label="Total facturado (USD)" htmlFor="co-inv"><input id="co-inv" className="input num" inputMode="decimal" value={invoiced} onChange={(e) => setInvoiced(e.target.value)} placeholder={row.expected_gross ? String(amount(row.expected_gross)) : ''} /></Field>
        <Field label="Comisión real de PayPal (USD)" htmlFor="co-fee" hint="Si no la cargás, se deduce de facturado − recibido."><input id="co-fee" className="input num" inputMode="decimal" value={fee} onChange={(e) => setFee(e.target.value)} /></Field>
      </div>
      <InlineError>{error}</InlineError>
    </Modal>
  )
}

export default function Income() {
  const collections = useApiGet('/income/collections')
  const projection = useApiGet('/income/projection?months=12')
  const [editing, setEditing] = useState(null)
  const p = projection.data

  return (
    <div className="space-y-6">
      <PageHeader title="Ingreso y cotización" subtitle="Lo que cobrás de Kunn (40 USD × días hábiles + 100 + 100), la comisión real de PayPal y el dólar con el que se convierte." />
      <FxPanel />

      <Card title="Cobros" subtitle="Un cobro por mes trabajado (se cobra el mes siguiente). Cargá el total facturado y la comisión real de PayPal para afinar las cuentas.">
        {collections.loading && !collections.data && <EmptyState>Cargando…</EmptyState>}
        {collections.data && (
          <div className="-mx-4 overflow-x-auto sm:mx-0">
            <table className="w-full min-w-[48rem] text-left text-sm">
              <thead>
                <tr className="border-b border-ink-500 text-xs uppercase tracking-[0.1em] text-slate-500">
                  {['Mes trabajado', 'Esperado', 'Facturado', 'Recibido', 'Comisión', 'Conciliación', ''].map((h) => <th key={h} className="px-3 py-2 font-medium">{h}</th>)}
                </tr>
              </thead>
              <tbody>
                {collections.data.map((r) => {
                  const fee = r.paypal_fee ?? r.implied_fee
                  return (
                    <tr key={r.work_month} className="border-b border-ink-600">
                      <td className="px-3 py-2 text-slate-100">{monthLabel(r.work_month)} <span className="text-xs text-slate-500">({r.working_days} días)</span></td>
                      <td className="num px-3 py-2 text-slate-400">{r.expected_gross ? formatUSD(amount(r.expected_gross)) : '—'}</td>
                      <td className="num px-3 py-2 text-slate-200">{r.invoiced_gross ? formatUSD(amount(r.invoiced_gross)) : '—'}</td>
                      <td className="num px-3 py-2 text-slate-100">{r.received_net ? formatUSD(amount(r.received_net)) : '—'}</td>
                      <td className="num px-3 py-2 text-slate-300">{fee ? `${formatUSD(amount(fee))}${r.implied_fee_rate != null ? ` (${(r.implied_fee_rate * 100).toFixed(1)}%)` : ''}` : '—'}</td>
                      <td className="px-3 py-2"><Badge tone={RECON[r.reconciliation]?.[0]}>{RECON[r.reconciliation]?.[1] ?? r.reconciliation}</Badge></td>
                      <td className="px-3 py-2 text-right"><button type="button" className="btn-ghost btn-sm" onClick={() => setEditing(r)}>Editar</button></td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>
        )}
      </Card>

      <Card title="Proyección de ingreso" subtitle="Por mes trabajado, con el calendario de feriados de Madrid. Un año sin calendario completo no se estima.">
        {projection.error && <InlineError>{projection.error}</InlineError>}
        {p?.skipped_months?.length > 0 && <Alert level="warning" title={`Sin calendario de feriados: ${p.skipped_months.join(', ')}`} />}
        {p && (
          <div className="-mx-4 overflow-x-auto sm:mx-0">
            <table className="w-full min-w-[40rem] text-left text-sm">
              <thead>
                <tr className="border-b border-ink-500 text-xs uppercase tracking-[0.1em] text-slate-500">
                  {['Mes trabajado', 'Se cobra', 'Días hábiles', 'Bruto', 'Neto estimado'].map((h) => <th key={h} className="px-3 py-2 font-medium">{h}</th>)}
                </tr>
              </thead>
              <tbody>
                {p.months.map((m) => (
                  <tr key={m.work_month} className={`border-b border-ink-600 ${p.conservative?.work_month === m.work_month ? 'bg-canvas' : ''}`}>
                    <td className="px-3 py-2 text-slate-100">{monthLabel(m.work_month)}{p.conservative?.work_month === m.work_month && <Badge tone="fixed">más bajo</Badge>}{m.coverage === 'provisional' && <Badge tone="warn">provisional</Badge>}</td>
                    <td className="px-3 py-2 text-slate-300">{monthLabel(m.paid_month)}</td>
                    <td className="num px-3 py-2 text-slate-300">{m.working_days}</td>
                    <td className="num px-3 py-2 text-slate-100">{formatUSD(amount(m.gross))}</td>
                    <td className="num px-3 py-2 text-slate-300">{m.estimated_net ? formatUSD(amount(m.estimated_net)) : '—'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {p?.paypal_fee?.note && <p className="mt-3 text-sm text-slate-400">{p.paypal_fee.note}</p>}
      </Card>

      {editing && <CollectionForm row={editing} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); collections.reload(); projection.reload() }} />}
    </div>
  )
}
