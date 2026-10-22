<?php

return [
    // JSON que escribe el servidor de Vite del frontend actual. Solo lectura desde acá.
    'legacy_store_path' => env('LEGACY_STORE_PATH', base_path('../data/investdash.json')),

    // Meta del fondo de emergencia, en meses de gastos (decisión del 2026-10-19: antes 3).
    'fund_target_months' => (int) env('FUND_TARGET_MONTHS', 2),

    // Ingreso de Kunn (USD, en unidad menor = centavos): 40 por día hábil + 100 de gratificación + 100 de comisión.
    // La comisión de 100 es un colchón que se factura para que la comisión real de PayPal corra por cuenta propia;
    // la comisión real de cada cobro se carga a mano (income_collections.paypal_fee_minor).
    'income' => [
        'rate_per_day_minor' => (int) env('INCOME_RATE_PER_DAY_MINOR', 4000),
        'gratification_minor' => (int) env('INCOME_GRATIFICATION_MINOR', 10000),
        'commission_minor' => (int) env('INCOME_COMMISSION_MINOR', 10000),
        // Qué transacciones importadas son cobros de Kunn.
        'source_category' => 'Salario',
        'source_concept' => 'kunn',
    ],

    // Lectura de PDF (resúmenes de tarjeta): puente a Python/pypdf, ver tools/pdf/extract_text.py.
    'pdf' => [
        'python' => env('PDF_PYTHON', base_path('tools/pdf/.venv/' . (PHP_OS_FAMILY === 'Windows' ? 'Scripts/python.exe' : 'bin/python'))),
        'script' => base_path('tools/pdf/extract_text.py'),
        'timeout' => (int) env('PDF_TIMEOUT', 30),
    ],

    // Resúmenes de tarjeta y cómo se relacionan con el ledger de Budge.
    'statements' => [
        // Categoría con la que Budge registra el PAGO de una tarjeta.
        'payment_category' => 'Cards',
        // Cuenta de Budge donde se paga cada tarjeta, por moneda.
        'payment_accounts' => [
            'visa' => ['ARS' => 'Banco provincia Pesos', 'USD' => 'Banco provincia USD'],
            'mastercard' => ['ARS' => 'Banco provincia Pesos', 'USD' => 'Banco provincia USD'],
            'naranja_x' => ['ARS' => 'Naranja X'],
        ],
        // Cuenta "de la tarjeta" en Budge: ahí se cargan los consumos individuales.
        'card_accounts' => ['visa' => 'Visa crédito', 'mastercard' => 'MasterCard', 'naranja_x' => 'Naranja X'],
        // Palabras que identifican la tarjeta en la descripción del pago ("Visa ARS", "Tarjeta Mastercard").
        'payment_hints' => ['visa' => 'visa', 'mastercard' => 'master', 'naranja_x' => 'naranja'],
        'payment_window_days' => 7,
        'line_window_days' => 4,
    ],

    // Cotización automática (dólar oficial). Dolarito devuelve 403; dolarapi.com es el respaldo acordado.
    'fx' => [
        'official_url' => env('FX_OFFICIAL_URL', 'https://dolarapi.com/v1/dolares/oficial'),
        'timeout' => (int) env('FX_TIMEOUT', 10),
        // Ruta a un cacert.pem si PHP no tiene certificados raíz (típico en Windows). Vacío = los del sistema.
        'ca_bundle' => env('FX_CA_BUNDLE') ?: null,
    ],

    // Inflación propia por categoría (fase 6).
    'inflation' => [
        // Meses de cada ventana: se compara el gasto de los últimos N meses completos contra los N anteriores.
        'window_months' => (int) env('INFLATION_WINDOW_MONTHS', 3),
        // Si la tendencia propia supera este crecimiento MENSUAL (10% = ~214% anual), se la considera sospechosa
        // (casi seguro un gasto único) y no se usa por defecto; se sigue mostrando para que decidas vos.
        'max_plausible_monthly' => (float) env('INFLATION_MAX_PLAUSIBLE_MONTHLY', 0.10),
        // Categorías que no entran: el pago agregado de tarjeta duplica los consumos (se resuelve en la fase 7).
        'exclude_categories' => ['Cards'],
    ],

    // La API guarda datos financieros y no tiene login: por defecto solo responde a localhost.
    'api_allow_remote' => (bool) env('INVESTDASH_API_ALLOW_REMOTE', false),

    // Palabras que SUGIEREN el nivel de un gasto (se buscan en categoría y concepto, sin tildes). Son solo pistas:
    // la decisión final es siempre del usuario. Orden de evaluación: excluido, gustos, ocasional, comprometido, esencial.
    'classification' => [
        'hints' => [
            'excluded' => ['inversion'],
            'discretionary' => ['extra food', 'entretenimiento', 'ropa', 'regalo', 'gift', 'viaje', 'asado', 'helado', 'hamburguesa', 'mcdonald', 'picada', 'cine', 'salida'],
            'occasional' => ['casa', 'material', 'ferreteria', 'electrodomestico', 'arreglo', 'educacion', 'curso', 'tramite', 'reparacion'],
            'committed' => ['luz', 'internet', 'monotributo', 'alquiler', 'expensas', 'seguro', 'gimnasio', 'gym', 'abono', 'suscripcion', 'cable', 'telefono', 'cuota', 'tarjeta'],
            'essential' => ['supermercado', 'comida', 'verdulería', 'carne', 'pollo', 'pan', 'farmacia', 'salud', 'transporte', 'nafta', 'colectivo', 'mascota', 'pets'],
        ],
        'min_presence' => 0.8,
        'max_variation' => 0.35,
        'min_window_months' => 3,
    ],
];
