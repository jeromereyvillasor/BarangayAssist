import tailwindcss from '@tailwindcss/vite'
import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

// The PHP API is served by Laragon's Apache. Proxying /api keeps the browser
// on a single origin, so session cookies work without CORS configuration.
const API_TARGET = 'http://localhost/Final_BarangayAssist/backend/public'

export default defineConfig({
  plugins: [react(), tailwindcss()],
  server: {
    port: 5173,
    proxy: {
      '/api': { target: API_TARGET, changeOrigin: true },
    },
  },
})
