# SharpPHP Playground

A page that compiles C# with SharpPHP and runs the PHP it generates, all in the browser: PHP 8.4 compiled to
WebAssembly ([`@php-wasm/web`](https://www.npmjs.com/package/@php-wasm/web)) runs the compiler of this repository
(`../src`) in a worker. Nothing is sent to a server.

```bash
npm install
npm run dev       # http://localhost:5173, rebuilds on change
npm run build     # dist/, a static site
npm run preview   # serves dist/
```

- `scripts/bundle-sharp.mjs` packs `../src` and `php/run.php` into `public/sharp-php.json`, which the worker writes
  into PHP's file system; `php/run.php` builds and runs `/app/src/Program.cs` as `sharp run` does.
- Only PHP 8.4 is shipped: `package.json` overrides the other PHP versions of `@php-wasm/web` with
  `stubs/php-version`, and `vite.config.js` leaves out the ICU data of the `intl` extension.
- `examples/*.sphp` are the programs of the examples menu. They are real C#: each `*.expected.txt` is what .NET 10
  prints, and `tests/PlaygroundExamplesTest.php` checks that SharpPHP prints the same.
- The WebAssembly build of PHP has no fibers, so `async`/`await`, `Task.Delay`, threads and channels cannot run in
  the playground; the page says so and restarts PHP.
