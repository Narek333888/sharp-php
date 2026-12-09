'use strict';

// How the extension starts PHP. On Windows, Node starts .exe and .com files only: a batch file, such as the php.bat
// that Laravel Herd puts on the PATH or a php.cmd shim, has to run through cmd.exe (Node refuses to spawn one with
// EINVAL since 18.20.2), and a bare "php" that is such a file on the PATH is not found at all (ENOENT). Kept apart
// from extension.js, which needs VS Code, so that it can be tested with Node alone.

const path = require('path');
const fs = require('fs');

/**
 * The file that Windows runs for a command name or path, looked up as a command prompt looks it up: a name
 * without a directory in each directory of the PATH, with each extension of PATHEXT; null when there is none.
 *
 * @param {string} name
 * @param {NodeJS.ProcessEnv} env
 * @returns {string|null}
 */
function findWindowsExecutable(name, env) {
    const extensions = (env.PATHEXT || '.COM;.EXE;.BAT;.CMD').split(';').filter((e) => e !== '');
    const withExtensions = (base) => (path.win32.extname(base) !== '' ? [base] : []).concat(extensions.map((e) => base + e));
    const directories = /[\\/]/.test(name) ? [null] : (env.PATH || env.Path || '').split(';').filter((d) => d !== '');
    for (const directory of directories) {
        for (const candidate of withExtensions(directory === null ? name : path.win32.join(directory, name))) {
            try {
                if (fs.statSync(candidate).isFile()) {
                    return candidate;
                }
            } catch {
                // not there
            }
        }
    }

    return null;
}

/**
 * The command, arguments and spawn options that start PHP with the given arguments.
 *
 * @param {string} php the PHP setting: a name on the PATH ("php") or a path
 * @param {string[]} args
 * @param {string} platform process.platform
 * @param {NodeJS.ProcessEnv} env
 * @returns {{command: string, args: string[], options: {windowsVerbatimArguments?: boolean}}}
 */
function phpCommand(php, args, platform = process.platform, env = process.env) {
    if (platform !== 'win32') {
        return { command: php, args, options: {} };
    }
    const found = findWindowsExecutable(php, env);
    if (found === null || !/\.(bat|cmd)$/i.test(found)) {
        return { command: found ?? php, args, options: {} };
    }
    // cmd.exe /s /c "..." runs what is between the outer quotes as it is; each part is quoted for spaces in paths.
    const line = [found, ...args].map((part) => `"${part}"`).join(' ');

    return { command: env.ComSpec || 'cmd.exe', args: ['/d', '/s', '/c', `"${line}"`], options: { windowsVerbatimArguments: true } };
}

module.exports = { phpCommand, findWindowsExecutable };
