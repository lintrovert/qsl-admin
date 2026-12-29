import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
export default defineConfig({
  plugins: [vue()],
  base: './',
  build: { target: 'es2022', outDir: '../server/ui/dist', emptyOutDir: true },
  server: { host: '127.0.0.1', port: 5193, proxy: { '/api': 'http://127.0.0.1:8097' } }
})
