# InvestDash — Fondo de Emergencia

Dashboard personal para seguir la construcción de un fondo de emergencia distribuido en tres capas
(Money Market Pesos, Dólar Corto Plazo y USDT Simple Earn).

Sin auth (uso personal, solo localhost). Los datos viven en el backend Laravel + MySQL; ver "Persistencia".

## Correr en local

Requiere Node 18+ (el proyecto está probado con **22.7.0**, ver `.nvmrc`).

```bash
nvm use 22.7.0
```

```bash
npm install
```

```bash
npm run dev
```

Queda en http://localhost:5173.

## Persistencia

La fuente de verdad es la **base MySQL del backend** (`backend/`). El frontend habla con la API en
`/api/v1` (Vite la proxea a `http://127.0.0.1:8000`), así que hay que tener corriendo las dos cosas:

```bash
docker compose -f backend/docker-compose.yml up -d     # MySQL (puerto 3307)
php backend/artisan serve --host=127.0.0.1 --port=8000   # API
npm run dev                                              # frontend
```

- Estado del fondo: `GET/PUT /api/v1/fund/state`. Cada escritura exige la revisión (`rev`) que el cliente leyó;
  si otra pestaña o navegador guardó antes, el backend responde 409 con el estado vigente, la app lo adopta y avisa.
- Antes de cada escritura el backend guarda una foto del estado anterior (`legacy_snapshots`, origen `app`).
- **Ya no hay caché en `localStorage` ni archivo JSON**: sin backend la app no muestra ni deja editar el fondo
  (una copia local vieja fue lo que hizo perder el historial). `data/investdash.json` queda solo como respaldo
  del sistema anterior; `backup-db/` tiene el volcado MySQL previo al cambio y el viejo `storePlugin.js`.
- Pestaña **Mes · Presupuesto**: disponible del mes, cotización y clasificación de gastos (fijo / variable /
  excluir). Es independiente del fondo: no comparte estado ni guardado con él.

## Backend (Laravel) — en construcción

Vive en `backend/` y es la fuente de verdad del frontend (fondo, presupuesto, tarjetas, ingreso).

```bash
cd backend
docker compose up -d        # MySQL 8.4 en 127.0.0.1:3307 (el 3306 de esta máquina está ocupado)
php artisan migrate
php artisan db:seed --class=FundInstrumentSeeder
php artisan fund:import-legacy --dry-run   # simula; sin --dry-run importa. Idempotente (sha256).
php artisan test                            # tests contra SQLite en memoria
```

Gastos (fase 1). El archivo de bootstrap vive en `backend/storage/app/private/bootstrap/` (ignorado por git):

```bash
php artisan ledger:import-notion-bootstrap storage/app/private/bootstrap/notion_gastos_2026-10-19.txt --dry-run
php artisan ledger:import-notion-bootstrap storage/app/private/bootstrap/notion_gastos_2026-10-19.txt
```

Idempotente en dos niveles: el lote (origen + fecha de exportación + hash) y cada fila (`fingerprint`
único; las filas gemelas legítimas llevan un ordinal).

Importar el CSV de Budge (cada quincena o mes, solo el rango nuevo). La fecha de exportación sale del
timestamp del nombre del archivo (`..._<epoch ms>.csv`); si no está, pasar `--exported-on=AAAA-MM-DD`:

```bash
php artisan ledger:import-budge ~/Downloads/budge-15-10-2026-31-10-2026_<ts>.csv --dry-run
php artisan ledger:import-budge ~/Downloads/budge-15-10-2026-31-10-2026_<ts>.csv
```

Clasificación (fase 2). Fijo/variable/excluido se decide por **concepto** (categoría + descripción) con la
categoría como valor por defecto; la app solo sugiere. Mientras no exista la UI se usa la consola:

```bash
php artisan db:seed --class=WalletRoleSeeder           # Brubank = fijos; MP/Prex/Naranja X/Modo/... = disponible
php artisan classification:suggest --scope=concept     # qué falta clasificar, con motivo y evidencia
php artisan classification:mark "Services" variable
php artisan classification:mark "Services" fixed --concept="Internet"   # el concepto gana a la categoría
php artisan accounts:set-role "Efectivo" other
php artisan serve --host=127.0.0.1 --port=8000         # API REST en /api/v1 (solo responde a localhost)
```

