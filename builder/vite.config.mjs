import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vite';

/**
 * Builds the form builder into one script and one style sheet with fixed names, which Craft's asset bundle
 * publishes (and Craft adds its own cache-busting). The output is committed, so a site never needs Node.
 */
export default defineConfig({
  root: fileURLToPath(new URL('.', import.meta.url)),
  oxc: {
    jsx: { runtime: 'automatic', importSource: 'preact' },
  },
  build: {
    outDir: fileURLToPath(new URL('../src/web/assets/builder/dist', import.meta.url)),
    emptyOutDir: true,
    target: 'es2022',
    sourcemap: false,
    lib: {
      entry: fileURLToPath(new URL('./src/main.jsx', import.meta.url)),
      name: 'QuickFormsBuilder',
      formats: ['iife'],
      fileName: () => 'builder.js',
      cssFileName: 'builder',
    },
  },
});
