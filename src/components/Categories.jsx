import React, { useEffect, useState } from 'react'
import { Badge, Card, ConfirmButton, EmptyState, Field, InlineError, KindBadge, Modal, PageHeader, Segmented } from './ui.jsx'
import Classification from './Classification.jsx'
import LevelGuide from './LevelGuide.jsx'
import { useApiGet } from '../hooks/useApiGet.js'
import { api, amount } from '../utils/api.js'
import { formatARS, formatPct, formatUSD } from '../utils/formatters.js'
import { LEVELS } from '../utils/levels.js'

const KIND_OPTIONS = [{ value: '', label: 'Sin regla' }, ...LEVELS.map((l) => ({ value: l.key, label: l.label }))]
const ROLES = [
  { value: '', label: 'Sin rol' },
  { value: 'fixed', label: 'Fijos' },
  { value: 'available', label: 'Disponible' },
  { value: 'other', label: 'Otro' },
]
const money = (m) => (m.currency === 'ARS' ? formatARS(amount(m)) : formatUSD(amount(m)))

/** Corre una acción mostrando el error en línea; devuelve true si salió bien. */
function useAction() {
  const [error, setError] = useState(null)
  const [busy, setBusy] = useState(false)
  const run = async (fn) => {
    setBusy(true)
    setError(null)
    try {
      await fn()
      return true
    } catch (e) {
      setError(e.message)
      return false
    } finally {
      setBusy(false)
    }
  }
  return { run, error, busy, setError }
}

