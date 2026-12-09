<?php

declare(strict_types=1);

// Starts the language server of a project as an editor does and checks, on Windows, that it answers with
// diagnostics and completion for a file URI written as VS Code writes it (file:///c%3A/...) or as PhpStorm's
// LSP4IJ writes it (file:///C:/...). Usage: php windows-lsp-check.php PROJECT_DIR vscode|lsp4ij

[$script, $root, $style] = $argv + [null, null, 'vscode'];
$root = (string) realpath((string) $root);

function fileUri(string $path, string $style): string
{
    $path = str_replace('\\', '/', $path);
    if (preg_match('~^([A-Za-z]):(/.*)$~', $path, $m) !== 1) {
        return 'file://' . implode('/', array_map('rawurlencode', explode('/', $path)));
    }
    $rest = implode('/', array_map('rawurlencode', explode('/', $m[2])));

    return $style === 'vscode' ? 'file:///' . strtolower($m[1]) . '%3A' . $rest : 'file:///' . strtoupper($m[1]) . ':' . $rest;
}

$stderr = $root . DIRECTORY_SEPARATOR . "lsp-$style-stderr.txt";
$process = proc_open([PHP_BINARY, $root . '/vendor/bin/sharp', 'lsp'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $stderr, 'w']], $pipes, $root);
if (!is_resource($process)) {
    echo "FAIL: the server did not start\n";
    exit(1);
}

/** Whether two file URIs name the same file: VS Code writes file:///c%3A/..., the server file:///C:/... */
function sameFile(string $a, string $b): bool
{
    return strtolower(rawurldecode($a)) === strtolower(rawurldecode($b));
}

function send($pipe, array $message): void
{
    $json = json_encode(['jsonrpc' => '2.0'] + $message, JSON_UNESCAPED_SLASHES);
    fwrite($pipe, 'Content-Length: ' . strlen($json) . "\r\n\r\n" . $json);
    fflush($pipe);
}

function receive($pipe): ?array
{
    $length = null;
    while (($line = fgets($pipe)) !== false) {
        $line = rtrim($line, "\r\n");
        if ($line === '') {
            break;
        }
        if (preg_match('/^Content-Length:\s*(\d+)/i', $line, $m) === 1) {
            $length = (int) $m[1];
        }
    }
    if ($length === null) {
        return null;
    }
    $body = '';
    while (strlen($body) < $length && !feof($pipe)) {
        $body .= fread($pipe, $length - strlen($body));
    }

    return json_decode($body, true);
}

/** Reads messages until the response to $id; returns it and the notifications read on the way. */
function until($pipe, int $id, array &$notifications): ?array
{
    while (($message = receive($pipe)) !== null) {
        if (($message['id'] ?? null) === $id && !isset($message['method'])) {
            return $message;
        }
        if (isset($message['method'])) {
            $notifications[] = $message;
            if (isset($message['id'])) { // a request from the server: answer it
                send($GLOBALS['pipes'][0], ['id' => $message['id'], 'result' => null]);
            }
        }
    }

    return null;
}

$file = $root . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Program.sphp';
$uri = fileUri($file, $style);
$rootUri = fileUri($root, $style);
echo "root URI: $rootUri\nfile URI: $uri\n";

$withError = "using System;\r\n\r\nnamespace App;\r\n\r\npublic class Program\r\n{\r\n    public static void Main(string[] args)\r\n    {\r\n        int x = \"s\";\r\n        Helper();\r\n    }\r\n\r\n    static void Helper() { }\r\n}\r\n";
$withDot = "using System;\r\n\r\nnamespace App;\r\n\r\npublic class Program\r\n{\r\n    public static void Main(string[] args)\r\n    {\r\n        Console.\r\n    }\r\n}\r\n";

$notifications = [];
send($pipes[0], ['id' => 1, 'method' => 'initialize', 'params' => [
    'processId' => getmypid(), 'rootUri' => $rootUri, 'capabilities' => new stdClass(),
    'workspaceFolders' => [['uri' => $rootUri, 'name' => basename($root)]],
]]);
$init = until($pipes[1], 1, $notifications);
echo 'initialize: ' . ($init === null ? 'NO ANSWER' : (isset($init['error']) ? 'ERROR ' . json_encode($init['error']) : 'ok, server ' . json_encode($init['result']['serverInfo'] ?? null))) . "\n";
send($pipes[0], ['method' => 'initialized', 'params' => new stdClass()]);
send($pipes[0], ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => $uri, 'languageId' => 'sharpphp', 'version' => 1, 'text' => $withError]]]);

send($pipes[0], ['id' => 2, 'method' => 'textDocument/hover', 'params' => ['textDocument' => ['uri' => $uri], 'position' => ['line' => 8, 'character' => 12]]]);
$hover = until($pipes[1], 2, $notifications);
echo 'hover on x: ' . json_encode($hover['result']['contents'] ?? $hover['error'] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

send($pipes[0], ['id' => 4, 'method' => 'textDocument/definition', 'params' => ['textDocument' => ['uri' => $uri], 'position' => ['line' => 9, 'character' => 10]]]);
$definition = until($pipes[1], 4, $notifications);
echo 'definition of Helper: ' . json_encode($definition['result'] ?? $definition['error'] ?? null, JSON_UNESCAPED_SLASHES) . "\n";

// The diagnostics of the opened file are published after a pause: read until they come.
$ok = false;
for ($i = 0; $i < 200 && !$ok; $i++) {
    $message = null;
    foreach ($notifications as $k => $n) {
        unset($notifications[$k]);
        $message = $n;
        break;
    }
    $message ??= receive($pipes[1]);
    if ($message === null) {
        break;
    }
    if (($message['method'] ?? '') === 'textDocument/publishDiagnostics') {
        $items = $message['params']['diagnostics'];
        echo 'diagnostics for ' . $message['params']['uri'] . ': ' . count($items) . ($items !== [] ? ' — ' . $items[0]['message'] . ' at line ' . $items[0]['range']['start']['line'] : '') . "\n";
        $ok = sameFile($message['params']['uri'], $uri) && $items !== [];
    }
}
echo $ok ? "OK: the error of the opened file is reported for it\n" : "FAIL: no error reported for the opened file\n";

send($pipes[0], ['method' => 'textDocument/didChange', 'params' => ['textDocument' => ['uri' => $uri, 'version' => 2], 'contentChanges' => [['text' => $withDot]]]]);
send($pipes[0], ['id' => 3, 'method' => 'textDocument/completion', 'params' => ['textDocument' => ['uri' => $uri], 'position' => ['line' => 8, 'character' => 16]]]);
$completion = until($pipes[1], 3, $notifications);
$items = $completion['result']['items'] ?? $completion['result'] ?? [];
$labels = array_map(fn(array $i): string => $i['label'], is_array($items) ? $items : []);
$hasWriteLine = in_array('WriteLine', $labels, true);
echo 'completion after Console.: ' . count($labels) . ' items' . ($hasWriteLine ? ', WriteLine among them' : '') . "\n";
$ok = $ok && $hasWriteLine;

send($pipes[0], ['id' => 5, 'method' => 'shutdown']);
until($pipes[1], 5, $notifications);
send($pipes[0], ['method' => 'exit']);
fclose($pipes[0]);
fclose($pipes[1]);
$exit = proc_close($process);
echo "server exit code: $exit\n";
$errors = (string) @file_get_contents($stderr);
if (trim($errors) !== '') {
    echo "server stderr:\n" . substr($errors, 0, 3000) . "\n";
}
echo $ok ? "LSP $style: OK\n" : "LSP $style: FAIL\n";
exit($ok ? 0 : 1);
