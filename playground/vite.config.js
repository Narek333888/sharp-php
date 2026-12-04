import { defineConfig } from 'vite';

// The playground ships PHP 8.4 only: package.json's "overrides" replace the other PHP versions of @php-wasm/web
// with stubs/php-version, and the ICU data (30 MB, for the intl extension, which the playground does not load) is
// replaced by an empty module.
const withoutIcu = {
  name: 'without-icu',
  enforce: 'pre',
  resolveId(id) {
    return id.endsWith('/icu.dat') ? '\0without-icu' : null;
  },
  load(id) {
    return id === '\0without-icu' ? 'export default "";' : null;
  },
};

export default defineConfig({
  base: './',
  assetsInclude: [/\.dat$/, /\.so$/, /\.la$/],
  optimizeDeps: { exclude: ['@php-wasm/web', '@php-wasm/universal'] },
  plugins: [withoutIcu],
  worker: { format: 'es', plugins: () => [withoutIcu] },
  build: { target: 'es2022', chunkSizeWarningLimit: 2000 },
});
