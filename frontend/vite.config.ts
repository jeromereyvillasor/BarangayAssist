import tailwindcss from '@tailwindcss/vite'
import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

// The Laravel API runs on `php artisan serve`. Proxying /api and /sanctum keeps
// the browser on a single origin, so Sanctum's session and XSRF cookies work
// without CORS configuration.
const API_TARGET = 'http://127.0.0.1:8000'

export default defineConfig({
  plugins: [react(), tailwindcss()],
  server: {
    port: 5173,
    proxy: {
      '/api': { target: API_TARGET },
      '/sanctum': { target: API_TARGET },
    },
  },
})
