# Plan: suscripciones, promos y consumos por mail en InvestDash

Plan armado el 16/12/2026.
Objetivo: sumar al backend Laravel un módulo para controlar suscripciones y promos que vencen,
y cargar consumos desde los mails de "Pago aprobado" de Mercado Pago. Es un proyecto de portfolio
backend, no una app para publicar.

## Qué ya existe en el repo (base para reutilizar)

- `commitments`: se guarda el ancla y el calendario se deduce (`App\Domain\Commitments\InstallmentPlan`). `external_ref` único para reimportar sin duplicar.
- `LedgerImporter` + `TransactionFingerprint`: importación idempotente en dos niveles (lote + huella por fila).
- Dominio puro en `app/Domain`, orquestación en `app/Services`, controladores finos en `app/Http`, comandos en `app/Console/Commands`.
- `QUEUE_CONNECTION=database` (tabla `jobs` ya migrada) y `MAIL_MAILER=log`.
- No hay todavía `app/Jobs`, `app/Notifications` ni tareas en el scheduler: eso es lo nuevo.
- `ApiDocsTest` falla si una ruta de `/api/v1` no está en `docs/openapi.yaml`.

## Fase 1: suscripciones y promos

- Tabla `subscriptions`: nombre, monto en unidad menor + moneda, frecuencia (mensual/anual), día de cobro, `account_id`, fin de la promo (nullable), precio después de la promo (nullable), `cancelled_from`.
- Igual que `commitments`: guardar el dato mínimo y deducir el calendario.
- Dominio puro en `app/Domain/Subscriptions` (por ejemplo `BillingSchedule`): próximo cobro y desde cuándo sube el precio.
- Tests unitarios de borde: día 31 en meses cortos, cobro anual, promo que termina a mitad de mes, suscripción cancelada.
- API `/api/v1/subscriptions` (CRUD) documentada en `openapi.yaml`.
- Sumar las suscripciones activas a "comprometido" en el cálculo del libre del mes.

## Fase 2: avisos de vencimiento

- Comando diario (por ejemplo `subscriptions:remind`) registrado en el scheduler.
- El comando busca promos que vencen en los próximos N días y despacha un Job a la cola.
- El Job manda una Notification por mail (en dev queda en el log).
- Idempotencia: tabla de avisos enviados con unique (suscripción, tipo de aviso, fecha), para que correr el comando dos veces no avise dos veces.
- Conceptos a dominar: scheduler vs cola, reintentos, idempotencia.

## Fase 3: consumos desde mails reenviados

- Parser puro que recibe el texto de un mail "Pago aprobado" de Mercado Pago y devuelve un movimiento normalizado (`NormalizedTransaction`).
- Fuente de mails detrás de una interfaz (por ejemplo `ReceiptSource`): primero una carpeta de archivos `.eml`, después IMAP. Así no hace falta la API de Gmail ni su auditoría.
- Reutilizar la huella del ledger (por número de operación) para no duplicar.
- Igual que con los resúmenes de tarjeta: el sistema propone y el usuario confirma.
- Tests con mails de ejemplo anonimizados (sin datos personales reales).
- Conceptos: inyección de dependencias con interfaces (Strategy / Adapter).

## Fase 4 (opcional): celular

- PWA sobre el mismo frontend.
- Si la API deja de ser solo localhost: login con Sanctum, y recién ahí pensar en multiusuario y hosting.
- Es la fase que menos suma al perfil backend, salvo la autenticación.

## Cómo trabajar este plan

- Antes de codear la fase 1, completar la frase: "Cuando termine, si cargo ___, debería ver ___." Esa frase después se convierte en tests.
- Repasar los conceptos de cada fase (scheduler, cola, idempotencia, DI) antes de implementarla.
