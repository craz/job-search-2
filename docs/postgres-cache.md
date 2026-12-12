# Операционный кеш в Core Postgres

**Зачем:** все системы сбора/хранения данных job_search_2 живут в Core Postgres, а не в `data/cache/*.json`.  
**Что делает:** `PostgresCache` реализует контракт `Cache` поверх таблицы `js2_cache` (JSONB); бинарники — `js2_blobs`; статус UI-job — ключ `job_status`.  
**Где код:** `Infrastructure/Cache/PostgresCache.php`, `CacheFactory`, `PgsqlBlobStore`, `Application/Cache/MigrateFileCacheToPostgres`, CLI `php bin/hh.php cache-migrate`.

## Таблицы

| Таблица | Назначение |
|--|--|
| `js2_cache` | ключ → JSONB payload + `saved_at` (бывший FileCache) |
| `js2_blobs` | png/прочие бинарники (bot-wall и т.п.) |
| `resume_pdf_versions` | журнал PDF (BYTEA), отдельно |
| `labor_book_extracts` / `labor_book_records` | официальная выписка СТД-Р (PDF BYTEA + записи); файл также в `data/documents/labor_book/` |
| Core `telegram_dm_events` | журнал TG DM (jsonl — только offline-fallback) |

## Поток

1. Entrypoint (`HhCli` / `public/index.php` / scoring) → `CacheFactory::fromProjectRoot` → `PostgresCache`.
2. Одноразово: `php bin/hh.php cache-migrate` читает `data/cache/*.json` (+ `job.status.json`, png) → upsert в PG.
3. Grafana sync (`scripts/grafana/sync_live_jobs.py`) читает `js2_cache` (fallback на файлы).
4. `JobBusy`: flock в `data/locks/job_busy.lock` (mutex), статус — `js2_cache.job_status`.

## Не в PG (намеренно)

Секреты и ephemeral: `hh_storage_state.json`, OAuth-токены, капча-скрины в `data/captcha/`, PID/log демонов, flock-файлы.

## Откат

`JS2_CACHE_DRIVER=file` + `JS2_CACHE_DIR=…/data/cache` в `.env`.

## Крупные ключи (owner / peers)

`vacancy_resume_owner` (~10k+ записей) нельзя читать/писать целиком на каждый `get`/`put` — это O(n²) в reconcile.  
`VacancyResumeOwnerStore`: in-memory memo + `beginDefer()`/`commitDefer()` (один `cache->set` на пачку).  
`vacancies`: закрывает Playwright (`BrowserGateway::close`) до owner-reconcile.
