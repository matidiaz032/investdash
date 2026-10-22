# InvestDash

Panel de **finanzas personales** para una sola persona que cobra en dólares y gasta en pesos argentinos. Empezó como un
seguimiento de un fondo de emergencia y creció hasta responder una pregunta concreta:

> *El mes que viene, después de pagar lo que sí o sí hay que pagar, ¿cuánta plata me queda **libre** y qué hago con ella?*

La app **muestra números y opciones; nunca decide por vos**. Tampoco da consejos de inversión.

- **Backend:** Laravel 12 (PHP 8.2) + MySQL 8.4 — la fuente de verdad. API REST local en `/api/v1`.
- **Frontend:** React 18 + Vite + Tailwind + Recharts, con modo claro/oscuro y el sistema de diseño de [`DESIGN.md`](DESIGN.md).
- **Uso personal:** sin login; la API solo responde a `localhost`. Ver [Seguridad y privacidad](#seguridad-y-privacidad).

## Qué hace

| Área | Qué resuelve |
|---|---|
| **Libre del mes** | `libre = ingreso − aporte al fondo − comprometido − tarjetas − esencial`, calculado **de dos formas**: con el mes anterior y con el promedio de 3 meses. Ocasional y gustos se muestran aparte, nunca se descuentan. |
| **5 niveles de gasto** | Comprometido · Esencial · Ocasional · Gustos · Excluido. Reglas por categoría o por concepto (el concepto le gana a la categoría): *Asado* puede ser un gusto aunque *Comida* sea esencial. |
| **Ingreso en USD** | Facturación por días hábiles del calendario de Madrid, comisión real de PayPal por cobro y cotización **realmente aplicada** (sacada de las conversiones del historial de Budge, no de la cotización de hoy). |
| **Tarjetas** | Se sube el PDF del resumen (Visa, MasterCard, Naranja X); el parser lo **propone** con controles de integridad y vos **confirmás**. Evita contar dos veces consumos y pagos, y convierte las cuotas en compromisos. |
| **Compromisos** | Cuotas definidas por un *ancla* («la cuota N se cobró en el mes M»): de ahí se deduce cuándo terminan y cuánta plata liberan. |
| **Fondo de emergencia** | Aportes, saldos por instrumento, metas y proyecciones, persistidos con control de revisión (409 si otra pestaña guardó antes). |
| **Ahorro de mayor riesgo** | Un balde sin instrumentos concretos: aportes, retiros y tasaciones manuales. Solo registro. |
| **Inflación por categoría** | Tendencia propia (3 meses vs. los 3 anteriores), editable, con proyección a 6/12 meses. |

Todo lo que expone la API se puede editar desde la interfaz (movimientos a mano, categorías, reglas, compromisos, cobros,
tarjetas, ahorro, cotización).

## Decisiones de diseño que vale la pena conocer

- **Dinero = enteros + moneda.** Nunca `float`: unidad menor (centavos; USDT con 6 decimales) y strings decimales en la API.
- **Idempotencia en dos niveles.** Importar el mismo archivo dos veces no duplica (lote + huella por fila). Un movimiento
  importado se puede editar pero **conserva su huella original**, así reimportar el CSV no lo vuelve a crear.
- **Dominio puro separado de la base.** Los cálculos (`AvailabilityCalculator`, `TrendEstimator`, `InstallmentPlan`,
  `ConversionExtractor`…) son funciones puras con tests unitarios; los *services* orquestan la base.
- **La app propone, vos decidís.** Clasificación sugerida, resúmenes de tarjeta, escenarios del libre: nada se aplica solo.
- **No adivinar.** Sin calendario de feriados completo no se estima el ingreso; un mes de ledger incompleto no sirve de base;
  una conversión ambigua se omite con aviso.
- **Documentación que no se desactualiza.** `ApiDocsTest` falla si una ruta de `/api/v1` no está en `openapi.yaml`.

## Arquitectura

```
src/                     React (Vite). Presupuesto y Fondo son dos áreas independientes.
backend/
  app/Domain/            reglas de negocio puras (Money, Availability, Classification, Statements, Inflation…)
  app/Services/          orquestación con base de datos (Ledger, Statements, Fx, Availability…)
  app/Http/              controladores finos + requests + presenters (la API)
  app/Console/Commands/  la misma lógica por consola (importadores, fx, clasificación…)
  tools/pdf/             puente a Python/pypdf para leer los PDF de resúmenes
  docs/                  API.md + openapi.yaml (visor Swagger en /docs)
  tests/                 ~590 tests (PHPUnit; SQLite en memoria)
docs/DEVELOPMENT.md      notas de desarrollo y comandos por fase
```

## Puesta en marcha

Requisitos: PHP 8.2+, Composer, Node 22, Docker (MySQL) y, para leer PDFs, Python 3.

```bash
# 1. Base de datos
cp backend/.env.example backend/.env       # completar las variables DB_* (ver el bloque InvestDash del archivo)
docker compose -f backend/docker-compose.yml up -d

# 2. Backend
cd backend && composer install && php artisan key:generate && php artisan migrate && php artisan db:seed
php artisan serve --host=127.0.0.1 --port=8000

# 3. Frontend (otra terminal, en la raíz)
npm install && npm run dev                 # http://localhost:5173 (proxea /api/v1 al backend)
```

Opcional: `python -m venv backend/tools/pdf/.venv && backend/tools/pdf/.venv/bin/pip install -r backend/tools/pdf/requirements.txt`
para subir resúmenes de tarjeta. Los pasos finos (importadores, cotización, certificados en Windows) están en
[`docs/DEVELOPMENT.md`](docs/DEVELOPMENT.md).

## Tests

```bash
cd backend && php artisan test
```

Algunos tests usan archivos personales que **no se versionan** (export de Budge, estado legacy del fondo, PDFs reales) y se
saltean solos si no están. Hay un test de regresión contra resúmenes reales, opt-in con `STATEMENTS_CORPUS_DIR`.

## Documentación de la API

- Guía y convenciones: [`backend/docs/API.md`](backend/docs/API.md)
- Referencia completa (OpenAPI 3.1): [`backend/docs/openapi.yaml`](backend/docs/openapi.yaml)
- Visor interactivo con el backend corriendo: <http://127.0.0.1:8000/docs>

## Seguridad y privacidad

Este repositorio es público, así que **no contiene datos reales**: ni `.env`, ni volcados de la base, ni exports de Budge, ni
PDFs de resúmenes, ni el estado del fondo (`.gitignore` los excluye). Las credenciales viven solo en `backend/.env`.

La API no tiene autenticación porque es de uso personal: solo responde a `127.0.0.1`/`::1` (otro origen recibe 403).
Si algún día se publica detrás de un proxy, hay que agregar autenticación **antes** de activar
`INVESTDASH_API_ALLOW_REMOTE=true`.

## Estado

Fases terminadas: migración del fondo · importación del ledger (Budge/Notion) · clasificación · ingreso con calendario de Madrid ·
compromisos · resúmenes de tarjeta · inflación por categoría · libre del mes · ahorro de mayor riesgo · cotización histórica ·
gestión completa desde la interfaz · modo oscuro · cinco niveles de gasto con vistas comparadas (mes anterior / promedio de 3 meses).

Pendiente: ver [Issues](../../issues).

## Licencia

Sin licencia por ahora: el código es visible pero todos los derechos están reservados.
