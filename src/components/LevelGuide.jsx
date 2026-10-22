import React, { useState } from 'react'
import { Card, KindBadge } from './ui.jsx'
import { useApiGet } from '../hooks/useApiGet.js'

/** Guía de los 5 niveles con ejemplos, para cargar siempre cada gasto de la misma forma. Viene del backend. */
export default function LevelGuide({ defaultOpen = false }) {
  const levels = useApiGet('/classification/levels')
  const [open, setOpen] = useState(defaultOpen)

  return (
    <Card
      title="Los 5 niveles"
      subtitle="Para cargar cada gasto siempre de la misma forma. Pregunta clave: ¿el monto ya está definido? ¿lo necesito todos los meses? ¿se puede recortar?"
      action={<button type="button" className="btn-ghost btn-sm" onClick={() => setOpen((o) => !o)}>{open ? 'Ocultar guía' : 'Ver guía'}</button>}
    >
      {open && levels.data && (
        <div className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-5">
          {levels.data.map((l) => (
            <div key={l.key} className="rounded-md border border-ink-500 bg-canvas p-4">
              <KindBadge kind={l.key} />
              <p className="mt-2 text-sm text-slate-300">{l.description}</p>
              <ul className="mt-3 space-y-1 text-xs text-slate-400">
                {l.examples.map((e) => (
                  <li key={e} className="flex gap-2"><span className="text-primary">•</span>{e}</li>
                ))}
              </ul>
            </div>
          ))}
        </div>
      )}
      {open && levels.error && <p className="text-sm text-red-400">{levels.error}</p>}
    </Card>
  )
}
