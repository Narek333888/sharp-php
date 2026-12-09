'use strict';

// Starts "sharp --version" as the VS Code extension starts the language server, with PHP as a php.bat (as Laravel
// Herd has it) in a folder with a space: found on the Path as "php", and given as the full path of the .bat file.
// Usage: node windows-php-bat-check.js FOLDER_WITH_PHP_BAT (with APP set to the project folder)

const { phpCommand } = require('../editors/sharpphp/php-command.js');
const { spawnSync } = require('child_process');

const bin = process.argv[2];
const server = `${process.env.APP}\\vendor\\bin\\sharp`;
const onlyBatOnPath = { ...process.env, PATH: `${bin};${process.env.SystemRoot}\\System32` };
delete onlyBatOnPath.Path;
let ok = true;
for (const [php, env] of [['php', onlyBatOnPath], [`${bin}\\php.bat`, process.env]]) {
    const command = phpCommand(php, [server, '--version'], 'win32', env);
    const result = spawnSync(command.command, command.args, { env, encoding: 'utf8', windowsHide: true, ...command.options });
    const output = (result.stdout || '').trim();
    console.log(`${php} -> ${command.command} ${JSON.stringify(command.args)} -> exit ${result.status}: ${output} ${(result.stderr || '').trim()} ${result.error ? result.error.message : ''}`);
    ok = ok && result.status === 0 && /^SharpPHP \d/.test(output);
}
process.exit(ok ? 0 : 1);
