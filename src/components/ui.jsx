import React from 'react'

/** tone="dark" = product-mockup-card-dark de DESIGN.md (el ritmo crema → oscuro). */
export function Card({ title, subtitle, action, children, className = '', tone = 'light' }) {
  return (
    <section className={`${tone === 'dark' ? 'card-dark' : 'card'} ${className}`}>
      {(title || action) && (
        <header className="mb-4 flex flex-wrap items-start justify-between gap-3">
          <div>
            {title && <h2 className="card-title">{title}</h2>}
            {subtitle && <p className="mt-1 text-sm text-slate-400">{subtitle}</p>}
          </div>
          {action}
        </header>
      )}
      {children}
    </section>
  )
}

/** Encabezado de pantalla: título serif grande + una línea que explica qué se hace acá. */
export function PageHeader({ title, subtitle, action }) {
  return (
    <div className="flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 className="text-4xl sm:text-5xl">{title}</h1>
        {subtitle && <p className="mt-1 max-w-3xl text-sm text-slate-400">{subtitle}</p>}
      </div>
      {action}
    </div>
  )
}

/** badge-pill. `tone`: neutral | committed | essential | occasional | discretionary | excluded | warn | ok | manual */
const BADGE_TONES = {
  neutral: 'bg-ink-700 text-slate-200',
  committed: 'bg-primary text-white',
  essential: 'bg-accent-teal/30 text-sky-200',
  occasional: 'bg-ink-500 text-slate-100',
  discretionary: 'bg-accent-amber/25 text-amber-300',
  excluded: 'border border-ink-500 text-slate-500',
  warn: 'bg-amber-950 text-amber-200',
  ok: 'bg-emerald-950 text-emerald-200',
  manual: 'bg-surface-dark text-on-dark',
}
export function Badge({ tone = 'neutral', children, title }) {
  return (
    <span title={title} className={`inline-flex items-center whitespace-nowrap rounded-full px-2.5 py-0.5 text-xs font-medium ${BADGE_TONES[tone] ?? BADGE_TONES.neutral}`}>
      {children}
    </span>
  )
}

const KIND = {
  committed: ['committed', 'Comprometido'], essential: ['essential', 'Esencial'], occasional: ['occasional', 'Ocasional'],
  discretionary: ['discretionary', 'Gustos'], excluded: ['excluded', 'Excluido'], unclassified: ['warn', 'Sin clasificar'],
}
export function KindBadge({ kind }) {
  if (!kind) return null
  const [tone, label] = KIND[kind] ?? ['neutral', kind]
  return <Badge tone={tone}>{label}</Badge>
}

/** Selector segmentado (category-tab). */
export function Segmented({ value, onChange, options, label }) {
  return (
    <div className="inline-flex gap-1 rounded-md bg-ink-700 p-1" role="group" aria-label={label}>
      {options.map((o) => (
        <button
          key={o.value}
          type="button"
          onClick={() => onChange(o.value)}
          className={`rounded px-3 py-1.5 text-sm font-medium transition ${value === o.value ? 'bg-canvas text-slate-100' : 'text-slate-400'}`}
        >
          {o.label}
        </button>
      ))}
    </div>
  )
}

