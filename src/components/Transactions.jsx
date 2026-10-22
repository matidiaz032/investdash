import React, { useMemo, useState } from 'react'
import { Badge, Card, ConfirmButton, EmptyState, Field, InlineError, KindBadge, Modal, PageHeader } from './ui.jsx'
import { useApiGet } from '../hooks/useApiGet.js'
import { api, amount } from '../utils/api.js'
import { formatARS, formatDate, formatUSD, monthLabel, parseNumberInput, todayISO } from '../utils/formatters.js'

const money = (m) => (m.currency === 'ARS' ? formatARS(amount(m), { decimals: 2 }) : `${formatUSD(amount(m))}${m.currency === 'USDT' ? ' (USDT)' : ''}`)
const currentMonth = () => todayISO().slice(0, 7)
const shift = (month, n) => {
  const [y, m] = month.split('-').map(Number)
  const i = y * 12 + (m - 1) + n
  return `${Math.floor(i / 12)}-${String((i % 12) + 1).padStart(2, '0')}`
}

/** Alta y edición de un movimiento. Las cuentas y categorías se pueden crear en el momento. */
function TxForm({ tx, prefill, accounts, categories, onSaved, onClose, reloadLists }) {
  const editing = tx != null
  // `prefill` (alta con datos sugeridos, p. ej. un pago de tarjeta que falta): cuenta y categoría por nombre.
  const accountByName = prefill?.account ? accounts.find((a) => a.name === prefill.account)?.id ?? '' : ''
  const categoryByName = prefill?.category ? categories.find((c) => c.name === prefill.category)?.id ?? '' : ''
  const [kind, setKind] = useState(tx?.kind ?? 'expense')
  const [date, setDate] = useState(tx?.date ?? prefill?.date ?? todayISO())
  const [value, setValue] = useState(tx ? String(amount(tx.amount)).replace('.', ',') : prefill?.amount != null ? String(prefill.amount).replace('.', ',') : '')
  const [currency, setCurrency] = useState(tx?.amount.currency ?? prefill?.currency ?? 'ARS')
  const [description, setDescription] = useState(tx?.description ?? prefill?.description ?? '')
  const [accountId, setAccountId] = useState(tx?.account.id ?? accountByName)
  const [categoryId, setCategoryId] = useState(tx?.category?.id ?? categoryByName)
  const [note, setNote] = useState(tx?.note ?? '')
  const [pending, setPending] = useState(tx?.pending ?? false)
  const [newAccount, setNewAccount] = useState(null)
  const [newCategory, setNewCategory] = useState(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState(null)

  const parsed = parseNumberInput(value)
  const valid = parsed > 0 && description.trim() !== '' && (accountId !== '' || newAccount?.trim())

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError(null)
    try {
      let acc = accountId
      if (newAccount !== null && newAccount.trim()) {
        acc = (await api('/accounts', { method: 'POST', body: { name: newAccount.trim(), currency } })).data.id
      }
      let cat = categoryId === '' ? null : Number(categoryId)
      if (newCategory !== null && newCategory.trim()) {
        cat = (await api('/categories', { method: 'POST', body: { name: newCategory.trim() } })).data.id
      }
      const body = {
        account_id: Number(acc), category_id: cat, occurred_on: date, kind,
        amount: parsed.toFixed(currency === 'USDT' ? 6 : 2), currency, description: description.trim(), note: note.trim() || null, is_pending: pending,
      }
      if (editing) await api(`/transactions/${tx.id}`, { method: 'PUT', body })
      else await api('/transactions', { method: 'POST', body })
      reloadLists()
      onSaved()
    } catch (err) {
      setError(err.message)
      setBusy(false)
    }
  }

  return (
    <Modal
      title={editing ? 'Editar movimiento' : 'Nuevo movimiento'}
      onClose={onClose}
      footer={
        <>
          <button type="button" className="btn-ghost" onClick={onClose}>Cancelar</button>
          <button type="submit" form="tx-form" className="btn-primary" disabled={busy || !valid}>{editing ? 'Guardar cambios' : 'Guardar movimiento'}</button>
        </>
      }
    >
      {editing && !tx.manual && (
        <p className="mb-4 rounded-md bg-ink-700 p-3 text-sm text-slate-300">
          Este movimiento viene de un import. Podés corregirlo, pero no borrarlo: si no es consumo, marcá su concepto como <b>excluido</b> en Categorías.
        </p>
      )}
      <form id="tx-form" onSubmit={submit} className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div className="sm:col-span-2">
          <div className="inline-flex gap-1 rounded-md bg-ink-700 p-1">
            {[['expense', 'Gasto'], ['income', 'Ingreso']].map(([k, l]) => (
              <button key={k} type="button" onClick={() => setKind(k)} className={`rounded px-4 py-1.5 text-sm font-medium ${kind === k ? 'bg-canvas text-slate-100' : 'text-slate-400'}`}>{l}</button>
            ))}
          </div>
        </div>
        <Field label="Descripción" htmlFor="tx-desc">
          <input id="tx-desc" className="input" value={description} onChange={(e) => setDescription(e.target.value)} placeholder="Ej.: Verdulería" autoFocus />
        </Field>
        <Field label="Fecha" htmlFor="tx-date">
          <input id="tx-date" type="date" className="input" value={date} onChange={(e) => setDate(e.target.value)} />
        </Field>
        <Field label="Importe" htmlFor="tx-amount">
          <input id="tx-amount" className="input num" inputMode="decimal" value={value} onChange={(e) => setValue(e.target.value)} placeholder="0,00" />
        </Field>
        <Field label="Moneda" htmlFor="tx-cur">
          <select id="tx-cur" className="input" value={currency} onChange={(e) => setCurrency(e.target.value)}>
            <option>ARS</option>
            <option>USD</option>
            <option>USDT</option>
          </select>
        </Field>
        <Field label="Cuenta" htmlFor="tx-acc">
          {newAccount === null ? (
            <select id="tx-acc" className="input" value={accountId} onChange={(e) => (e.target.value === '__new' ? setNewAccount('') : setAccountId(e.target.value))}>
              <option value="">Elegí una cuenta…</option>
              {accounts.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
              <option value="__new">+ Nueva cuenta…</option>
            </select>
          ) : (
            <div className="flex gap-2">
              <input className="input" autoFocus placeholder="Nombre de la cuenta" value={newAccount} onChange={(e) => setNewAccount(e.target.value)} />
              <button type="button" className="btn-ghost" onClick={() => setNewAccount(null)}>Elegir</button>
            </div>
          )}
        </Field>
        <Field label="Categoría" htmlFor="tx-cat">
          {newCategory === null ? (
            <select id="tx-cat" className="input" value={categoryId} onChange={(e) => (e.target.value === '__new' ? setNewCategory('') : setCategoryId(e.target.value))}>
              <option value="">Sin categoría</option>
              {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              <option value="__new">+ Nueva categoría…</option>
            </select>
          ) : (
            <div className="flex gap-2">
              <input className="input" autoFocus placeholder="Nombre de la categoría" value={newCategory} onChange={(e) => setNewCategory(e.target.value)} />
              <button type="button" className="btn-ghost" onClick={() => setNewCategory(null)}>Elegir</button>
            </div>
          )}
        </Field>
        <div className="sm:col-span-2">
          <Field label="Nota (opcional)" htmlFor="tx-note">
            <input id="tx-note" className="input" value={note} onChange={(e) => setNote(e.target.value)} />
          </Field>
        </div>
        <label className="flex items-center gap-2 text-sm text-slate-300 sm:col-span-2">
          <input type="checkbox" checked={pending} onChange={(e) => setPending(e.target.checked)} className="h-4 w-4 accent-primary" />
          Pendiente de pago
        </label>
      </form>
      <InlineError>{error}</InlineError>
    </Modal>
  )
}

export default function Transactions({ initial = {} }) {
  const [f, setF] = useState({
    month: initial.month ?? currentMonth(), q: '', category_id: initial.category_id ?? '', account_id: '',
    kind: initial.kind ?? '', classification: initial.classification ?? '', origin: '', page: 1,
  })
  const [allMonths, setAllMonths] = useState(initial.month === undefined && initial.all === true)
  const [editing, setEditing] = useState(initial.newTx ? 'new' : null) // null | 'new' | tx
  const [error, setError] = useState(null)

  const qs = useMemo(() => {
    const p = new URLSearchParams()
    if (!allMonths && f.month) p.set('month', f.month)
    for (const k of ['q', 'category_id', 'account_id', 'kind', 'classification', 'origin']) if (f[k] !== '' && f[k] != null) p.set(k, f[k])
    p.set('page', String(f.page))
    p.set('per_page', '50')
    return p.toString()
  }, [f, allMonths])

  const list = useApiGet(`/transactions?${qs}`)
  const accounts = useApiGet('/accounts')
  const categories = useApiGet('/categories')
  const set = (patch) => setF((s) => ({ ...s, page: 1, ...patch }))
  const rows = list.data ?? []
  const meta = list.meta

  const remove = async (t) => {
    setError(null)
    try {
      await api(`/transactions/${t.id}`, { method: 'DELETE' })
      list.reload()
    } catch (e) {
      setError(e.message)
    }
  }

  return (
    <div className="space-y-6">
      <PageHeader
        title="Movimientos"
        subtitle="Todo lo que entró y salió. Podés cargar un gasto a mano, corregir uno importado o recategorizarlo."
        action={<button type="button" className="btn-primary" onClick={() => setEditing('new')}>+ Nuevo movimiento</button>}
      />

      <Card>
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <Field label="Mes">
            <div className="flex gap-1">
              <button type="button" className="btn-ghost !px-3" disabled={allMonths} onClick={() => set({ month: shift(f.month, -1) })} aria-label="Mes anterior">‹</button>
              <button type="button" className="btn-ghost flex-1 !px-2" onClick={() => { setAllMonths(!allMonths); set({}) }}>{allMonths ? 'Todos los meses' : monthLabel(f.month)}</button>
              <button type="button" className="btn-ghost !px-3" disabled={allMonths} onClick={() => set({ month: shift(f.month, 1) })} aria-label="Mes siguiente">›</button>
            </div>
          </Field>
          <Field label="Buscar" htmlFor="f-q">
            <input id="f-q" className="input" placeholder="Descripción o nota" value={f.q} onChange={(e) => set({ q: e.target.value })} />
          </Field>
          <Field label="Categoría" htmlFor="f-cat">
            <select id="f-cat" className="input" value={f.category_id} onChange={(e) => set({ category_id: e.target.value })}>
              <option value="">Todas</option>
              <option value="0">Sin categoría</option>
              {(categories.data ?? []).map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </select>
          </Field>
          <Field label="Cuenta" htmlFor="f-acc">
            <select id="f-acc" className="input" value={f.account_id} onChange={(e) => set({ account_id: e.target.value })}>
              <option value="">Todas</option>
              {(accounts.data ?? []).map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
            </select>
          </Field>
          <Field label="Tipo" htmlFor="f-kind">
            <select id="f-kind" className="input" value={f.kind} onChange={(e) => set({ kind: e.target.value })}>
              <option value="">Gastos e ingresos</option>
              <option value="expense">Solo gastos</option>
              <option value="income">Solo ingresos</option>
            </select>
          </Field>
          <Field label="Clasificación" htmlFor="f-cls">
            <select id="f-cls" className="input" value={f.classification} onChange={(e) => set({ classification: e.target.value })}>
              <option value="">Todas</option>
              <option value="committed">Comprometidos</option>
              <option value="essential">Esenciales</option>
              <option value="occasional">Ocasionales</option>
              <option value="discretionary">Gustos</option>
              <option value="excluded">Excluidos</option>
              <option value="unclassified">Sin clasificar</option>
            </select>
          </Field>
          <Field label="Origen" htmlFor="f-org">
            <select id="f-org" className="input" value={f.origin} onChange={(e) => set({ origin: e.target.value })}>
              <option value="">Todos</option>
              <option value="manual">Cargados a mano</option>
              <option value="imported">Importados</option>
              <option value="edited">Importados y editados</option>
            </select>
          </Field>
          <div className="flex items-end">
            <button type="button" className="btn-ghost w-full" onClick={() => { setAllMonths(false); setF({ month: currentMonth(), q: '', category_id: '', account_id: '', kind: '', classification: '', origin: '', page: 1 }) }}>
              Limpiar filtros
            </button>
          </div>
        </div>
      </Card>

      {meta && (
        <div className="flex flex-wrap items-center gap-2 text-sm text-slate-400">
          <span>{meta.total} movimientos</span>
          {Object.entries(meta.totals).map(([cur, kinds]) => (
            <Badge key={cur}>
              {cur}:{' '}
              {Object.entries(kinds).map(([k, m]) => `${k === 'expense' ? 'gastos' : 'ingresos'} ${money(m)}`).join(' · ')}
            </Badge>
          ))}
        </div>
      )}
      {error && <InlineError>{error}</InlineError>}
      {list.error && <InlineError>{list.error}</InlineError>}

      <Card className="!p-0 overflow-hidden">
        {list.loading && !list.data && <EmptyState>Cargando…</EmptyState>}
        {list.data && rows.length === 0 && <EmptyState>No hay movimientos con esos filtros.</EmptyState>}
        {rows.length > 0 && (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[56rem] text-left text-sm">
              <thead>
                <tr className="border-b border-ink-500 text-xs uppercase tracking-[0.1em] text-slate-500">
                  {['Fecha', 'Descripción', 'Categoría', 'Cuenta', 'Tipo', 'Importe', ''].map((h, i) => (
                    <th key={i} className={`px-4 py-3 font-medium ${h === 'Importe' ? 'text-right' : ''}`}>{h}</th>
                  ))}
                </tr>
              </thead>
              <tbody>
                {rows.map((t) => (
                  <tr key={t.id} className="border-b border-ink-600 align-top">
                    <td className="num whitespace-nowrap px-4 py-3 text-slate-400">{formatDate(t.date)}</td>
                    <td className="px-4 py-3">
                      <span className="text-slate-100">{t.description}</span>
                      <span className="ml-2 inline-flex gap-1 align-middle">
                        {t.manual && <Badge tone="manual">a mano</Badge>}
                        {t.edited && <Badge tone="neutral">editado</Badge>}
                        {t.pending && <Badge tone="warn">pendiente</Badge>}
                      </span>
                      {t.note && <p className="mt-0.5 text-xs text-slate-500">{t.note}</p>}
                    </td>
                    <td className="px-4 py-3 text-slate-300">{t.category?.name ?? <span className="text-slate-500">—</span>}</td>
                    <td className="px-4 py-3 text-slate-300">{t.account.name}</td>
                    <td className="px-4 py-3">{t.kind === 'income' ? <Badge tone="ok">Ingreso</Badge> : <KindBadge kind={t.classification} />}</td>
                    <td className={`num whitespace-nowrap px-4 py-3 text-right ${t.kind === 'income' ? 'text-emerald-400' : 'text-slate-100'}`}>
                      {t.kind === 'income' ? '+' : '−'}{money(t.amount)}
                    </td>
                    <td className="whitespace-nowrap px-4 py-3 text-right">
                      <button type="button" className="btn-ghost btn-sm" onClick={() => setEditing(t)}>Editar</button>
                      {t.manual && <span className="ml-1.5"><ConfirmButton onConfirm={() => remove(t)}>Borrar</ConfirmButton></span>}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>

      {meta && meta.pages > 1 && (
        <div className="flex items-center justify-center gap-3">
          <button type="button" className="btn-ghost btn-sm" disabled={f.page <= 1} onClick={() => setF((s) => ({ ...s, page: s.page - 1 }))}>‹ Anterior</button>
          <span className="text-sm text-slate-400">Página {meta.page} de {meta.pages}</span>
          <button type="button" className="btn-ghost btn-sm" disabled={f.page >= meta.pages} onClick={() => setF((s) => ({ ...s, page: s.page + 1 }))}>Siguiente ›</button>
        </div>
      )}

      {editing && (
        <TxForm
          tx={editing === 'new' ? null : editing}
          prefill={editing === 'new' ? initial.newTx : undefined}
          accounts={accounts.data ?? []}
          categories={categories.data ?? []}
          reloadLists={() => { accounts.reload(); categories.reload() }}
          onClose={() => setEditing(null)}
          onSaved={() => { setEditing(null); list.reload() }}
        />
      )}
    </div>
  )
}
