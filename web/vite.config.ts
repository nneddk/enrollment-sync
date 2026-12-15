/// <reference types="vitest/config" />
import react from '@vitejs/plugin-react'
import { defineConfig, loadEnv } from 'vite'

export default defineConfig(({ mode }) => {
  // Every environment variable, and any .env file. API_PROXY_TARGET is read here only, so it
  // never reaches the browser's code.
  const env = loadEnv(mode, '.', '')

  return {
    plugins: [react()],
    server: {
      // The browser calls /api on the dev server, which forwards it to the PHP API: one origin,
      // so no cross-origin (CORS) setup. docker-compose.yml sets the target to the api service.
      proxy: {
        '/api': env.API_PROXY_TARGET || 'http://localhost:8080',
      },
    },
    test: {
      // A browser-like DOM for the component tests.
      environment: 'jsdom',
    },
  }
})