function CategoryDetail({ category, categories, onChanged, onGone }) {
  const concepts = useApiGet(`/classification/concepts?category_id=${category.id}`)
  const { run, error, busy } = useAction()
  const [name, setName] = useState(category.name)
  const [mergeInto, setMergeInto] = useState('')
  useEffect(() => setName(category.name), [category.id, category.name])

  const refresh = () => { concepts.reload(); onChanged() }
  const setDefault = (kind) => run(async () => {
    if (kind === '') await api(`/kind-rules/${category.default_rule_id}`, { method: 'DELETE' })
    else await api('/kind-rules', { method: 'PUT', body: { category_id: category.id, kind } })
    refresh()
  })
  const setConcept = (c, kind) => run(async () => {
    if (kind === '') {
      if (c.rule_id) await api(`/kind-rules/${c.rule_id}`, { method: 'DELETE' })
    } else {
      await api('/kind-rules', { method: 'PUT', body: { category_id: category.id, kind, concept: c.concept.sample } })
    }
    refresh()
  })
  const setSeasonal = (c, seasonal) => run(async () => {
    await api('/kind-rules', { method: 'PUT', body: { category_id: category.id, kind: 'committed', concept: c.concept.sample, seasonal } })
    refresh()
  })

  return (
    <Card
      title={category.name}
      subtitle={`${category.transactions} movimientos`}
      action={
        <div className="flex flex-wrap items-center gap-2">
          <ConfirmButton
            disabled={category.transactions > 0}
            onConfirm={() => run(async () => { await api(`/categories/${category.id}`, { method: 'DELETE' }); onGone() })}
          >
            Borrar categoría
          </ConfirmButton>
        </div>
      }
    >
      <div className="grid grid-cols-1 gap-5 lg:grid-cols-2">
        <Field label="Nombre" htmlFor="cat-name">
          <div className="flex gap-2">
            <input id="cat-name" className="input" value={name} onChange={(e) => setName(e.target.value)} />
            <button type="button" className="btn-ghost" disabled={busy || !name.trim() || name.trim() === category.name}
              onClick={() => run(async () => { await api(`/categories/${category.id}`, { method: 'PUT', body: { name } }); onChanged() })}>
              Renombrar
            </button>
          </div>
        </Field>
        <Field label="Fusionar con otra categoría" hint="Pasa todos sus movimientos a la otra y borra esta.">
          <div className="flex gap-2">
            <select className="input" value={mergeInto} onChange={(e) => setMergeInto(e.target.value)} aria-label="Categoría destino">
              <option value="">Elegí el destino…</option>
              {categories.filter((c) => c.id !== category.id).map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </select>
            <ConfirmButton className="btn-ghost" confirmLabel="Sí, fusionar" disabled={!mergeInto}
              onConfirm={() => run(async () => { await api(`/categories/${category.id}/merge`, { method: 'POST', body: { into_id: Number(mergeInto) } }); onGone() })}>
              Fusionar
            </ConfirmButton>
          </div>
        </Field>
      </div>

      <div className="mt-6">
        <p className="label">Tipo por defecto de toda la categoría</p>
        <Segmented label="Tipo por defecto" value={category.default_kind ?? ''} onChange={setDefault} options={KIND_OPTIONS} />
        <p className="mt-2 text-sm text-slate-400">Cada concepto de abajo puede tener su propia regla, que le gana a esta.</p>
      </div>
      <InlineError>{error}</InlineError>

      <div className="mt-6">
        <p className="label">Conceptos</p>
        {concepts.loading && !concepts.data && <EmptyState>Cargando…</EmptyState>}
        {concepts.data && concepts.data.length === 0 && <EmptyState>Esta categoría no tiene gastos todavía.</EmptyState>}
        {concepts.data && concepts.data.length > 0 && (
          <div className="-mx-4 overflow-x-auto sm:mx-0">
            <table className="w-full min-w-[40rem] text-left text-sm">
              <thead>
                <tr className="border-b border-ink-500 text-xs uppercase tracking-[0.1em] text-slate-500">
                  {['Concepto', 'Meses', 'Promedio', 'Variación', 'Vigente', 'Regla del concepto', 'Estacional'].map((h) => <th key={h} className="px-3 py-2 font-medium">{h}</th>)}
                </tr>
              </thead>
              <tbody>
                {concepts.data.map((c) => (
                  <tr key={`${c.concept.key}-${c.currency}`} className="border-b border-ink-600 align-middle">
                    <td className="px-3 py-2 text-slate-100">{c.concept.sample}</td>
                    <td className="num px-3 py-2 text-slate-400">{c.months_present}/{c.window_months}</td>
                    <td className="num px-3 py-2 text-slate-200">{money(c.average_monthly)}</td>
                    <td className="num px-3 py-2 text-slate-400">{formatPct(c.variation, 0)}</td>
                    <td className="px-3 py-2">
                      <span className="inline-flex items-center gap-1.5">
                        <KindBadge kind={c.kind ?? 'unclassified'} />
                        {c.rule === 'category' && <span className="text-xs text-slate-500">heredado</span>}
                      </span>
                    </td>
                    <td className="px-3 py-2">
                      <select className="input !h-8 !w-auto !py-0 text-xs" value={c.rule === 'concept' ? c.kind : ''} disabled={busy}
                        onChange={(e) => setConcept(c, e.target.value)} aria-label={`Regla de ${c.concept.sample}`}>
                        <option value="">{c.rule === 'category' ? 'Heredar de la categoría' : 'Sin regla'}</option>
                        {LEVELS.map((l) => <option key={l.key} value={l.key}>{l.label}</option>)}
                      </select>
                    </td>
                    <td className="px-3 py-2">
                      {c.rule === 'concept' && c.kind === 'committed' ? (
                        <label className="flex items-center gap-2 text-xs text-slate-300" title="Su monto depende de la época del año (luz, gas)">
                          <input type="checkbox" className="h-4 w-4 accent-primary" checked={c.seasonal} disabled={busy} onChange={(e) => setSeasonal(c, e.target.checked)} />
                          estacional
                        </label>
                      ) : (
                        <span className="text-xs text-slate-600">—</span>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </Card>
  )
}

function Accounts() {
  const accounts = useApiGet('/accounts')
  const { run, error, busy } = useAction()
  const [editing, setEditing] = useState(null) // { id, name }
  const [adding, setAdding] = useState(false)
  const [newName, setNewName] = useState('')
  const [newRole, setNewRole] = useState('')

  return (
    <Card
      title="Billeteras"
      subtitle="El rol dice de dónde sale cada tipo de gasto: 'Fijos' es donde vive la plata de los fijos; 'Disponible', la de los gastos libres."
      action={<button type="button" className="btn-ghost btn-sm" onClick={() => setAdding(true)}>+ Nueva billetera</button>}
    >
      <InlineError>{error}</InlineError>
      {accounts.loading && !accounts.data && <EmptyState>Cargando…</EmptyState>}
      {accounts.data && (
        <div className="-mx-4 overflow-x-auto sm:mx-0">
          <table className="w-full min-w-[36rem] text-left text-sm">
            <thead>
              <tr className="border-b border-ink-500 text-xs uppercase tracking-[0.1em] text-slate-500">
                {['Billetera', 'Moneda', 'Saldo (último export)', 'Rol', ''].map((h) => <th key={h} className="px-3 py-2 font-medium">{h}</th>)}
              </tr>
            </thead>
            <tbody>
              {accounts.data.map((a) => (
                <tr key={a.id} className="border-b border-ink-600">
                  <td className="px-3 py-2 text-slate-100">{a.name}</td>
                  <td className="px-3 py-2 text-slate-400">{a.currency ?? '—'}</td>
                  <td className="num px-3 py-2 text-slate-300">{a.latest_balance ? money(a.latest_balance) : '—'}</td>
                  <td className="px-3 py-2">
                    <select className="input !h-8 !w-auto !py-0 text-xs" value={a.role ?? ''} disabled={busy} aria-label={`Rol de ${a.name}`}
                      onChange={(e) => run(async () => { await api(`/accounts/${a.id}`, { method: 'PATCH', body: { role: e.target.value || null } }); accounts.reload() })}>
                      {ROLES.map((r) => <option key={r.value} value={r.value}>{r.label}</option>)}
                    </select>
                  </td>
                  <td className="px-3 py-2 text-right">
                    <button type="button" className="btn-ghost btn-sm" onClick={() => setEditing({ id: a.id, name: a.name })}>Renombrar</button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {editing && (
        <Modal title="Renombrar billetera" onClose={() => setEditing(null)}
          footer={<><button className="btn-ghost" onClick={() => setEditing(null)}>Cancelar</button>
            <button className="btn-primary" disabled={busy || !editing.name.trim()} onClick={async () => { if (await run(async () => { await api(`/accounts/${editing.id}`, { method: 'PUT', body: { name: editing.name } }); accounts.reload() })) setEditing(null) }}>Guardar</button></>}>
          <Field label="Nombre" htmlFor="acc-rename"><input id="acc-rename" className="input" autoFocus value={editing.name} onChange={(e) => setEditing({ ...editing, name: e.target.value })} /></Field>
          <InlineError>{error}</InlineError>
        </Modal>
      )}
      {adding && (
        <Modal title="Nueva billetera" onClose={() => setAdding(false)}
          footer={<><button className="btn-ghost" onClick={() => setAdding(false)}>Cancelar</button>
            <button className="btn-primary" disabled={busy || !newName.trim()} onClick={async () => { if (await run(async () => { await api('/accounts', { method: 'POST', body: { name: newName, role: newRole || null } }); accounts.reload() })) { setAdding(false); setNewName(''); setNewRole('') } }}>Crear</button></>}>
          <div className="grid gap-4">
            <Field label="Nombre" htmlFor="acc-new"><input id="acc-new" className="input" autoFocus value={newName} onChange={(e) => setNewName(e.target.value)} /></Field>
            <Field label="Rol" htmlFor="acc-role">
              <select id="acc-role" className="input" value={newRole} onChange={(e) => setNewRole(e.target.value)}>{ROLES.map((r) => <option key={r.value} value={r.value}>{r.label}</option>)}</select>
            </Field>
          </div>
          <InlineError>{error}</InlineError>
        </Modal>
      )}
    </Card>
  )
}

export default function Categories({ initial = {} }) {
  const categories = useApiGet('/categories')
  const suggestions = useApiGet('/classification/suggestions')
  const [selected, setSelected] = useState(null)
  const [creating, setCreating] = useState(false)
  const [newName, setNewName] = useState('')
  const create = useAction()

  const list = categories.data ?? []
  const current = list.find((c) => c.id === selected) ?? null
  useEffect(() => {
    if (selected == null && list.length) setSelected(list[0].id)
  }, [list, selected])

  const mark = async (item, kind) => {
    await api('/kind-rules', { method: 'PUT', body: { category_id: item.category.id, kind, ...(item.scope === 'concept' ? { concept: item.concept.sample } : {}) } })
    suggestions.reload()
    categories.reload()
  }

  const changed = () => { categories.reload(); suggestions.reload() }

  return (
    <div className="space-y-6">
      <PageHeader
        title="Categorías y reglas"
        subtitle="En qué nivel cae cada gasto: comprometido, esencial, ocasional, gustos o excluido. Lo mismo que hacés con la API, pero con tablero."
        action={<button type="button" className="btn-primary" onClick={() => setCreating(true)}>+ Nueva categoría</button>}
      />

      <LevelGuide defaultOpen={Boolean(initial.pending)} />

      {(initial.pending || (suggestions.data?.length ?? 0) > 0) && (
        <Classification
          pending={{ items: suggestions.data ?? [], error: suggestions.error, loading: suggestions.loading && !suggestions.data }}
          onMark={mark}
        />
      )}

      <div className="grid grid-cols-1 gap-6 lg:grid-cols-[18rem_minmax(0,1fr)]">
        <Card title="Categorías" className="h-fit">
          {categories.loading && !categories.data && <EmptyState>Cargando…</EmptyState>}
          <ul className="space-y-1">
            {list.map((c) => (
              <li key={c.id}>
                <button type="button" onClick={() => setSelected(c.id)}
                  className={`flex w-full items-center justify-between gap-2 rounded-md px-3 py-2 text-left text-sm ${selected === c.id ? 'bg-canvas text-slate-100' : 'text-slate-300'}`}>
                  <span className="truncate">{c.name}</span>
                  <span className="flex items-center gap-1.5">
                    {c.default_kind && <KindBadge kind={c.default_kind} />}
                    <Badge>{c.transactions}</Badge>
                  </span>
                </button>
              </li>
            ))}
          </ul>
        </Card>

        {current ? (
          <CategoryDetail key={current.id} category={current} categories={list} onChanged={changed} onGone={() => { setSelected(null); changed() }} />
        ) : (
          <EmptyState>Elegí una categoría para ver y editar sus reglas.</EmptyState>
        )}
      </div>

      <Accounts />

      {creating && (
        <Modal title="Nueva categoría" onClose={() => setCreating(false)}
          footer={<><button className="btn-ghost" onClick={() => setCreating(false)}>Cancelar</button>
            <button className="btn-primary" disabled={create.busy || !newName.trim()} onClick={async () => { if (await create.run(async () => { const j = await api('/categories', { method: 'POST', body: { name: newName } }); setSelected(j.data.id); changed() })) { setCreating(false); setNewName('') } }}>Crear</button></>}>
          <Field label="Nombre" htmlFor="cat-new"><input id="cat-new" className="input" autoFocus value={newName} onChange={(e) => setNewName(e.target.value)} /></Field>
          <InlineError>{create.error}</InlineError>
        </Modal>
      )}
    </div>
  )
}
