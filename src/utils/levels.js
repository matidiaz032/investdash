// Los 5 niveles de gasto. La fuente de verdad (significado y ejemplos) es el backend: GET /api/v1/classification/levels.
// Acá solo viven las etiquetas cortas y el orden, para pintar chips sin esperar a la red.
export const LEVELS = [
  { key: 'committed', label: 'Comprometido', short: 'Compr.' },
  { key: 'essential', label: 'Esencial', short: 'Esencial' },
  { key: 'occasional', label: 'Ocasional', short: 'Ocasional' },
  { key: 'discretionary', label: 'Gustos', short: 'Gustos' },
  { key: 'excluded', label: 'Excluido', short: 'Excluido' },
]

export const LEVEL_LABEL = Object.fromEntries([...LEVELS, { key: 'unclassified', label: 'Sin clasificar' }].map((l) => [l.key, l.label]))
