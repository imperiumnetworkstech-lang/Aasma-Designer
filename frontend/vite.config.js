import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
// In dev, proxy /api and /uploads to a local PHP server:  php -S localhost:8000 -t ../backend  (see README)
export default defineConfig({
  plugins: [react()],
  server: { port: 5173, proxy: { '/api': { target: 'http://localhost:8000', rewrite: p => p.replace(/^\/api/, '/api') } } },
  build: { sourcemap: false, chunkSizeWarningLimit: 900 },
});