/** Ventana modal para altas y ediciones. Se cierra con Esc o tocando el fondo. */
export function Modal({ title, onClose, children, footer, wide = false }) {
  React.useEffect(() => {
    const onKey = (e) => e.key === 'Escape' && onClose()
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [onClose])

  return (
    <div className="fixed inset-0 z-40 flex items-start justify-center overflow-y-auto bg-surface-dark/60 p-4 sm:p-10" onMouseDown={(e) => e.target === e.currentTarget && onClose()}>
      <div role="dialog" aria-modal="true" aria-label={title} className={`w-full ${wide ? 'max-w-3xl' : 'max-w-xl'} rounded-lg bg-canvas p-6 sm:p-8`}>
        <div className="mb-5 flex items-start justify-between gap-4">
          <h2 className="text-3xl">{title}</h2>
          <button type="button" onClick={onClose} aria-label="Cerrar" className="rounded-full border border-ink-500 px-2.5 text-lg leading-8 text-slate-400">
            ×
          </button>
        </div>
        {children}
        {footer && <div className="mt-6 flex flex-wrap justify-end gap-2 border-t border-ink-600 pt-5">{footer}</div>}
      </div>
    </div>
  )
}

/** Botón que pide confirmación en el mismo lugar (sin diálogos del navegador). */
export function ConfirmButton({ onConfirm, children, confirmLabel = 'Sí, borrar', className = 'btn-danger btn-sm', disabled }) {
  const [asking, setAsking] = React.useState(false)
  if (!asking) {
    return (
      <button type="button" disabled={disabled} className={className} onClick={() => setAsking(true)}>
        {children}
      </button>
    )
  }
  return (
    <span className="inline-flex items-center gap-1.5">
      <button type="button" className="btn-danger btn-sm" onClick={() => { setAsking(false); onConfirm() }}>
        {confirmLabel}
      </button>
      <button type="button" className="btn-ghost btn-sm" onClick={() => setAsking(false)}>
        Cancelar
      </button>
    </span>
  )
}

/** Mensaje de error de una acción (en línea, debajo del control que falló). */
export function InlineError({ children }) {
  return children ? <p className="mt-2 text-sm text-red-400">{children}</p> : null
}

export function Stat({ label, value, sub, accent = 'slate', hint }) {
  const accents = {
    slate: 'text-slate-100',
    ars: 'text-primary-active',
    usd: 'text-emerald-400',
    amber: 'text-amber-400',
  }
  return (
    <div className="card">
      <p className="label !mb-0">{label}</p>
      <p className={`display-num mt-2 text-4xl ${accents[accent] || accents.slate}`}>{value}</p>
      {sub && <p className="num mt-1 text-sm text-slate-400">{sub}</p>}
      {hint && <p className="mt-2 text-xs leading-snug text-slate-500">{hint}</p>}
    </div>
  )
}

const ALERT_STYLES = {
  warning: 'border-amber-800/60 bg-amber-950/30 text-amber-200',
  info: 'border-sky-800/60 bg-sky-950/30 text-sky-200',
  success: 'border-emerald-800/60 bg-emerald-950/30 text-emerald-200',
  danger: 'border-red-800/60 bg-red-950/30 text-red-200',
}
const ALERT_ICONS = { warning: '!', info: 'i', success: '✓', danger: '×' }

export function Alert({ level = 'info', title, children }) {
  return (
    <div className={`flex gap-3 rounded-lg border p-3 text-sm ${ALERT_STYLES[level] || ALERT_STYLES.info}`}>
      <span className="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full border border-current text-[11px] font-bold">
        {ALERT_ICONS[level] || 'i'}
      </span>
      <div className="min-w-0">
        {title && <p className="font-semibold">{title}</p>}
        {children && <p className="mt-0.5 leading-snug opacity-90">{children}</p>}
      </div>
    </div>
  )
}

export function ProgressBar({ value, milestones = [], target = 0, className = '' }) {
  const pct = Math.max(0, Math.min(1, value || 0)) * 100
  return (
    <div className={`relative ${className}`}>
      <div className="h-3 w-full overflow-hidden rounded-full bg-ink-600">
        <div
          className="h-full rounded-full bg-gradient-to-r from-blue-600 to-emerald-500 transition-[width] duration-700"
          style={{ width: `${pct}%` }}
        />
      </div>
      {target > 0 &&
        milestones
          .filter((m) => m.value < target)
          .map((m) => (
            <span
              key={m.value}
              title={m.label}
              className="absolute top-0 h-3 w-px bg-slate-400/70"
              style={{ left: `${(m.value / target) * 100}%` }}
            />
          ))}
    </div>
  )
}

export function Field({ label, hint, children, htmlFor }) {
  return (
    <div>
      <label className="label" htmlFor={htmlFor}>
        {label}
      </label>
      {children}
      {hint && <p className="mt-1 text-xs text-slate-500">{hint}</p>}
    </div>
  )
}

export function Pill({ children, color }) {
  return (
    <span className="badge !px-3 !py-1 !text-xs text-slate-300">
      {color && <span className="h-2 w-2 rounded-full" style={{ backgroundColor: color }} />}
      {children}
    </span>
  )
}

export function EmptyState({ children }) {
  return (
    <div className="rounded-lg border border-dashed border-ink-500 p-8 text-center text-sm text-slate-500">
      {children}
    </div>
  )
}

/** Tooltip compartido para todos los gráficos de Recharts. */
export function ChartTooltip({ active, payload, label, formatter }) {
  if (!active || !payload?.length) return null
  return (
    <div className="rounded-lg border border-ink-500 bg-ink-800/95 px-3 py-2 text-xs shadow-xl backdrop-blur">
      <p className="mb-1 font-semibold text-slate-200">{label}</p>
      {payload
        .filter((p) => p.value != null)
        .map((p) => (
          <p key={p.dataKey ?? p.name} className="num flex items-center gap-2 text-slate-300">
            <span className="h-2 w-2 rounded-full" style={{ backgroundColor: p.color || p.fill }} />
            <span className="text-slate-400">{p.name}:</span>
            <span className="font-semibold text-slate-100">{formatter ? formatter(p.value, p) : p.value}</span>
          </p>
        ))}
    </div>
  )
}