Endpoints: `GET /api/v1/accounts`, `PATCH /api/v1/accounts/{id}`, `GET /api/v1/categories`,
`PUT /api/v1/kind-rules`, `DELETE /api/v1/kind-rules/{id}`, `GET /api/v1/classification/suggestions`,
`GET /api/v1/reports/spending?month=AAAA-MM`. La API no tiene login: por eso `RestrictToLocalhost` rechaza
todo lo que no venga de la propia máquina (se abre con `INVESTDASH_API_ALLOW_REMOTE=true`, y en ese caso
primero hay que agregar autenticación).

Ingreso de Kunn (fase 3). Bruto = USD 40 × días hábiles + 100 de gratificación + 100 de comisión, con el
calendario de España/Madrid (Comunidad + fiestas locales de la capital). El mes trabajado se cobra el mes
siguiente. Los feriados viven en `backend/database/data/holidays/*.json`, cada calendario con su fuente
oficial; no hay feriados escritos en el código.

```bash
php artisan holidays:import                         # carga/actualiza los calendarios (idempotente)
php artisan income:project --from=2026-10 --months=12 [--usd-ars=<cotización manual>]
php artisan income:sync-collections                 # arma los cobros desde los ingresos importados (lo llama ledger:import-budge)
```

Endpoints: `GET /api/v1/holidays?year=`, `GET /api/v1/income/projection?from=&months=&usd_ars=`,
`GET /api/v1/income/collections`, `PUT /api/v1/income/collections/{AAAA-MM}` (total facturado y comisión real
de PayPal, a mano). Un año sin calendario completo **no se estima**: el mes se informa como omitido.
Cuando salga la resolución del BOCM con las fiestas locales de Madrid 2027 (diciembre), reemplazar la capa
`city` de `madrid-2027.json` (está como `provisional`) y volver a correr `holidays:import`.

Compromisos y cuotas (fase 4). Cada compromiso se guarda con un **ancla**: "la cuota N se cobró en el mes M"
(así lo dice el resumen: "cuota 10/12" en el vencimiento de agosto). Mes = mes de **vencimiento** (cuando
sale la plata). De ahí se deduce todo: inicio, fin, cuotas pagadas/restantes y cuánta plata se libera
cuando termina. La cuota que vence en el mes de referencia cuenta como pendiente.

```bash
php artisan commitments:add "Anyway" 18795 12 --number=8 --month=2026-08 --account="Naranja X" --ref="naranja-x:2026-07:anyway"
php artisan commitments:list [--as-of=2026-10] [--all]
php artisan commitments:project --from=2026-10 --months=12     # peso mensual + cuándo se libera plata
```

API: `GET/POST /api/v1/commitments`, `PUT/DELETE /api/v1/commitments/{id}` y
`GET /api/v1/commitments/projection?from=&months=`. `--ref` (o `external_ref`) hace el alta idempotente, para
que el importador de resúmenes de la fase 5 no duplique. Los compromisos en pesos y en dólares nunca se mezclan.

Resúmenes de tarjeta (fase 5: Visa, MasterCard, Naranja X). El PDF se lee con Python/pypdf (puente en
`backend/tools/pdf/extract_text.py`; los resúmenes vienen cifrados con clave vacía y la librería PHP no los
soporta). El parser **propone** y vos confirmás; cada resumen trae controles de integridad (suma de consumos,
saldo anterior − pagos + consumos = total, cuotas futuras vs. proyección) y si alguno falla no se confirma sin
`--force`. Se guarda solo lo extraído (ni el PDF ni el texto). Identidad = emisor + fecha de cierre, así que
volver a cargar el mismo resumen es idempotente. Al confirmar: se enlaza el pago con el ledger (cuenta de banco,
categoría Cards, ±7 días), se enlazan los consumos con los gastos de la cuenta de tarjeta, y las compras en cuotas
pasan a ser compromisos (adopta los que ya cargaste a mano si coinciden moneda, monto y cantidad de cuotas).

