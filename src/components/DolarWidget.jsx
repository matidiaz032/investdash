import React, { useState } from 'react'
import { formatARS } from '../utils/formatters.js'

const TYPES = [
  { key: 'cripto', label: 'Cripto', hint: 'El más relevante para comprar USDT', accent: 'text-emerald-400' },
  { key: 'mep', label: 'MEP', hint: 'Para operar en Balanz', accent: 'text-sky-400' },
  { key: 'blue', label: 'Blue', hint: 'Referencia', accent: 'text-slate-300' },
  { key: 'oficial', label: 'Oficial', hint: 'Referencia', accent: 'text-slate-300' },
]

function QuoteBox({ type, quote, loading }) {
  return (
    <div className="rounded-lg border border-ink-500/70 bg-ink-700/60 p-3">
      <div className="flex items-baseline justify-between">
        <p className="text-xs font-semibold uppercase tracking-wide text-slate-400">{type.label}</p>
        {loading && <span className="h-2 w-2 animate-pulse rounded-full bg-slate-500" />}
      </div>
      {loading ? (
        <div className="mt-2 h-6 w-24 animate-pulse rounded bg-ink-500" />
      ) : quote ? (
        <>
          <p className={`num mt-1 text-lg font-bold ${type.accent}`}>{formatARS(quote.venta)}</p>
          <p className="num mt-0.5 text-[11px] text-slate-500">
            compra {formatARS(quote.compra)} · venta {formatARS(quote.venta)}
          </p>
        </>
      ) : (
        <p className="mt-2 text-sm text-slate-600">sin dato</p>
      )}
      <p className="mt-1.5 text-[11px] leading-tight text-slate-500">{type.hint}</p>
    </div>
  )
}

export default function DolarWidget({ dolar }) {
  const { quotes, status, error, source, updatedAt, refresh, manualRate, setManualRate, rate, rateSource, backend } = dolar
  const [saveError, setSaveError] = useState(null)
  const [draft, setDraft] = useState('')
  const loading = status === 'loading'

  const applyManual = async (e) => {
    e.preventDefault()
    setSaveError(null)
    try {
      await setManualRate(draft)
      setDraft('')
    } catch (err) {
      setSaveError(err.message)
    }
  }
  const clearManual = async () => {
    setSaveError(null)
    try {
      await setManualRate(null)
    } catch (err) {
      setSaveError(err.message)
    }
  }

  return (
    <section className="card">
      <header className="mb-4 flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 className="card-title">Cotización del dólar</h2>
          <p className="mt-0.5 text-xs text-slate-500">
            {status === 'ok' && source && (
              <>
                Fuente: {source}
                {updatedAt && ` · ${new Date(updatedAt).toLocaleString('es-AR', { dateStyle: 'short', timeStyle: 'short' })}`}
              </>
            )}
            {loading && 'Consultando cotizaciones…'}
            {status === 'error' && 'No se pudo obtener la cotización automática'}
          </p>
        </div>
        <button type="button" onClick={refresh} disabled={loading} className="btn-ghost !py-1.5 !text-xs">
          <span className={loading ? 'inline-block animate-spin' : 'inline-block'}>↻</span>
          Actualizar
        </button>
      </header>

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        {TYPES.map((t) => (
          <QuoteBox key={t.key} type={t} quote={quotes[t.key]} loading={loading} />
        ))}
      </div>

      {status === 'error' && (
        <div className="mt-4 rounded-lg border border-amber-800/60 bg-amber-950/30 p-3 text-sm text-amber-200">
          <p className="font-semibold">Cotización automática no disponible</p>
          <p className="mt-0.5 text-xs leading-snug opacity-90">
            {error} — cargá el valor a mano abajo y se usa en todos los cálculos.
          </p>
        </div>
      )}

      <form onSubmit={applyManual} className="mt-4 flex flex-wrap items-end gap-3 border-t border-ink-600 pt-4">
        <div className="min-w-[10rem] flex-1">
          <label className="label" htmlFor="manual-rate">
            Cotización manual (ARS por USD)
          </label>
          <input
            id="manual-rate"
            className="input num"
            inputMode="decimal"
            placeholder={String(Math.round(rate))}
            value={draft}
            onChange={(e) => setDraft(e.target.value)}
          />
        </div>
        <button type="submit" className="btn-ghost" disabled={!draft.trim()}>
          Fijar
        </button>
        {manualRate != null && (
          <button type="button" className="btn-ghost" onClick={clearManual}>
            Quitar la manual de hoy
          </button>
        )}
      </form>
      {saveError && <p className="mt-2 text-xs text-red-300">{saveError}</p>}

      <p className="mt-3 text-xs text-slate-500">
        Cotización en uso:{' '}
        <span className="num font-semibold text-slate-300">{formatARS(rate)}</span>{' '}
        <span className="text-slate-600">
          (
          {rateSource === 'manual'
            ? `manual · ${backend?.date ?? ''}`
            : rateSource === 'official'
              ? `oficial (compra) · ${backend?.date ?? ''}`
              : rateSource === 'fallback'
                ? 'valor por defecto: el backend no tiene cotización'
                : `referencia de mercado · ${rateSource}`}
          )
        </span>
      </p>
      <p className="mt-1 text-xs text-slate-600">
        Es la misma cotización que usa el área Presupuesto (se guarda en el backend). Las cajas de arriba son referencia de mercado.
      </p>
    </section>
  )
}
