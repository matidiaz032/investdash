/** @type {import('tailwindcss').Config} */

// Sistema de diseño: DESIGN.md (lienzo crema cálido + coral + superficies oscuras de producto).
//
// Los colores son VARIABLES CSS (src/index.css) con un juego de valores para el tema claro y otro para el oscuro,
// así que cambiar de tema no toca ninguna clase: `bg-ink-800` es "la tarjeta" en los dos.
//
// Los componentes existentes usan nombres de la versión oscura original (ink-*, slate-*, blue-*, emerald-*...). Esas
// escalas se REMAPEAN a la paleta cálida:
//   - ink-*    superficies y bordes: 900 = fondo de página ... 400 = borde fuerte
//   - slate-*  texto: 100 = el más contrastado ... 700 = el más tenue (en oscuro se invierte solo, por las variables)
//   - blue-*   el acento de marca: coral (nunca azul)
//   - emerald/red/amber/sky  semánticos: 400/300/200 = texto legible, 950/900/800 = fondo y borde suaves
const v = (name) => `rgb(var(--c-${name}) / <alpha-value>)`
const scale = (name, steps) => Object.fromEntries(steps.map((s) => [s, v(`${name}-${s}`)]))

export default {
  content: ['./index.html', './src/**/*.{js,jsx}'],
  theme: {
    extend: {
      colors: {
        // --- tokens de DESIGN.md (usar estos en código nuevo)
        canvas: v('canvas'),
        'surface-soft': v('surface-soft'),
        'surface-card': v('surface-card'),
        'surface-cream-strong': v('surface-cream-strong'),
        'surface-dark': v('surface-dark'),
        'surface-dark-elevated': v('surface-dark-elevated'),
        'surface-dark-soft': v('surface-dark-soft'),
        hairline: v('hairline'),
        'hairline-soft': v('hairline-soft'),
        primary: { DEFAULT: v('primary'), active: v('primary-active'), disabled: v('primary-disabled') },
        'accent-teal': v('accent-teal'),
        'accent-amber': v('accent-amber'),
        'on-dark': v('on-dark'),
        'on-dark-soft': v('on-dark-soft'),

        // --- escalas remapeadas (compatibilidad con las clases existentes)
        ink: scale('ink', [900, 800, 700, 600, 500, 400]),
        slate: scale('slate', [100, 200, 300, 400, 500, 600, 700]),
        blue: scale('blue', [400, 500, 600, 800, 950]),
        emerald: scale('emerald', [200, 300, 400, 500, 800, 950]),
        red: scale('red', [200, 300, 400, 500, 800, 900, 950]),
        amber: scale('amber', [200, 300, 400, 500, 800, 950]),
        sky: scale('sky', [200, 300, 400, 800, 950]),
        ars: '#cc785c',
        usd: '#3f9c8a',
      },
      fontFamily: {
        // Display: Copernicus / Tiempos (con licencia). Sustituto abierto indicado en DESIGN.md: Cormorant Garamond.
        display: ['"Cormorant Garamond"', '"Tiempos Headline"', 'Garamond', '"Times New Roman"', 'serif'],
        sans: ['Inter', '-apple-system', 'BlinkMacSystemFont', '"Segoe UI"', 'Roboto', 'sans-serif'],
        mono: ['"JetBrains Mono"', 'ui-monospace', 'SFMono-Regular', 'Consolas', 'monospace'],
      },
      borderRadius: {
        // DESIGN.md: md 8 (botones, inputs) · lg 12 (tarjetas) · xl 16 (marquesina)
        md: '8px',
        lg: '12px',
        xl: '16px',
      },
    },
  },
  plugins: [],
}
