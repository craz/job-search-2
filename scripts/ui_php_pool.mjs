#!/usr/bin/env node
/**
 * Пул php -S для UI: однопоточный built-in не держит параллель —
 * поднимаем N воркеров на соседних портах, прокси раздаёт round-robin.
 *
 * Env:
 *   UI_PHP_PORT=18789      базовый порт (воркер 0)
 *   UI_PHP_WORKERS=4       число воркеров
 */
import { spawn } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(__dirname, '..');
const PUBLIC = path.join(ROOT, 'public');
const BASE_PORT = Number(process.env.UI_PHP_PORT || process.env.UI_PHP_PORT_BASE || 18789);
const WORKERS = Math.max(1, Math.min(16, Number(process.env.UI_PHP_WORKERS || 4)));
const HOST = '127.0.0.1';

/** @type {import('node:child_process').ChildProcess[]} */
const children = [];
let shuttingDown = false;

function startWorker(index) {
  const port = BASE_PORT + index;
  const child = spawn('php', ['-S', `${HOST}:${port}`, '-t', PUBLIC], {
    cwd: ROOT,
    stdio: ['ignore', 'pipe', 'pipe'],
    env: process.env,
  });
  child.stdout?.on('data', (buf) => {
    process.stdout.write(`[php:${port}] ${buf}`);
  });
  child.stderr?.on('data', (buf) => {
    process.stderr.write(`[php:${port}] ${buf}`);
  });
  child.on('exit', (code, signal) => {
    if (shuttingDown) {
      return;
    }
    console.error(`[php-pool] worker :${port} exited code=${code} signal=${signal} — restart`);
    const idx = children.indexOf(child);
    if (idx >= 0) {
      children[idx] = startWorker(index);
    }
  });
  return child;
}

function shutdown(signal) {
  if (shuttingDown) {
    return;
  }
  shuttingDown = true;
  console.log(`[php-pool] ${signal} — stop ${children.length} workers`);
  for (const child of children) {
    try {
      child.kill('SIGTERM');
    } catch {
      // ignore
    }
  }
  setTimeout(() => process.exit(0), 400).unref();
}

for (let i = 0; i < WORKERS; i++) {
  children.push(startWorker(i));
}

const ports = Array.from({ length: WORKERS }, (_, i) => BASE_PORT + i);
console.log(`[php-pool] ${WORKERS}× php -S on ${ports.map((p) => `:${p}`).join(' ')}`);

process.on('SIGINT', () => shutdown('SIGINT'));
process.on('SIGTERM', () => shutdown('SIGTERM'));
