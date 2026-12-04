import { EditorView, basicSetup } from 'codemirror';
import { Compartment, EditorState } from '@codemirror/state';
import { keymap } from '@codemirror/view';
import { StreamLanguage } from '@codemirror/language';
import { csharp } from '@codemirror/legacy-modes/mode/clike';
import { php } from '@codemirror/lang-php';
import { lintGutter, setDiagnostics } from '@codemirror/lint';
import { oneDark } from '@codemirror/theme-one-dark';
import './style.css';

const sources = import.meta.glob('../examples/*.sphp', { query: '?raw', import: 'default', eager: true });
const TITLES = {
  '1-records-linq': 'Records and LINQ',
  '2-money-decimal': 'Money with decimal',
  '3-csharp-semantics': "C#'s semantics, not PHP's",
  '4-pattern-matching': 'Pattern matching',
  '5-generics': 'Generics and generic math',
};

// A WebAssembly trap ("unreachable"): the browser's PHP has no fibers, which async/await and threads run on.
const NO_FIBERS =
  "The browser's PHP stopped: async/await, Task.Delay, threads and channels run on PHP fibers, which the WebAssembly " +
  'build of PHP that the playground uses does not have. They work with PHP on a server or on the command line ' +
  '(vendor/bin/sharp run). The playground has started PHP again.\n';
const examples = Object.entries(sources)
  .map(([path, code]) => ({ id: path.replace(/^.*\/|\.sphp$/g, ''), code }))
  .sort((a, b) => a.id.localeCompare(b.id));

const $ = (selector) => document.querySelector(selector);
const runButton = $('#run');
const stopButton = $('#stop');
const shareButton = $('#share');
const exampleSelect = $('#example');
const output = $('#output');
const fileSelect = $('#file');
const status = $('#status');
const versionLabel = $('#version');

// Light or dark, as the system says.
const dark = window.matchMedia('(prefers-color-scheme: dark)');
const editorTheme = new Compartment();
const phpTheme = new Compartment();
const themeFor = () => (dark.matches ? oneDark : []);

