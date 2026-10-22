// Cliente mínimo del backend Laravel (proxy de Vite: /api/v1 -> 127.0.0.1:8000).
// Los importes llegan como { amount: "1234.56", currency } (string decimal); acá se pasan a número SOLO para mostrarlos.

export class ApiError extends Error {
  constructor(message, status, errors) {
    super(message)
    this.status = status
    this.errors = errors
  }
}

export async function api(path, { method = 'GET', body } = {}) {
  let res
  const isForm = typeof FormData !== 'undefined' && body instanceof FormData   // subida de archivos: el navegador arma el Content-Type
  try {
    res = await fetch(`/api/v1${path}`, {
      method,
      headers: { Accept: 'application/json', ...(body && !isForm ? { 'Content-Type': 'application/json' } : {}) },
      body: body ? (isForm ? body : JSON.stringify(body)) : undefined,
    })
  } catch {
    throw new ApiError('No se pudo conectar con el backend. ¿Está corriendo "php artisan serve"?', 0)
  }
  const json = res.status === 204 ? null : await res.json().catch(() => null)
  if (!res.ok) {
    const first = json?.errors ? Object.values(json.errors)[0]?.[0] : null
    throw new ApiError(first ?? json?.message ?? `Error ${res.status}`, res.status, json?.errors)
  }
  return json
}

export const amount = (m) => Number(m?.amount ?? 0)
