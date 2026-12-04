import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vite';

// The playground ships PHP 8.4 only. The other PHP versions of @php-wasm/web resolve to stubs/php-version, whatever
// npm installed (package.json's "overrides" only save their download), and the ICU data (30 MB, for the intl
// extension, which the playground does not load) is replaced by an empty module.
const phpVersionStub = fileURLToPath(new URL('./stubs/php-version/index.js', import.meta.url));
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
  resolve: { alias: [{ find: /^@php-wasm\/(web|node)-(?!8-4$)\d+-\d+$/, replacement: phpVersionStub }] },
  plugins: [withoutIcu],
  worker: { format: 'es', plugins: () => [withoutIcu] },
  build: { target: 'es2022', chunkSizeWarningLimit: 2000 },
});