// Compile errors of the last run, shown in the editor too ("src/Program.cs(4,17): error SP0029: ...").
function diagnosticsFrom(stderr, doc) {
  const found = [];
  for (const match of stderr.matchAll(/Program\.cs\((\d+),(\d+)\): (error|warning) (SP\d+): (.*)/g)) {
    const line = doc.line(Math.min(Number(match[1]), doc.lines));
    const from = Math.min(line.from + Number(match[2]) - 1, line.to);
    // The token at the position, or the rest of the line.
    const word = /^[\w"'.]+/.exec(doc.sliceString(from, line.to))?.[0] ?? '';
    const to = word !== '' ? from + word.length : line.to;
    found.push({ from, to: Math.max(to, Math.min(from + 1, doc.length)), severity: match[3], message: `${match[4]}: ${match[5]}` });
  }
  return found;
}

function showDiagnostics(found) {
  editor.dispatch(setDiagnostics(editor.state, found));
}

const editor = new EditorView({
  parent: $('#editor'),
  state: EditorState.create({
    doc: '',
    extensions: [
      basicSetup,
      StreamLanguage.define(csharp),
      EditorState.tabSize.of(4),
      keymap.of([{ key: 'Mod-Enter', run: () => (run(), true) }]),
      lintGutter(),
      editorTheme.of(themeFor()),
    ],
  }),
});

const generated = new EditorView({
  parent: $('#generated'),
  state: EditorState.create({
    doc: '',
    extensions: [basicSetup, php({ plain: false }), EditorState.readOnly.of(true), EditorView.editable.of(false), phpTheme.of(themeFor())],
  }),
});

dark.addEventListener('change', () => {
  editor.dispatch({ effects: editorTheme.reconfigure(themeFor()) });
  generated.dispatch({ effects: phpTheme.reconfigure(themeFor()) });
});

function setDoc(view, text) {
  view.dispatch({ changes: { from: 0, to: view.state.doc.length, insert: text } });
}

// Tabs: Output and Generated PHP.
for (const tab of document.querySelectorAll('[role=tab]')) {
  tab.addEventListener('click', () => showTab(tab.dataset.panel));
}
function showTab(panel) {
  for (const tab of document.querySelectorAll('[role=tab]')) {
    const selected = tab.dataset.panel === panel;
    tab.setAttribute('aria-selected', String(selected));
    $(`#${tab.dataset.panel}-panel`).hidden = !selected;
  }
  fileSelect.hidden = panel !== 'generated' || fileSelect.options.length < 2;
  if (panel === 'generated') {
    generated.requestMeasure();
  }
}

// The worker: PHP 8.4 and the compiler. Stop ends it and starts a new one.
let worker = null;
let ready = false;
let running = null;
let pendingRun = false;
let generatedFiles = [];
let nextId = 1;

function startWorker() {
  ready = false;
  worker = new Worker(new URL('./worker.js', import.meta.url), { type: 'module' });
  worker.onmessage = ({ data }) => onMessage(data);
  worker.onerror = (event) => setStatus(`The playground could not start: ${event.message ?? 'unknown error'}`, 'error');
  worker.postMessage({ type: 'boot', bundleUrl: new URL('sharp-php.json', document.baseURI).href });
  updateButtons();
}

function onMessage(data) {
  if (data.type === 'status') {
    setStatus(data.text, 'busy');
  } else if (data.type === 'ready') {
    ready = true;
    versionLabel.textContent = `SharpPHP ${data.version} · PHP ${data.php}`;
    setStatus('Ready. Runs in your browser: nothing is sent to a server.', 'idle');
    updateButtons();
    if (pendingRun) {
      pendingRun = false;
      run();
    }
  } else if (data.type === 'result' && data.id === running) {
    running = null;
    showResult(data);
    updateButtons();
  } else if (data.type === 'error') {
    const trapped = /unreachable|RuntimeError/i.test(data.text);
    running = null;
    if (trapped) {
      output.replaceChildren();
      appendOutput(NO_FIBERS, 'stderr');
      worker.terminate();
      startWorker();
    }
    setStatus(trapped ? 'PHP stopped (no fibers in the browser); restarted.' : data.text, 'error');
    updateButtons();
  }
}

function run() {
  if (!ready) {
    pendingRun = true;
    setStatus('Starting PHP… the program runs as soon as it is ready.', 'busy');
    return;
  }
  if (running !== null) {
    return;
  }
  running = nextId++;
  showDiagnostics([]);
  setStatus('Compiling and running…', 'busy');
  updateButtons();
  worker.postMessage({ type: 'run', id: running, code: editor.state.doc.toString() });
}

function stop() {
  if (running === null) {
    return;
  }
  worker.terminate();
  running = null;
  appendOutput('\nStopped.\n', 'stderr');
  startWorker();
}

function showResult({ stdout, stderr, exitCode, milliseconds, files }) {
  output.replaceChildren();
  appendOutput(stdout, 'stdout');
  appendOutput(stderr, 'stderr');
  if (stdout === '' && stderr === '') {
    appendOutput('(no output)', 'note');
  }
  const diagnostics = diagnosticsFrom(stderr, editor.state.doc);
  showDiagnostics(diagnostics);

  generatedFiles = files;
  fileSelect.replaceChildren(...files.map((file, i) => new Option(file.path, String(i))));
  // The largest file first: the one with the most to see.
  const largest = files.reduce((best, file, i) => (file.code.length > (files[best]?.code.length ?? -1) ? i : best), 0);
  fileSelect.value = String(largest);
  setDoc(generated, files.length > 0 ? files[largest].code : '// Nothing was generated: the program does not compile.');
  fileSelect.hidden = $('#generated-panel').hidden || files.length < 2;

  const seconds = (milliseconds / 1000).toFixed(2);
  if (diagnostics.length > 0) {
    setStatus(`Does not compile (${diagnostics.length} error${diagnostics.length > 1 ? 's' : ''}).`, 'error');
    showTab('output');
  } else {
    setStatus(`Compiled to PHP and ran in ${seconds} s${exitCode !== 0 ? ` · exit code ${exitCode}` : ''}.`, exitCode === 0 ? 'idle' : 'error');
  }
}

function appendOutput(text, kind) {
  if (text === '') {
    return;
  }
  const span = document.createElement('span');
  span.className = kind;
  span.textContent = text.replace(/\x1b\[[0-9;]*m/g, '');
  output.append(span);
}

fileSelect.addEventListener('change', () => setDoc(generated, generatedFiles[Number(fileSelect.value)]?.code ?? ''));

function setStatus(text, kind) {
  status.textContent = text;
  status.dataset.kind = kind;
}

function updateButtons() {
  runButton.disabled = running !== null;
  runButton.textContent = running !== null ? 'Running…' : 'Run';
  stopButton.hidden = running === null;
}

// Examples and links: #example=2-money-decimal, or #code=... (the program itself, compressed).
exampleSelect.replaceChildren(...examples.map((example) => new Option(TITLES[example.id] ?? example.id, example.id)));
exampleSelect.addEventListener('change', () => {
  loadExample(exampleSelect.value);
  history.replaceState(null, '', `#example=${exampleSelect.value}`);
  run();
});

function loadExample(id) {
  const example = examples.find((e) => e.id === id) ?? examples[0];
  exampleSelect.value = example.id;
  setDoc(editor, example.code);
}

const toBase64Url = (bytes) => btoa(String.fromCharCode(...bytes)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
const fromBase64Url = (text) => Uint8Array.from(atob(text.replace(/-/g, '+').replace(/_/g, '/')), (c) => c.charCodeAt(0));

async function compress(text) {
  const stream = new Blob([text]).stream().pipeThrough(new CompressionStream('deflate-raw'));
  return toBase64Url(new Uint8Array(await new Response(stream).arrayBuffer()));
}

async function decompress(encoded) {
  const stream = new Blob([fromBase64Url(encoded)]).stream().pipeThrough(new DecompressionStream('deflate-raw'));
  return new Response(stream).text();
}

shareButton.addEventListener('click', async () => {
  const url = new URL(location.href);
  url.hash = `code=${await compress(editor.state.doc.toString())}`;
  history.replaceState(null, '', url.hash);
  try {
    await navigator.clipboard.writeText(url.href);
    setStatus('Link copied: it opens this program in the playground.', 'idle');
  } catch {
    setStatus('The address bar now holds a link to this program.', 'idle');
  }
});

runButton.addEventListener('click', run);
stopButton.addEventListener('click', stop);

async function initialProgram() {
  const hash = new URLSearchParams(location.hash.slice(1));
  if (hash.has('code')) {
    try {
      setDoc(editor, await decompress(hash.get('code')));
      exampleSelect.value = '';
      return;
    } catch {
      setStatus('The link does not hold a program; showing an example.', 'error');
    }
  }
  loadExample(hash.get('example') ?? examples[0].id);
}

await initialProgram();
startWorker();
run();
