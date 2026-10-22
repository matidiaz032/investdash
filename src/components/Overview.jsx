import React, { useState } from 'react'
import { Alert, Badge, Card, EmptyState, KindBadge, PageHeader, Pill, ProgressBar } from './ui.jsx'
import { useApiGet } from '../hooks/useApiGet.js'
import { amount } from '../utils/api.js'
import { formatARS, formatDate, formatUSD, monthLabel } from '../utils/formatters.js'

const currentMonth = () => {
  const d = new Date()
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`
}
const shift = (month, n) => {
  const [y, m] = month.split('-').map(Number)
  const i = y * 12 + (m - 1) + n
  return `${Math.floor(i / 12)}-${String((i % 12) + 1).padStart(2, '0')}`
}

const INCOME_SOURCE = { collected: 'cobro real', invoiced: 'factura, sin cobro todavía', estimated: 'estimado por calendario', none: 'sin datos' }
const FX_SOURCE = { manual: 'cargada a mano', official: 'oficial', override: 'puntual', budge: 'real (Budge)' }

function Row({ label, value, sign, dim }) {
  return (
    <div className="flex items-baseline justify-between gap-3 py-1.5">
      <span className={`text-sm ${dim ? 'text-slate-500' : 'text-slate-300'}`}>
        {sign && <span className="mr-2 text-slate-500">{sign}</span>}
        {label}
      </span>
      <span className="num text-sm text-slate-100">{value}</span>
    </div>
  )
}

const BASIS = {
  previous: { title: 'Con el mes anterior', hint: 'Reacciona rápido a cómo te fue el último mes.' },
  average: { title: 'Con el promedio de 3 meses', hint: 'Más estable: un mes raro no te lo distorsiona.' },
}

/** Una vista del libre (superficie oscura del sistema): cada base hace su propio cálculo con lo que hay cargado. */
function View({ d, basis }) {
  const b = d.breakdown
  const r = d.references
  const left = amount(r.left_normal)
  const cards = b.cards.by_issuer
  const monthsLabel = d.basis_months.length ? d.basis_months.map((m) => monthLabel(m, { short: true })).join(', ') : 'sin meses'

  return (
    <Card tone="dark" title={BASIS[basis].title} subtitle={`${BASIS[basis].hint} Base: ${monthsLabel}.`}>
      <p className="label !text-on-dark-soft">Libre</p>
      <p className={`display-num -mt-1 text-6xl ${d.deficit ? '!text-red-400' : 'text-on-dark'}`}>{formatARS(amount(d.available))}</p>

      <div className="mt-5 divide-y divide-ink-600 border-t border-ink-600">
        <Row label="Ingreso (neto, en pesos)" value={formatARS(amount(b.income))} />
        <Row sign="−" label={`Aporte al fondo (${Math.round(b.fund_contribution.pct * 100)}%)`} value={formatARS(amount(b.fund_contribution.amount))} />
        <Row sign="−" label="Comprometido (servicios, etc.)" value={formatARS(amount(b.committed))} />
        <Row sign="−" label="Tarjetas que vencen" value={formatARS(amount(b.cards.total))} />
        <Row sign="−" label="Esencial" value={formatARS(amount(b.essential))} />
      </div>
      <ul className="mt-2 space-y-0.5 pl-5 text-xs text-on-dark-soft">
        {Object.values(cards).map((c) => (
          <li key={c.label} className="flex justify-between">
            <span>{c.label} · {c.source === 'statement' ? 'resumen' : 'solo cuotas conocidas'}</span>
            <span className="num">{formatARS(amount(c.amount))}</span>
          </li>
        ))}
      </ul>

      <div className="mt-5 rounded-md bg-surface-dark-elevated p-4">
        <p className="label !text-on-dark-soft">Referencia: se paga con el libre</p>
        <Row dim label="Ocasional (casa, materiales…)" value={formatARS(amount(r.occasional))} />
        <Row dim label="Gustos (lo primero que se recorta)" value={formatARS(amount(r.discretionary))} />
        <Row label="Si los gastás como siempre, queda" value={<span className={left < 0 ? 'text-red-400' : ''}>{formatARS(left)}</span>} />
      </div>
    </Card>
  )
}

function Scenarios({ d }) {
  const fundPct = amount(d.fund.target) > 0 ? amount(d.fund.current) / amount(d.fund.target) : 0
  return (
    <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
      <Card title="Qué hacer con el libre" subtitle="Escenarios para comparar (sobre la vista de promedio). La app no elige por vos.">
        {d.options.length === 0 ? (
          <EmptyState>Sin libre positivo no hay escenarios: el mes no cierra con lo comprometido y lo esencial.</EmptyState>
        ) : (
          <ul className="space-y-2">
            {d.options.map((o) => (
              <li key={o.key} className="rounded-md border border-ink-500 bg-canvas p-3">
                <p className="text-sm font-medium text-slate-100">{o.label}</p>
                <p className="num mt-1 text-xs text-slate-400">
                  {amount(o.extra_to_fund) > 0 && `Al fondo +${formatARS(amount(o.extra_to_fund))} · `}
                  {amount(o.extra_to_savings) > 0 && `Al ahorro +${formatARS(amount(o.extra_to_savings))} · `}
                  libre {formatARS(amount(o.free))}
                </p>
              </li>
            ))}
          </ul>
        )}
      </Card>
      <Card title="Fondo de emergencia">
        <ProgressBar value={fundPct} />
        <p className="num mt-3 text-sm text-slate-200">
          {formatARS(amount(d.fund.current))} de {formatARS(amount(d.fund.target))}
        </p>
        <p className="mt-1 text-sm text-slate-400">
          Faltan {formatARS(amount(d.fund.gap))}
          {d.fund.months_to_target_at_minimum != null && ` · ${d.fund.months_to_target_at_minimum} meses solo con el aporte mínimo`}
        </p>
      </Card>
    </div>
  )
}

/** Gasto del mes por categoría: barras de una sola tonalidad (es magnitud, no identidad) y un clic lleva a sus movimientos. */
function ByCategory({ month, go }) {
  const r = useApiGet(`/reports/spending?month=${month}`)
  const [cur, setCur] = useState('ARS')
  const all = r.data?.by_category ?? {}
  const currencies = Object.keys(all)
  const rows = all[cur] ?? all[currencies[0]] ?? []
  const shown = rows.length ? (all[cur] ? cur : currencies[0]) : cur
  const max = Math.max(1, ...rows.map((c) => amount(c.total)))
  const total = rows.reduce((a, c) => a + amount(c.total), 0)
  const money = (m) => (shown === 'ARS' ? formatARS(amount(m)) : formatUSD(amount(m)))

  return (
    <Card
      title="Gasto por categoría"
      subtitle={`${monthLabel(month)} · sin lo excluido y sin contar dos veces los pagos de tarjeta. Tocá una categoría para ver sus movimientos.`}
      action={
        currencies.length > 1 && (
          <div className="flex gap-1">
            {currencies.map((c) => (
              <button key={c} type="button" onClick={() => setCur(c)} className={`tab !py-1 ${shown === c ? 'tab-active' : ''}`}>
                {c}
              </button>
            ))}
          </div>
        )
      }
    >
      {r.error && <p className="text-sm text-red-400">{r.error}</p>}
      {r.loading && !r.data && <EmptyState>Cargando…</EmptyState>}
      {r.data && rows.length === 0 && <EmptyState>No hay gastos cargados en {monthLabel(month)}.</EmptyState>}
      {rows.length > 0 && (
        <>
          <p className="num mb-3 text-sm text-slate-400">Total {money({ amount: String(total) })}</p>
          <ul className="space-y-1.5">
            {rows.map((c) => (
              <li key={c.category}>
                <button
                  type="button"
                  onClick={() => go('movimientos', { month, category_id: c.category_id ?? 0, kind: 'expense' })}
                  className="group grid w-full grid-cols-[minmax(0,9rem)_1fr_6.5rem] items-center gap-3 rounded-md px-2 py-1.5 text-left sm:grid-cols-[minmax(0,12rem)_1fr_7rem_7rem]"
                >
                  <span className="truncate text-sm text-slate-100">{c.category}</span>
                  <span className="h-2.5 rounded-sm bg-ink-600">
                    <span className="block h-full rounded-sm bg-primary" style={{ width: `${Math.max(2, (amount(c.total) / max) * 100)}%` }} />
                  </span>
                  <span className="num text-right text-sm text-slate-100">{money(c.total)}</span>
                  <span className="hidden gap-1 sm:flex">
                    {Object.keys(c.kinds).map((k) => (
                      <KindBadge key={k} kind={k} />
                    ))}
                  </span>
                </button>
              </li>
            ))}
          </ul>
        </>
      )}
    </Card>
  )
}

export default function Overview({ go }) {
  const [month, setMonth] = useState(currentMonth)
  const prev = useApiGet(`/availability?month=${month}&basis=previous`)
  const avg = useApiGet(`/availability?month=${month}&basis=average`)
  const pending = useApiGet('/classification/suggestions?scope=concept')
  const d = avg.data
  const dPrev = prev.data
  const plan = avg
  const pendingCount = pending.meta?.count ?? 0

  return (
    <div className="space-y-6">
      <PageHeader
        title="Resumen del mes"
        subtitle="El libre del mes calculado de dos formas, en qué se va la plata y qué decisiones quedan pendientes."
        action={
          <div className="flex items-center gap-2">
            <button type="button" className="btn-ghost !px-3" onClick={() => setMonth(shift(month, -1))} aria-label="Mes anterior">‹</button>
            <span className="display-num min-w-[9rem] text-center text-2xl">{monthLabel(month)}</span>
            <button type="button" className="btn-ghost !px-3" onClick={() => setMonth(shift(month, 1))} aria-label="Mes siguiente">›</button>
          </div>
        }
      />

      {d?.alerts?.map((a) => (
        <Alert key={a.code} level="danger" title={a.message} />
      ))}
      {plan.error && !d && (
        <Alert level="warning" title="No se pudo calcular el disponible">
          {plan.error}{' '}
          <button type="button" className="underline" onClick={() => go('ingreso')}>
            Cargar la cotización
          </button>
        </Alert>
      )}
      {plan.loading && !d && <EmptyState>Calculando…</EmptyState>}

      {d && dPrev && (
        <>
          <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <View d={dPrev} basis="previous" />
            <View d={d} basis="average" />
          </div>
          <Scenarios d={d} />
        </>
      )}

      {/* callout-card-coral: reservado para lo que requiere una decisión tuya */}
      {pendingCount > 0 && (
        <div className="flex flex-wrap items-center justify-between gap-4 rounded-lg bg-primary p-6 text-white sm:p-8">
          <div>
            <p className="font-display text-3xl !text-white">{pendingCount} conceptos sin clasificar</p>
            <p className="mt-1 text-sm text-white/90">Mientras no los marques, cuentan como esencial (conservador).</p>
          </div>
          <button type="button" className="btn bg-canvas text-slate-100" onClick={() => go('categorias', { pending: true })}>
            Clasificar ahora
          </button>
        </div>
      )}

      <ByCategory month={month} go={go} />

      {d?.warnings?.length > 0 && (
        <Alert level="warning" title="Ojo con estos supuestos">
          {d.warnings.join(' · ')}
        </Alert>
      )}

      {d && (
        <div className="flex flex-wrap gap-2">
          <Pill>Ingreso: {INCOME_SOURCE[d.sources.income.source] ?? d.sources.income.source} ({d.sources.income.work_month})</Pill>
          {d.sources.income.usd && <Pill>USD {d.sources.income.usd.amount}</Pill>}
          <Pill>Cotización de hoy ({FX_SOURCE[d.sources.fx.source] ?? d.sources.fx.source}): {d.sources.fx.buy}</Pill>
          <Pill>
            Ingreso valuado a {d.sources.income_fx.rate} (
            {d.sources.income_fx.source === 'budge' ? `conversión real del ${formatDate(d.sources.income_fx.date)}` : FX_SOURCE[d.sources.income_fx.source] ?? d.sources.income_fx.source})
          </Pill>
          <Pill>Gasto promediado de: {d.sources.spending_months.length ? d.sources.spending_months.join(', ') : 'sin meses'}</Pill>
          {d.seasonal && <Badge tone="neutral">Comprometidos estacionales: {d.seasonal.concepts.join(', ')}</Badge>}
        </div>
      )}
    </div>
  )
}
