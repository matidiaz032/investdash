import React, { useState } from 'react'
import { Card, EmptyState } from './ui.jsx'
import { INSTRUMENTS } from '../utils/constants.js'
import { KEYS, allocate } from '../utils/calculations.js'
import { formatARS, formatDate, formatPct, formatUSD, parseNumberInput } from '../utils/formatters.js'

const n = (s) => {
  const v = parseNumberInput(s)
  return Number.isFinite(v) ? v : 0
}

/** Distribución implícita en un aporte ya registrado (por su reparto en ARS). */
function impliedDistribution(entry) {
  const total = KEYS.reduce((acc, k) => acc + (Number(entry.alloc?.[k]?.ars) || 0), 0)
  if (!total) return null
  return Object.fromEntries(KEYS.map((k) => [k, (Number(entry.alloc?.[k]?.ars) || 0) / total]))
}

function toCSV(rows) {
  const header = [
    'Fecha',
    'Ingreso ARS',
    'Aporte ARS',
    '% del ingreso',
    'Cotizacion USD',
    ...INSTRUMENTS.flatMap((i) => [`${i.short} ARS`, `${i.short} unidades (${i.currency})`]),
    'Acumulado aportado ARS',
  ]
  const body = rows.map((r) => [
    r.date,
    r.income ?? '',
    r.amount ?? '',
    r.income ? ((r.amount / r.income) * 100).toFixed(2) : '',
    r.rate ?? '',
    ...INSTRUMENTS.flatMap((i) => [
      (r.alloc?.[i.key]?.ars ?? 0).toFixed(2),
      (r.alloc?.[i.key]?.units ?? 0).toFixed(i.currency === 'ARS' ? 2 : 4),
    ]),
    r.runningTotal ?? '',
  ])
  // Punto y coma como separador: es lo que espera Excel en configuración regional es-AR.
  return [header, ...body].map((line) => line.map((c) => `"${String(c).replace(/"/g, '""')}"`).join(';')).join('\r\n')
}

function download(filename, content) {
  const blob = new Blob(['﻿' + content], { type: 'text/csv;charset=utf-8;' })
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = filename
  a.click()
  URL.revokeObjectURL(url)
}

function EditRow({ entry, onSave, onCancel }) {
  const [date, setDate] = useState(entry.date)
  const [income, setIncome] = useState(String(entry.income ?? ''))
  const [amount, setAmount] = useState(String(entry.amount ?? ''))
  const [rate, setRate] = useState(String(entry.rate ?? ''))

  const save = () => {
    const dist = impliedDistribution(entry)
    const amountNum = n(amount)
    const rateNum = n(rate)
    const alloc = dist ? allocate(amountNum, dist, rateNum) : entry.alloc
    onSave({ date, income: n(income), amount: amountNum, rate: rateNum, alloc })
  }

  return (
    <tr className="border-b border-ink-600 bg-ink-700/40">
      <td className="px-3 py-2">
        <input type="date" className="input !py-1 !text-xs" value={date} onChange={(e) => setDate(e.target.value)} />
      </td>
      <td className="px-3 py-2">
        <input className="input num !py-1 !text-xs" value={income} onChange={(e) => setIncome(e.target.value)} />
      </td>
      <td className="px-3 py-2">
        <input className="input num !py-1 !text-xs" value={amount} onChange={(e) => setAmount(e.target.value)} />
      </td>
      <td className="px-3 py-2">
        <input className="input num !py-1 !text-xs" value={rate} onChange={(e) => setRate(e.target.value)} />
      </td>
      <td colSpan={INSTRUMENTS.length + 1} className="px-3 py-2 text-xs text-slate-500">
        El reparto se recalcula manteniendo las proporciones originales.
      </td>
      <td className="px-3 py-2">
        <div className="flex justify-end gap-1.5">
          <button type="button" onClick={save} className="btn-primary !px-2.5 !py-1 !text-xs">
            Guardar
          </button>
          <button type="button" onClick={onCancel} className="btn-ghost !px-2.5 !py-1 !text-xs">
            Cancelar
          </button>
        </div>
      </td>
    </tr>
  )
}

