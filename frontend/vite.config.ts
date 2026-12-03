import { fileURLToPath } from 'node:url';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import { msw } from 'msw/vite';
import { defineConfig } from 'vitest/config';
import ar from './src/locales/ar.json' with { type: 'json' };

export default defineConfig({
  plugins: [
    react(),
    tailwindcss(),
    // The mocked API of the dev pages (src/app/dev/mock-api.ts); its worker is emitted only into a
    // build that holds them.
    msw(),
    // The page title is the product name from ar.json, there before any script runs.
    { name: 'app-title', transformIndexHtml: (html) => html.replace('<title></title>', `<title>${ar.app.name}</title>`) },
  ],
  // The e2e build's preview server (playwright.config.ts) sends the API to the backend of
  // `php artisan serve`, as the stack's web server does (docs/tests.md section 8).
  preview: {
    proxy: { '/api': 'http://127.0.0.1:8000', '/sanctum': 'http://127.0.0.1:8000' },
  },
  resolve: {
    alias: { '@': fileURLToPath(new URL('./src', import.meta.url)) },
  },
  test: {
    environment: 'jsdom',
    setupFiles: ['./src/test/setup.ts'],
    include: ['src/**/*.test.{ts,tsx}'],
    testTimeout: 30000,
  },
});