```bash
python -m venv backend/tools/pdf/.venv && backend/tools/pdf/.venv/Scripts/pip install -r backend/tools/pdf/requirements.txt   # una vez (en Linux: .venv/bin/)
php artisan statements:import "C:/ruta/Visa-*.pdf" [--confirm-clean]   # globs explícitos, no recorre carpetas
php artisan statements:list | statements:show {id} | statements:confirm {id|--all-clean} [--force]
php artisan statements:rematch                                          # re-enlaza pagos/consumos tras importar más ledger
```

API: `GET/POST /api/v1/statements` (PDF ≤ 5 MB), `GET/DELETE /api/v1/statements/{id}`,
`POST /api/v1/statements/{id}/confirm`, `GET /api/v1/statements/reconciliation` (pagos que el resumen muestra
y el ledger no tiene). Estado de pago: `matched | mismatch | missing | pending | no_data` (`no_data` = el
ledger no cubre esa fecha, no se acusa faltante). En el VPS se puede reemplazar el puente por `pdftotext`
(poppler) implementando la interfaz `PdfTextExtractor`. Regresión con resúmenes reales (opt-in):
`STATEMENTS_CORPUS_DIR=<carpeta> php artisan test --filter=StatementCorpusTest`.
**Ojo:** `SpendingReport` todavía cuenta a la vez los gastos de la cuenta de tarjeta y el pago agregado "Cards"
(doble conteo); se rediseña en la fase 7.

Inflación por categoría (fase 6). Para cada (categoría, moneda) se compara el gasto de los últimos 3 meses
**completos** contra los 3 anteriores y se saca la tasa mensual compuesta `(reciente/anterior)^(1/3) - 1`
(el mes en curso no entra: está incompleto). Es tu inflación *propia* (mezcla precio y cantidad), no un índice
de precios. Tasa que se usa: **la que fijaste vos > tendencia propia si es creíble > 0%**. Una tendencia
mayor a ±10% mensual (`INFLATION_MAX_PLAUSIBLE_MONTHLY`) se marca `implausible`: se muestra pero no se usa
hasta que decidas. No entran lo marcado `excluded` ni la categoría `Cards` (config `inflation.exclude_categories`).
La proyección toma como base el promedio de la ventana reciente y la compone mes a mes (a 6 y 12 meses).

```bash
php artisan inflation:show [--as-of=2026-10]
php artisan inflation:set "Supermercado" 40 [--currency=ARS] [--note="..."]     # % anual; "clear" vuelve a la tendencia
php artisan inflation:project [--months=12]
```

API: `GET /api/v1/inflation/rates`, `PUT|DELETE /api/v1/inflation/overrides` (`category_id`, `currency`,
`annual_percent` entre -90 y 1000), `GET /api/v1/inflation/projection?months=`. Limitación: el ledger de Budge
arranca en abril de 2026, o sea solo hay 6 meses completos: justo para una tendencia, nada más.

Disponible del mes (fase 7). `disponible = ingreso − aporte al fondo (10%) − gastos fijos − cuotas`. El gasto
variable **no** se resta (se paga con el disponible): se muestra aparte como referencia ("variable típico") para ver
cuánto queda en un mes normal. La app muestra el número y tres escenarios (aporte mínimo / mitad extra al fondo /
completar el fondo); **no elige**. Si da negativo marca déficit y no ofrece opciones. Fuentes: ingreso = cobro real
cargado > factura > estimación por calendario (neto de la comisión PayPal observada, convertido con la cotización de
compra); fijos y variable = promedio de los últimos 3 meses completos con gastos (sin clasificar cuenta como variable
y se avisa); cuotas = compromisos que vencen ese mes; fondo = saldos en pesos vs. meta. Alerta si no hay aporte al
fondo en el mes.

```bash
php artisan fx:refresh              # dólar oficial (dolarapi.com), una vez por día
php artisan fx:set 1390             # la que te paga Prex: si es igual o más reciente que la oficial, se usa esta
php artisan fx:show
php artisan availability:show [--month=2026-10] [--usd-ars=1400]
```

