// Dev helper: runs a PHP script with the right php.exe, so `npm run …` works
// on Windows where the PHP on PATH may lack pdo_mysql/curl.
// Uses PHP_BIN from .env, else the newest WAMP PHP, else `php`.
// On a server without Node, call php directly instead (see README).
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');

function phpBin() {
  try {
    const m = fs.readFileSync(path.join(root, '.env'), 'utf8').match(/^PHP_BIN=(.+)$/m);
    if (m && m[1].trim()) return m[1].trim();
  } catch {}
  const wamp = 'C:/wamp64/bin/php';
  if (fs.existsSync(wamp)) {
    const versions = fs
      .readdirSync(wamp)
      .filter((d) => /^php8\.\d+\.\d+$/.test(d))
      .sort((a, b) => a.slice(3).localeCompare(b.slice(3), undefined, { numeric: true }));
    if (versions.length) return `${wamp}/${versions.at(-1)}/php.exe`;
  }
  return 'php';
}

// WAMP's php.ini has no CA bundle for curl; WAMP ships one next to its PHP builds.
const extra = [];
const cacert = 'C:/wamp64/bin/php/cacert.pem';
if (fs.existsSync(cacert)) extra.push('-d', `curl.cainfo=${cacert}`, '-d', `openssl.cafile=${cacert}`);

const child = spawn(phpBin(), [...extra, ...process.argv.slice(2)], { cwd: root, stdio: 'inherit' });
child.on('exit', (code) => process.exit(code ?? 1));
