import React from 'react'
import Savings from './Savings.jsx'
import { PageHeader } from './ui.jsx'
import { useApiGet } from '../hooks/useApiGet.js'
import { api } from '../utils/api.js'

/** Ahorro de mayor riesgo: el balde sin instrumentos concretos. */
export default function SavingsView() {
  const savings = useApiGet('/savings')

  const add = async (entry) => {
    const j = await api('/savings/entries', { method: 'POST', body: entry })
    savings.reload()
    return j.meta?.warnings ?? []
  }
  const remove = async (id) => {
    await api(`/savings/entries/${id}`, { method: 'DELETE' })
    savings.reload()
  }

  return (
    <div className="space-y-6">
      <PageHeader title="Ahorro" subtitle="Lo que ponés fuera del fondo de emergencia, asumiendo que podrías perderlo." />
      <Savings savings={{ data: savings.data, error: savings.error, loading: savings.loading }} onAdd={add} onRemove={remove} />
    </div>
  )
}