API: `GET /api/v1/availability?month=&usd_ars=`, `GET /api/v1/fx`, `PUT /api/v1/fx/manual`, `POST /api/v1/fx/refresh`.
Si PHP no tiene certificados raíz (Windows), `fx:refresh` falla con "SSL certificate problem": apuntar `FX_CA_BUNDLE`
a un `cacert.pem` (la verificación nunca se desactiva) o usar `fx:set`.
`GET /api/v1/reports/spending` ahora corrige el doble conteo de tarjetas: de un pago "Cards" con resumen confirmado
solo cuenta lo que no está contado como consumo (`card_payments_adjusted`); los pagos sin resumen cuentan enteros y
se listan en `card_payments_without_statement`.

Ahorro de mayor riesgo (fase 8). Un solo balde, **sin instrumentos concretos**: se registran aportes, retiros y
tasaciones (cuánto vale TODO el balde hoy, la cargás vos), todo en ARS. Valor actual = última tasación + aportes −
retiros posteriores; resultado = valor + retirado − aportado (retirar no es perder). Sin tasación no se inventa un
valor. Aportar con el fondo de emergencia incompleto no se bloquea pero avisa; retirar más de lo que hay se rechaza.
En el disponible, cuando el aporte de este mes completa el fondo, las opciones pasan a ser dejarlo libre / mitad al
ahorro / todo al ahorro (nunca se elige solo). La app solo lleva el registro: no recomienda dónde invertir.

```bash
php artisan savings:add contribution 50000 [--date=2026-11-10] [--note="..."]
php artisan savings:add valuation 52300          # cuánto vale todo hoy
php artisan savings:add withdrawal 10000
php artisan savings:show
```

API: `GET /api/v1/savings`, `POST /api/v1/savings/entries`, `DELETE /api/v1/savings/entries/{id}`. En la pestaña
Mes · Presupuesto hay una tarjeta para cargarlo. El gasto en dólares entra al promedio del disponible convertido a la
cotización de HOY (aproximación avisada: el ledger no guarda a cuánto estaba el dólar al gastar).

Certificados HTTPS (Windows): `fx:refresh` usa `FX_CA_BUNDLE` (en `backend/.env`) apuntando a
`backend/storage/certs/cacert.pem` (bundle de curl.se, verificado con su SHA-256). La verificación nunca se desactiva.

Cotización histórica (de Budge). En Budge, pasar plata entre cuentas de distinta moneda (PayPal USD → Prex ARS) son
dos filas "Transfer"; los dos montos dan la cotización que **realmente se aplicó**. `fx:import-conversions` las
extrae de los CSV (también lo hace `ledger:import-budge` en cada importación; idempotente por conversión, los exports
que se solapan no duplican). Solo se usan las **ventas de dólares** (lo que te pagaron); las compras se guardan aparte.
Si un par es ambiguo (dos conversiones el mismo día al mismo destino) no se adivina: se avisa y se omite.
El disponible usa estas cotizaciones para lo ya ocurrido: un cobro recibido se valúa con la conversión más cercana
(hasta 10 días) y el gasto en dólares de cada mes con el promedio ponderado de ese mes (hasta 45 días); solo cae a la
cotización de hoy si no hay ninguna cerca (y lo avisa). Una cotización puntual (`--usd-ars`) pisa todo.

```bash
php artisan fx:import-conversions "C:/ruta/budge-*.csv" [--dry-run]
```

API: `GET /api/v1/fx/conversions?from=&to=` (conversiones + promedio de venta por mes).

Inflación en el frontend: pestaña Mes · Presupuesto → "Inflación" (proyección a 6/12 meses, gráfico, y por categoría
la tendencia propia, tu tasa editable y la que se usa).

**Documentación de la API**: `backend/docs/API.md` (convenciones, ejemplos, cómo agregar un endpoint) y
`backend/docs/openapi.yaml` (referencia completa, OpenAPI 3.1). Con el backend corriendo se navega en
http://127.0.0.1:8000/docs (Swagger UI, solo localhost). `ApiDocsTest` falla si una ruta de `/api/v1` no está documentada.

