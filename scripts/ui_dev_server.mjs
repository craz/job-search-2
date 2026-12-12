#!/usr/bin/env node
/**
 * Dev UI на :8888: статика с диска, PHP — пул php -S (round-robin).
 * Один php -S однопоточный; ui_php_pool.mjs поднимает N воркеров.
 * LiveReload/CSS/PDF/status не должны ждать тяжёлую главную.
 */
import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { URL } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(__dirname, '..');
const PUBLIC = path.join(ROOT, 'public');
const LISTEN_HOST = '127.0.0.1';
const LISTEN_PORT = Number(process.env.UI_PORT || 8888);
const PHP_HOST = '127.0.0.1';
// Не :8889 — часто занят Jupyter; снаружи всё равно :8888.
const PHP_PORT_BASE = Number(process.env.UI_PHP_PORT || 18789);
const PHP_WORKERS = Math.max(1, Math.min(16, Number(process.env.UI_PHP_WORKERS || 4)));
const PHP_PORTS = Array.from({ length: PHP_WORKERS }, (_, i) => PHP_PORT_BASE + i);
let phpRr = 0;

function nextPhpPort() {
  const port = PHP_PORTS[phpRr % PHP_PORTS.length];
  phpRr += 1;
  return port;
}

const MIME = {
  '.css': 'text/css; charset=utf-8',
  '.js': 'application/javascript; charset=utf-8',
  '.json': 'application/json; charset=utf-8',
  '.map': 'application/json; charset=utf-8',
  '.svg': 'image/svg+xml',
  '.png': 'image/png',
  '.jpg': 'image/jpeg',
  '.jpeg': 'image/jpeg',
  '.webp': 'image/webp',
  '.ico': 'image/x-icon',
  '.woff': 'font/woff',
  '.woff2': 'font/woff2',
  '.ttf': 'font/ttf',
  '.html': 'text/html; charset=utf-8',
};

function safePublicPath(urlPath) {
  const decoded = decodeURIComponent((urlPath || '/').split('?')[0]);
  const rel = decoded.replace(/^\/+/, '');
  const full = path.normalize(path.join(PUBLIC, rel));
  if (!full.startsWith(PUBLIC + path.sep) && full !== PUBLIC) {
    return null;
  }
  return full;
}

function isStaticPath(urlPath) {
  const p = (urlPath || '/').split('?')[0];
  if (p === '/style.css' || p.startsWith('/style.css/')) {
    return true;
  }
  if (p.startsWith('/build/')) {
    return true;
  }
  // favicon и прочие файлы в корне public
  if (/^\/[a-zA-Z0-9._-]+\.(ico|png|svg|jpg|jpeg|webp)$/.test(p)) {
    return true;
  }
  return false;
}

function sendFile(res, filePath) {
  const ext = path.extname(filePath).toLowerCase();
  const type = MIME[ext] || 'application/octet-stream';
  res.writeHead(200, {
    'Content-Type': type,
    'Cache-Control': 'no-store',
  });
  fs.createReadStream(filePath).pipe(res);
}

function proxyToPhp(req, res, attempt = 0) {
  const port = nextPhpPort();
  const headers = { ...req.headers, host: `${PHP_HOST}:${port}` };
  // Hop-by-hop не прокидываем — иначе бинарные ответы (PDF) иногда рвутся.
  delete headers.connection;
  delete headers['keep-alive'];
  delete headers['proxy-connection'];
  delete headers['transfer-encoding'];
  const opts = {
    hostname: PHP_HOST,
    port,
    path: req.url,
    method: req.method,
    headers,
  };
  const upstream = http.request(opts, (up) => {
    const outHeaders = { ...up.headers };
    delete outHeaders.connection;
    delete outHeaders['keep-alive'];
    delete outHeaders['transfer-encoding'];
    res.writeHead(up.statusCode || 502, outHeaders);
    up.pipe(res);
  });
  upstream.on('error', (err) => {
    // Другой воркер пула, если этот ещё не поднялся / умер.
    if (attempt + 1 < PHP_PORTS.length && !res.headersSent) {
      proxyToPhp(req, res, attempt + 1);
      return;
    }
    if (!res.headersSent) {
      res.writeHead(502, { 'Content-Type': 'text/plain; charset=utf-8' });
    }
    res.end(
      `PHP pool ${PHP_HOST}:${PHP_PORTS.join(',')} недоступен: ${err.message}`,
    );
  });
  if (attempt === 0) {
    req.pipe(upstream);
  } else {
    // Повтор без тела запроса (GET/HEAD); для POST попытка только первая.
    upstream.end();
  }
}

