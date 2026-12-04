// Packs the compiler and runtime library (../src) with php/run.php into public/sharp-php.json, which the playground's
// worker writes into the PHP file system of the browser. Run by "npm run dev" and "npm run build".
import { readFileSync, readdirSync, statSync, writeFileSync, mkdirSync } from 'node:fs';
import { dirname, join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = join(here, '..', '..');
const files = {};

function add(dir) {
  for (const name of readdirSync(dir).sort()) {
    const path = join(dir, name);
    if (statSync(path).isDirectory()) {
      add(path);
    } else if (name.endsWith('.php')) {
      files[relative(root, path).split('\\').join('/')] = readFileSync(path, 'utf8');
    }
  }
}

add(join(root, 'src'));
files['run.php'] = readFileSync(join(here, '..', 'php', 'run.php'), 'utf8');

const emitter = files['src/CodeGen/Emitter.php'];
const version = /VERSION = '([^']+)'/.exec(emitter)?.[1] ?? 'dev';

mkdirSync(join(here, '..', 'public'), { recursive: true });
writeFileSync(join(here, '..', 'public', 'sharp-php.json'), JSON.stringify({ version, files }));
console.log(`SharpPHP ${version}: ${Object.keys(files).length} files in public/sharp-php.json`);
