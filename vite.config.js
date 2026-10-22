import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'

// La API de dolarito.ar no expone CORS. En desarrollo la proxeamos desde el
// dev server de Vite (server-side, sin CORS). Si el endpoint cambia o falla,
// useDolarRate cae a dolarapi.com (que sí tiene CORS) y luego a carga manual.
export default defineConfig({
  plugins: [react()],
  server: {
    port: 5173,
    proxy: {
      // Backend Laravel (php artisan serve). Solo responde a localhost, y el proxy llega desde 127.0.0.1.
      '/api/v1': { target: 'http://127.0.0.1:8000', changeOrigin: false },
      '/api/dolarito': {
        target: 'https://www.dolarito.ar',
        changeOrigin: true,
        secure: true,
        rewrite: (path) => path.replace(/^\/api\/dolarito/, '/api/frontend/quotations'),
        headers: {
          Referer: 'https://www.dolarito.ar/',
          Origin: 'https://www.dolarito.ar',
          'User-Agent':
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
        },
      },
    },
  },
})
