# InvestDash — API del backend

Guía para usar (y extender) la API `/api/v1`. La referencia completa, endpoint por endpoint, está en
[`openapi.yaml`](openapi.yaml) y se navega en **http://127.0.0.1:8000/docs** (Swagger UI) con el backend corriendo.

## Levantar

```bash
docker compose -f backend/docker-compose.yml up -d        # MySQL en 127.0.0.1:3307
php backend/artisan serve --host=127.0.0.1 --port=8000      # API en http://127.0.0.1:8000/api/v1
```

El frontend (Vite, puerto 5173) proxea `/api/v1` al backend, así que desde el navegador las rutas son relativas.

## Convenciones

| Tema | Regla |
|---|---|
| Acceso | Sin login. Solo responde a `127.0.0.1` / `::1`; cualquier otro origen recibe **403** (`RestrictToLocalhost`). Para abrirla: `INVESTDASH_API_ALLOW_REMOTE=true`, y en ese caso conviene agregar autenticación antes. |
| Formato | JSON. Las respuestas exitosas vienen en `{ "data": ..., "meta"?: ... }`. Mandá `Accept: application/json`. |
| Dinero | Siempre `{ "amount": "1572925.20", "currency": "ARS" }`. `amount` es **string decimal**, nunca float. Internamente se guarda en enteros de unidad menor (centavos; USDT con 6 decimales). Única excepción: `/fund/state`, que respeta la forma numérica del frontend viejo del fondo. |
| Fechas | Meses `AAAA-MM`, días `AAAA-MM-DD`. |
| Errores | `422` → `{ "message", "errors"? }` (validación o regla de negocio, con mensaje en castellano para mostrar). `404` → no existe. `409` → conflicto de revisión en `/fund/state`. `502` → falló una fuente externa (`/fx/refresh`). |
| Idempotencia | Los `PUT` crean o actualizan la misma fila (repetirlos no duplica). Subir el mismo resumen de tarjeta devuelve `200` + `meta.action = duplicate`. Confirmar dos veces no crea compromisos de más. |
| Decisiones | La API **muestra números y opciones; no decide**. Por ejemplo `/availability` devuelve escenarios (`options`) sin elegir ninguno, y las sugerencias de clasificación no escriben nada. |

## Endpoints por área

| Área | Endpoints |
|---|---|
| Fondo | `GET/PUT /fund/state` |
| Presupuesto | `GET /availability?month=&usd_ars=` · `GET /availability/history?months=` |
| Cotización | `GET /fx` · `PUT/DELETE /fx/manual` · `POST /fx/refresh` · `GET /fx/conversions?from=&to=` |
| Clasificación | `GET /classification/suggestions?scope=` · `GET /classification/concepts?category_id=` · `PUT /kind-rules` · `DELETE /kind-rules/{id}` |
| Ledger | `GET/POST /accounts` · `PATCH/PUT /accounts/{id}` · `GET/POST /categories` · `PUT/DELETE /categories/{id}` · `POST /categories/{id}/merge` · `GET/POST /transactions` · `PUT/DELETE /transactions/{id}` · `GET /reports/spending?month=` |
| Ingreso | `GET /holidays?year=` · `GET /income/projection` · `GET /income/collections` · `PUT /income/collections/{AAAA-MM}` |
| Compromisos | `GET/POST /commitments` · `PUT/PATCH/DELETE /commitments/{id}` · `GET /commitments/projection` |
| Tarjetas | `GET/POST /statements` · `GET/DELETE /statements/{id}` · `POST /statements/{id}/confirm` · `GET /statements/reconciliation` |
| Inflación | `GET /inflation/rates` · `PUT/DELETE /inflation/overrides` · `GET /inflation/projection?months=` |
| Ahorro | `GET /savings` · `POST /savings/entries` · `DELETE /savings/entries/{id}` |

## Ejemplos

```bash
# Disponible del mes en curso
curl -s http://127.0.0.1:8000/api/v1/availability -H "Accept: application/json"

# Lo mismo con una cotización puntual (what-if, no se guarda)
curl -s "http://127.0.0.1:8000/api/v1/availability?month=2026-11&usd_ars=1600" -H "Accept: application/json"

# Cargar la cotización de Prex de hoy
curl -s -X PUT http://127.0.0.1:8000/api/v1/fx/manual -H "Content-Type: application/json" -H "Accept: application/json" -d "{\"rate\":\"1550\"}"

# Marcar la luz como gasto fijo estacional
curl -s -X PUT http://127.0.0.1:8000/api/v1/kind-rules -H "Content-Type: application/json" -H "Accept: application/json" -d "{\"category_id\":7,\"kind\":\"fixed\",\"concept\":\"Luz\",\"seasonal\":true}"

# Subir un resumen de tarjeta
curl -s -X POST http://127.0.0.1:8000/api/v1/statements -H "Accept: application/json" -F "file=@Visa-Octubre.pdf"
```

Respuesta típica (recortada) de `/availability`:

```json
{
  "data": {
    "month": "2026-10",
    "available": { "amount": "597217.01", "currency": "ARS" },
    "deficit": false,
    "breakdown": {
      "income": { "amount": "1572925.20", "currency": "ARS" },
      "fund_contribution": { "pct": 0.1, "amount": { "amount": "157292.52", "currency": "ARS" } },
      "fixed": { "amount": "723235.14", "currency": "ARS" },
      "installments": { "amount": "95180.53", "currency": "ARS" }
    },
    "options": [ { "key": "minimum", "label": "Solo el aporte mínimo al fondo", "...": "..." } ],
    "sources": { "income_fx": { "rate": "1540.0000", "source": "budge", "date": "2026-10-02" } },
    "warnings": []
  }
}
```

## Agregar un endpoint

1. Ruta en `routes/api.php` (las rutas fijas, como `statements/reconciliation`, **antes** que las de `{id}`).
2. Validación "campo por campo" en un FormRequest o `$request->validate()`; la validación "entre campos" va en el dominio.
3. Errores del dominio (`InvalidArgumentException`) → `422` con su mensaje; nunca un `500`.
4. Documentarlo en `docs/openapi.yaml`: **`ApiDocsTest` falla** si una ruta de `/api/v1` no está en la spec (o si la spec documenta una que ya no existe), y valida que el YAML sea OpenAPI 3.1 válido.
5. Test de la ruta (incluido el `403` desde una IP remota).
