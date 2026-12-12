# PDF резюме — журнал версий

**Зачем:** скачать PDF с hh.ru (как «Скачать → Adobe Reader • pdf») и хранить версии.  
**Где:** кнопка-стрелка рядом с иконкой текста в колонке «Вакансий» на главной.  
**Хранение:** Core Postgres, таблица `resume_pdf_versions` (колонка `pdf BYTEA`). Дубли по `(resume_external_id, sha256)` не плодятся.

## Поток

```
UI .js-resume-pdf → модалка журнала
  → «Скачать PDF с hh.ru» → /?busy=resume_pdf&resume=…
    → php bin/hh.php resume-pdf <id>
      → Playwright context.request GET resume_converter/…&type=pdf
      → PgsqlResumePdfVersionStore::put (BYTEA)
  → «Скачать» в журнале → /?job=resume_pdf_file&id=N
```

## CLI

```bash
php bin/hh.php resume-pdf              # все из кеша resumes
php bin/hh.php resume-pdf <resume_id>  # одно
```

## Код

| Слой | Классы |
|--|--|
| Domain | `ResumePdfVersion`, `ResumePdfVersionStore`, `ApplicantPages::readResumePdf` |
| Application | `DownloadResumePdf` |
| Infrastructure | `PgsqlResumePdfVersionStore`, `ApplicantPages::readResumePdf` |
| UI | `HtmlPageView` + `assets/ts/ui/ResumePdfModal.ts` |

Подключение PG: `CORE_PGHOST` / `CORE_PGPORT` / `CORE_PGUSER` / `CORE_PGPASSWORD` / `CORE_PGDATABASE` в `.env` (или `LIVE_PG*`, как у grafana sync). По умолчанию — Core `job_search` в docker-сети.

Бэкап перед фичей: `data/backups/job_search_core_*.dump`.