/**
 * php -S однопоточный: пока крутится главная/vacancies poll, PDF и status
 * через отдельный CLI-процесс (не ждут занятый :18789).
 */
function serveViaPhpCli(res, scriptRel, args, onOk) {
  const script = path.join(ROOT, scriptRel);
  const child = spawn('php', [script, ...args], {
    cwd: ROOT,
    env: process.env,
  });
  const chunks = [];
  let err = '';
  child.stdout.on('data', (d) => chunks.push(d));
  child.stderr.on('data', (d) => {
    err += d.toString('utf8');
  });
  child.on('error', (e) => {
    if (!res.headersSent) {
      res.writeHead(500, { 'Content-Type': 'text/plain; charset=utf-8' });
    }
    res.end('cli spawn failed: ' + e.message);
  });
  child.on('close', (code) => {
    if (code !== 0) {
      if (!res.headersSent) {
        res.writeHead(code === 1 ? 404 : 500, {
          'Content-Type': 'text/plain; charset=utf-8',
        });
      }
      res.end(err.trim() || 'cli failed');
      return;
    }
    onOk(Buffer.concat(chunks), err);
  });
}

function tryFastPath(req, res) {
  if (req.method !== 'GET' && req.method !== 'HEAD') {
    return false;
  }
  let parsed;
  try {
    parsed = new URL(req.url || '/', `http://${LISTEN_HOST}`);
  } catch {
    return false;
  }
  const job = parsed.searchParams.get('job') || '';
  const format = parsed.searchParams.get('format') || '';

  if (job === 'status' && format === 'json') {
    serveViaPhpCli(res, 'scripts/ui_job_status.php', [], (buf) => {
      res.writeHead(200, {
        'Content-Type': 'application/json; charset=utf-8',
        'Cache-Control': 'no-store',
      });
      res.end(buf);
    });
    return true;
  }

  if (job === 'score_progress' && format === 'json') {
    const resume = parsed.searchParams.get('resume') || '';
    serveViaPhpCli(res, 'scripts/ui_score_progress.php', [resume], (buf) => {
      res.writeHead(200, {
        'Content-Type': 'application/json; charset=utf-8',
        'Cache-Control': 'no-store',
      });
      res.end(buf);
    });
    return true;
  }

  if (job === 'resume_pdf_file') {
    const id = parsed.searchParams.get('id') || '';
    if (!/^\d+$/.test(id)) {
      res.writeHead(400, { 'Content-Type': 'text/plain; charset=utf-8' });
      res.end('bad id');
      return true;
    }
    serveViaPhpCli(res, 'scripts/ui_serve_resume_pdf.php', [id], (buf, err) => {
      const utfName =
        (err.split(/\r?\n/)[0] || `resume-${id}.pdf`).trim() || `resume-${id}.pdf`;
      const asciiFallback = `resume-${id}.pdf`;
      res.writeHead(200, {
        'Content-Type': 'application/pdf',
        'Content-Length': String(buf.length),
        'Content-Disposition':
          `attachment; filename="${asciiFallback}"; filename*=UTF-8''${encodeURIComponent(utfName)}`,
        'Cache-Control': 'private, max-age=0, no-cache',
      });
      res.end(buf);
    });
    return true;
  }

  return false;
}

const server = http.createServer((req, res) => {
  const urlPath = req.url || '/';
  if (req.method === 'GET' || req.method === 'HEAD') {
    if (isStaticPath(urlPath)) {
      const filePath = safePublicPath(urlPath);
      if (filePath && fs.existsSync(filePath) && fs.statSync(filePath).isFile()) {
        if (req.method === 'HEAD') {
          const ext = path.extname(filePath).toLowerCase();
          res.writeHead(200, {
            'Content-Type': MIME[ext] || 'application/octet-stream',
            'Cache-Control': 'no-store',
          });
          res.end();
          return;
        }
        sendFile(res, filePath);
        return;
      }
      res.writeHead(404, { 'Content-Type': 'text/plain; charset=utf-8' });
      res.end('Not found');
      return;
    }
  }
  if (tryFastPath(req, res)) {
    return;
  }
  proxyToPhp(req, res);
});

server.listen(LISTEN_PORT, LISTEN_HOST, () => {
  console.log(
    `UI proxy http://${LISTEN_HOST}:${LISTEN_PORT}/ → static + PHP pool ${PHP_PORTS.map((p) => `:${p}`).join(' ')}`,
  );
});
