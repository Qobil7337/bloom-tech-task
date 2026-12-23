import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import tailwindcss from '@tailwindcss/vite'

export default defineConfig({
  plugins: [vue(), tailwindcss()],
  server: {
    host: '0.0.0.0',
    port: 5173,
    watch: { usePolling: true }, // file changes from a Windows/macOS bind mount
  },
  test: {
    environment: 'jsdom',
  },
})