Fijos estacionales: un gasto fijo cuyo monto depende de la época (luz) se marca como estacional
(`php artisan classification:seasonal Services on --concept=Luz`, o `seasonal: true` en `PUT /kind-rules`). En el
disponible no se promedia: se usa el mismo mes del año anterior o, si todavía no hay un año de historia, el máximo de
los últimos 12 meses (conservador).

Historial del presupuesto (`GET /api/v1/availability/history`, pestaña Mes → Historial): por mes, lo que daba la
cuenta contra lo que realmente se gastó. "Quedó" = ingreso − aporte − fijos reales − variable real (las cuotas ya
están dentro de los pagos de tarjeta, no se restan dos veces).

Cotización del fondo: el widget del dólar del fondo usa la MISMA cotización que el backend (`GET /api/v1/fx`); cargarla o
quitarla desde el widget la guarda en el backend. Cripto/MEP/blue/oficial quedan como referencia de mercado.

Diseño y pantallas (frontend). El sistema visual sale de `DESIGN.md` (lienzo crema, coral como único acento, serif de
display, superficies oscuras para lo importante). `tailwind.config.js` define los tokens de ese archivo y además
**remapea** las escalas oscuras que ya usaban los componentes (`ink-*`, `slate-*`, `blue-*`...) a la paleta cálida, para no
reescribir cada clase: `text-slate-100` sigue siendo "texto principal", pero ahora es tinta sobre crema. En código nuevo
usar los tokens (`bg-canvas`, `bg-primary`, `text-slate-100`) y las clases de `index.css` (`.card`, `.card-dark`, `.btn-*`, `.tab`).

Tema claro / oscuro: arranca en **oscuro** y se cambia con el selector de la barra superior (claro, oscuro o según el
sistema); la preferencia queda guardada en el navegador y se aplica antes del primer pintado (sin destello). Los colores
son variables CSS en `src/index.css` (`:root` para claro, `.dark` para oscuro) y `tailwind.config.js` las consume, así que un
componente nunca decide un color según el tema. Los gráficos (Recharts no lee variables CSS) usan `useChartColors()` de
`src/utils/theme.js`. Para ajustar el oscuro, editar el bloque `.dark` de `index.css`.

Hay dos áreas separadas: **Fondo de emergencia** y **Presupuesto**. Presupuesto edita desde la interfaz TODO lo que expone
la API: Movimientos (alta a mano, edición, borrado de lo manual, filtros), Categorías y reglas (crear, renombrar, fusionar,
borrar, fijo/variable/excluido por categoría o concepto, estacional, billeteras y su rol), Compromisos, Ingreso y
cotización (cobros, comisión de PayPal, dólar manual/oficial), Tarjetas (subir PDF, confirmar, borrar, conciliar), Ahorro,
Historial e Inflación. Los movimientos importados se pueden editar pero no borrar; conservan su identidad original para
que reimportar el mismo CSV no los duplique.

Qué hace el importador de Budge: excluye las transferencias (categoría `Transfer`, ambas patas), guarda gastos e ingresos en su
moneda original, y por cada exportación guarda una foto de saldos por cuenta y de metas. Avisa de
transferencias desbalanceadas, pero no corta la importación.

Credenciales en `backend/.env` (no versionado). Dinero siempre en enteros de unidad menor + moneda
(`App\Domain\Money`); ARS/USD con 2 decimales y USDT con 6.

## Stack

React 18 + Vite 5 · Tailwind CSS 3 · Recharts 2 · `localStorage`

## Cotización del dólar

`useDolarRate` intenta las fuentes en orden y se queda con la primera que responda:

1. **dolarito.ar** vía el proxy del dev server (`/api/dolarito` → definido en `vite.config.js`),
   porque el endpoint no expone CORS. Hoy responde **403** al proxy: dolarito filtra por origen,
   así que en la práctica nunca gana.
2. **dolarapi.com** (`https://dolarapi.com/v1/dolares`), que sí tiene CORS abierto. Es la fuente
   que se usa efectivamente, con cripto / MEP / blue / oficial.
3. **Carga manual**: si ninguna responde, el widget muestra el input de cotización manual.

La cotización manual, si la fijás, pisa a la automática y persiste entre sesiones. La cotización
operativa (la que se usa en todos los cálculos) es, en orden: manual → cripto → MEP → blue → oficial.

