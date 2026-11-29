import react from '@vitejs/plugin-react';
import path from 'node:path';
import { defineConfig } from 'vite';

export default defineConfig({
  base: './',
  build: {
    cssMinify: false,
    rollupOptions: { output: { entryFileNames: 'assets/app.js', assetFileNames: 'assets/[name][extname]' } },
  },
  plugins: [react()],
  resolve: { alias: [
      { find: '@/tailwind.config', replacement: path.resolve(import.meta.dirname, 'tailwind.config.ts') },
      { find: '@', replacement: path.resolve(import.meta.dirname, 'src') },
    ] },
});
