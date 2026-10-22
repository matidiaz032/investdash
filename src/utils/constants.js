export const STORAGE_KEY = 'investdash.v1'

export const INSTRUMENTS = [
  {
    key: 'money_market_pesos',
    name: 'Money Market Pesos',
    short: 'MM Pesos',
    platform: 'Balanz',
    currency: 'ARS',
    liquidity: 'T+0',
    annual_yield: 0.3,
    risk: 'conservador',
    color: '#cc785c',
    note: 'Rendimiento nominal en pesos. No garantiza cobertura contra inflación.',
  },
  {
    key: 'dolar_corto_plazo',
    name: 'Dólar Corto Plazo',
    short: 'Dólar CP',
    platform: 'Balanz',
    currency: 'USD',
    liquidity: '24hs',
    annual_yield: 0.065,
    min_amount_usd: 100,
    risk: 'conservador',
    color: '#3f9c8a',
    note: 'Requiere un mínimo de 100 USD por suscripción.',
  },
  {
    key: 'usdt_bingx',
    name: 'USDT Simple Earn',
    short: 'USDT',
    platform: 'BingX',
    currency: 'USDT',
    liquidity: 'inmediata',
    annual_yield: 0.08,
    risk: 'bajo (riesgo contraparte)',
    color: '#e8a55a',
    note: 'Flexible, retiro inmediato. Riesgo de contraparte del exchange.',
  },
  {
    key: 'dolar_brubank',
    name: 'SBS Renta Dólar Argentina',
    short: 'Brubank USD',
    platform: 'Brubank',
    currency: 'USD',
    liquidity: 'T+2',
    annual_yield: 0.0663,
    risk: 'moderado (duración 1 a 3 años)',
    color: '#a8a29a',
    note: 'Fondo en Brubank. Sin mínimo de 100 USD, pero con rescate a 48 hs y más volatilidad que el Dólar Corto Plazo. Rendimiento: 12 meses según CAFCI al 13-10-2026.',
  },
]

export const INSTRUMENT_BY_KEY = Object.fromEntries(INSTRUMENTS.map((i) => [i.key, i]))

export const DEFAULT_SETTINGS = {
  target_ars: 2850000,
  monthly_expenses: 950000,
  months_of_coverage: 3,
  start_date: '2026-06-11',
  default_invest_pct: 0.1,
  distribution: {
    money_market_pesos: 0.4,
    dolar_corto_plazo: 0.4,
    usdt_bingx: 0.2,
    dolar_brubank: 0,
  },
  yields: {
    money_market_pesos: 0.3,
    dolar_corto_plazo: 0.065,
    usdt_bingx: 0.08,
    dolar_brubank: 0.0663,
  },
  // USD que todavía no llegan al mínimo del Dólar Corto Plazo y esperan al próximo aporte.
  parking_usd: 50,
  parking_days: 30,
  // Tasas en 0 a propósito: se cargan a mano con lo que muestra cada app hoy.
  parking: [
    { id: 'brubank', name: 'Brubank', apy: 0, liquidity: 'inmediata', notes: '' },
    { id: 'billetera', name: 'Otra billetera', apy: 0, liquidity: 'inmediata', notes: '' },
    { id: 'quieto', name: 'Sin invertir (USD quietos)', apy: 0, liquidity: 'inmediata', notes: 'Punto de comparación' },
  ],
}

// Datos de ejemplo: ledger de aportes + saldos actuales reales por instrumento.
// Los saldos son la fuente de verdad (incluyen rendimientos devengados);
// el ledger es el registro histórico de lo aportado.
export const SEED_DATA = {
  contributions: [
    {
      id: 1,
      date: '2026-06-11',
      income: 1475560,
      amount: 150000,
      rate: 1500,
      alloc: {
        money_market_pesos: { ars: 60000, units: 60000 },
        dolar_corto_plazo: { ars: 60000, units: 40 },
        usdt_bingx: { ars: 30120, units: 20.08 },
      },
    },
    {
      id: 2,
      date: '2026-07-15',
      income: 1475560,
      amount: 210000,
      rate: 1500,
      alloc: {
        money_market_pesos: { ars: 60000, units: 60000 },
        dolar_corto_plazo: { ars: 150000, units: 100 },
        usdt_bingx: { ars: 0, units: 0 },
      },
    },
    {
      id: 3,
      date: '2026-08-10',
      income: 1500000,
      amount: 200000,
      rate: 1500,
      alloc: {
        money_market_pesos: { ars: 80000, units: 80000 },
        dolar_corto_plazo: { ars: 79500, units: 53 },
        usdt_bingx: { ars: 40050, units: 26.7 },
      },
    },
  ],
  balances: {
    money_market_pesos: 200000, // ARS
    dolar_corto_plazo: 153, // USD
    usdt_bingx: 47.24, // USDT
  },
}

export const FALLBACK_RATE = 1500

// Umbrales de las reglas de negocio de la UI.
export const RULES = {
  min_dcp_usd: 100,
  min_three_layers_ars: 90000,
  slow_pace_months: 24,
}
