// The playground's PHP: PHP 8.4 compiled to WebAssembly, with the SharpPHP compiler in its file system. It runs in a
// worker, so a program that never ends does not freeze the page (the page stops it by ending the worker).
import { PHP } from '@php-wasm/universal';
import { loadWebRuntime } from '@php-wasm/web';

const CLASSES = '/app/var/sharp/classes';
let php = null;

const post = (message) => self.postMessage(message);

async function boot(bundleUrl) {
  post({ type: 'status', text: 'Downloading PHP 8.4 (WebAssembly)…' });
  const [runtime, bundle] = await Promise.all([
    loadWebRuntime('8.4'),
    fetch(bundleUrl).then((response) => {
      if (!response.ok) {
        throw new Error(`Cannot load the compiler (${response.status})`);
      }
      return response.json();
    }),
  ]);
  php = new PHP(runtime);

  post({ type: 'status', text: 'Loading the SharpPHP compiler…' });
  for (const [path, text] of Object.entries(bundle.files)) {
    const file = `/sharp/${path}`;
    php.mkdir(file.slice(0, file.lastIndexOf('/')));
    php.writeFile(file, text);
  }
  php.mkdir('/app/src');

  const probe = await php.run({ code: '<?php echo PHP_VERSION;' });
  post({ type: 'ready', version: bundle.version, php: probe.text });
}

function generatedFiles(dir = CLASSES, files = []) {
  if (!php.isDir(dir)) {
    return files;
  }
  for (const name of php.listFiles(dir).sort()) {
    const path = `${dir}/${name}`;
    if (php.isDir(path)) {
      generatedFiles(path, files);
    } else if (name.endsWith('.php')) {
      files.push({ path: path.slice(CLASSES.length + 1), code: php.readFileAsText(path) });
    }
  }
  return files;
}

async function run(id, code) {
  if (php.isDir('/app/var')) {
    php.rmdir('/app/var', { recursive: true });
  }
  php.writeFile('/app/src/Program.cs', code);

  const started = performance.now();
  const response = await php.runStream({ scriptPath: '/sharp/run.php' });
  const [stdout, stderr, exitCode] = await Promise.all([response.stdoutText, response.stderrText, response.exitCode]);
  const milliseconds = Math.round(performance.now() - started);

  post({ type: 'result', id, stdout, stderr, exitCode, milliseconds, files: generatedFiles() });
}

self.onmessage = async ({ data }) => {
  try {
    if (data.type === 'boot') {
      await boot(data.bundleUrl);
    } else if (data.type === 'run') {
      await run(data.id, data.code);
    }
  } catch (error) {
    post({ type: 'error', id: data.id, text: String(error?.message ?? error) });
  }
};