export default function HistoryTable({ rows, onUpdate, onRemove }) {
  const [editing, setEditing] = useState(null)
  const [confirming, setConfirming] = useState(null)

  if (!rows.length) {
    return (
      <Card title="Historial de aportes">
        <EmptyState>Todavía no hay aportes registrados.</EmptyState>
      </Card>
    )
  }

  const totals = rows.reduce(
    (acc, r) => {
      acc.amount += Number(r.amount) || 0
      for (const i of INSTRUMENTS) acc.byKey[i.key] += Number(r.alloc?.[i.key]?.units) || 0
      return acc
    },
    { amount: 0, byKey: Object.fromEntries(INSTRUMENTS.map((i) => [i.key, 0])) }
  )

  return (
    <Card
      title="Historial de aportes"
      subtitle={`${rows.length} registros · ${formatARS(totals.amount)} aportados en total`}
      action={
        <button
          type="button"
          className="btn-ghost !py-1.5 !text-xs"
          onClick={() => download(`investdash-aportes-${new Date().toISOString().slice(0, 10)}.csv`, toCSV(rows))}
        >
          ↓ Exportar CSV
        </button>
      }
    >
      <div className="-mx-4 overflow-x-auto sm:-mx-5">
        <table className="w-full min-w-[52rem] text-left text-sm">
          <thead>
            <tr className="border-b border-ink-500 text-xs uppercase tracking-wide text-slate-500">
              <th className="px-3 py-2 font-medium">Fecha</th>
              <th className="px-3 py-2 font-medium">Ingreso</th>
              <th className="px-3 py-2 font-medium">Aporte</th>
              <th className="px-3 py-2 font-medium">Cotiz.</th>
              {INSTRUMENTS.map((i) => (
                <th key={i.key} className="px-3 py-2 font-medium">
                  <span className="flex items-center gap-1.5">
                    <span className="h-2 w-2 rounded-full" style={{ backgroundColor: i.color }} />
                    {i.short}
                  </span>
                </th>
              ))}
              <th className="px-3 py-2 font-medium">Acumulado</th>
              <th className="px-3 py-2 text-right font-medium">Acciones</th>
            </tr>
          </thead>
          <tbody>
            {rows.map((r) =>
              editing === r.id ? (
                <EditRow
                  key={r.id}
                  entry={r}
                  onCancel={() => setEditing(null)}
                  onSave={(patch) => {
                    onUpdate(r.id, patch)
                    setEditing(null)
                  }}
                />
              ) : (
                <tr key={r.id} className="border-b border-ink-700/60 last:border-0 hover:bg-ink-700/30">
                  <td className="num whitespace-nowrap px-3 py-2 text-slate-300">{formatDate(r.date)}</td>
                  <td className="num whitespace-nowrap px-3 py-2 text-slate-400">{formatARS(r.income)}</td>
                  <td className="num whitespace-nowrap px-3 py-2 font-semibold text-blue-400">
                    {formatARS(r.amount)}
                    {r.income > 0 && (
                      <span className="ml-1 text-[11px] font-normal text-slate-600">
                        {formatPct(r.amount / r.income, 1)}
                      </span>
                    )}
                  </td>
                  <td className="num whitespace-nowrap px-3 py-2 text-slate-400">{formatARS(r.rate)}</td>
                  {INSTRUMENTS.map((i) => {
                    const a = r.alloc?.[i.key] || { ars: 0, units: 0 }
                    return (
                      <td key={i.key} className="num whitespace-nowrap px-3 py-2">
                        <span className="block text-slate-300">{formatARS(a.ars)}</span>
                        {i.currency !== 'ARS' && (
                          <span className="block text-[11px] text-emerald-500/80">
                            {i.currency === 'USDT' ? `${(a.units || 0).toFixed(2)} USDT` : formatUSD(a.units)}
                          </span>
                        )}
                      </td>
                    )
                  })}
                  <td className="num whitespace-nowrap px-3 py-2 text-slate-400">{formatARS(r.runningTotal)}</td>
                  <td className="whitespace-nowrap px-3 py-2 text-right">
                    {confirming === r.id ? (
                      <span className="flex justify-end gap-1.5">
                        <button
                          type="button"
                          className="btn-danger !px-2.5 !py-1 !text-xs"
                          onClick={() => {
                            onRemove(r.id)
                            setConfirming(null)
                          }}
                        >
                          Confirmar
                        </button>
                        <button type="button" className="btn-ghost !px-2.5 !py-1 !text-xs" onClick={() => setConfirming(null)}>
                          No
                        </button>
                      </span>
                    ) : (
                      <span className="flex justify-end gap-1.5">
                        <button type="button" className="btn-ghost !px-2.5 !py-1 !text-xs" onClick={() => setEditing(r.id)}>
                          Editar
                        </button>
                        <button type="button" className="btn-danger !px-2.5 !py-1 !text-xs" onClick={() => setConfirming(r.id)}>
                          Borrar
                        </button>
                      </span>
                    )}
                  </td>
                </tr>
              )
            )}
          </tbody>
          <tfoot>
            <tr className="border-t border-ink-500 text-sm font-semibold">
              <td className="px-3 py-2 text-slate-400" colSpan={2}>
                Total aportado
              </td>
              <td className="num px-3 py-2 text-blue-400">{formatARS(totals.amount)}</td>
              <td />
              {INSTRUMENTS.map((i) => (
                <td key={i.key} className="num px-3 py-2 text-slate-300">
                  {i.currency === 'ARS'
                    ? formatARS(totals.byKey[i.key])
                    : i.currency === 'USDT'
                      ? `${totals.byKey[i.key].toFixed(2)} USDT`
                      : formatUSD(totals.byKey[i.key])}
                </td>
              ))}
              <td colSpan={2} />
            </tr>
          </tfoot>
        </table>
      </div>
      <p className="mt-3 text-xs text-slate-500">
        Editar o borrar un aporte ajusta los saldos del fondo por la diferencia de unidades, conservando los
        rendimientos ya devengados.
      </p>
    </Card>
  )
}