> El proxy a dolarito solo existe en `npm run dev`. En un build estático (`npm run build`) esa ruta
> no está y la app arranca directo con dolarapi.com.

## Modelo de datos

Hay dos cosas separadas a propósito:

- **Ledger de aportes** (`contributions`): lo que efectivamente pusiste cada mes, con la cotización
  de ese día y el reparto aplicado. Es histórico e inmutable salvo que lo edites.
- **Saldos actuales** (`balances`): lo que hay hoy en cada instrumento, en su moneda nativa
  (ARS / USD / USDT). Es la fuente de verdad del "acumulado" y es editable desde Configuración.

Registrar un aporte suma sus unidades a los saldos. Editar o borrar un aporte mueve los saldos por
el *delta* de unidades, de modo que los rendimientos ya devengados no se pierden.

La diferencia entre ambos (rendimientos + ajustes manuales) se muestra en el Dashboard como
**Conciliación saldos vs. ledger**.

### Sobre los datos de ejemplo

Los tres aportes semilla suman **193 USD** en Dólar Corto Plazo, pero el saldo semilla es **153 USD**
(que es el que hace cerrar el acumulado en ~$500.000). Por eso, al abrir la app por primera vez, la
conciliación aparece en **−$62.461**. No es un bug del cálculo: es esa inconsistencia en los datos de
partida. Cuando cargues tus saldos reales desde Configuración → *Saldos actuales*, se resuelve sola.

## Estructura

```
src/
  components/
    Dashboard.jsx          Métricas, alertas y grilla de gráficos
    InvestmentForm.jsx     Alta del aporte mensual
    Calculator.jsx         Simulador (no toca el historial)
    HistoryTable.jsx       Tabla editable + export CSV
    Settings.jsx           Meta, distribución, rendimientos, saldos
    DolarWidget.jsx        Cotizaciones + fallback manual
    ProgressChart.jsx      Área real + línea proyectada + hitos
    DistributionPie.jsx    Donut con desvío contra la distribución objetivo
    HistoryChart.jsx       Barras por mes + línea de acumulado
    ProjectionChart.jsx    3 escenarios + tabla de ETA por hito
    Allocation.jsx         Sliders de distribución y desglose del reparto
    ui.jsx                 Card, Stat, Alert, ProgressBar, tooltip de gráficos
  hooks/
    useDolarRate.js        Fetch con cascada de fuentes + override manual
    useInvestments.js      Estado + CRUD + persistencia
    useProjections.js      Derivados: progreso, hitos, escenarios, conciliación
  utils/
    constants.js           CONFIG, instrumentos, seed, umbrales de las reglas
    formatters.js          Formato es-AR y parseo de "1.234.567,89"
    calculations.js        Reparto, proyecciones, conciliación, alertas
```

## Reglas de negocio implementadas

Los umbrales viven en `RULES` (`src/utils/constants.js`):

| Regla | Umbral | Dónde aparece |
|---|---|---|
| Dólar Corto Plazo por debajo del mínimo | < 100 USD | Aporte mensual, Calculadora |
| Monto insuficiente para las 3 capas | < $90.000 | Aporte mensual, Calculadora |
| Ritmo demasiado lento | > 24 meses a meta | Dashboard |

## Proyecciones

`projectSeries` avanza mes a mes aplicando el rendimiento de cada instrumento sobre sus propias
unidades y sumando el aporte según la distribución objetivo. **La cotización se mantiene constante**:
no asume salto del dólar, lo que hace la proyección conservadora en términos nominales de pesos.

El checkbox *Incluir rendimientos* del gráfico de proyección permite ver el escenario sin capitalización.

Escenarios: mínimo ($100.000), ritmo actual (promedio de los últimos 3 aportes) y optimista ($300.000).

## Notas

- El 30% del Money Market es **TNA nominal en pesos**. La app no muestra "ganancia real" en ARS para
  no sugerir que cubre inflación.
- Un fondo de emergencia se optimiza por disponibilidad, no por rendimiento. El copy de la UI lo
  refuerza en el Dashboard.
- Herramienta de seguimiento personal. No es asesoramiento financiero.
