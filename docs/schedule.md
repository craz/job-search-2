# Планировщик (авто-задачи)

**Зачем:** гонять HH-джобы без клика.  
**Что делает:** демон читает `config/schedule.json`, по интервалу вызывает `php bin/hh.php <command>`.  
**Где код:** `ScheduleConfig`, `ScheduleStore`, `RunScheduledTasks`, `ScheduleDaemon`, `DescribeSchedule`, `JobBusy`, `hh.php schedule*`.

## Команды

| CLI | Смысл |
|--|--|
| `php bin/hh.php schedule` | демон (блокирует процесс; nohup / systemd) |
| `schedule-once` | один тик (удобно из cron) |
| `schedule-status` | JSON: running + last_run |
| `schedule-stop` | SIGTERM демону |

Лог: `data/cache/schedule.log`. Pid: `data/cache/schedule.pid` + FileCache `schedule_state`.

Live-статус: `GET /?job=schedule_status&format=json&task=chats|resume_views|vacancies` → `ScheduleStatusPoll` на главной / чатах / вакансиях.

## Задачи

Файл `config/schedule.json`:

| id | every | команда | смысл |
|--|--|--|
| `apply_offer` | 60 с | `apply-offer` | TG: при «Смотрим» ≥5 (10:00–23:00 МСК) — оффер go / число(пачка) / no; на go — apply-consider по всем резюме (**первый в JSON** — приоритет над sync) |
| `chats` | 3600 с | `chats` | полный список + digests (до 500) + сразу TG на внимание |
| `resume_views` | 600 с | `resume-views` | просмотры резюме |
| `vacancies` | 1800 с | `vacancies` | **shallow:** первые **5** стр. suitable → detail+DevAI на новые; затем **подработки** (все профили + DevAI pending, `SIDEGIGS_SCORE_LIMIT` default 20) |
| `vacancies_full` | 7200 с | `vacancies-full` | **full:** сверка покрытия suitable + тот же хвост подработок |

Новые задачи — строка в JSON (`id`, `command`, `every_seconds`, `enabled`). Белый список команд в `RunScheduledTasks`.

## Busy / spawn

- Статус: PostgresCache `job_status` + flock `data/locks/job_busy.lock` (`Infrastructure/Job/JobBusy`). Legacy-файл `data/cache/job.status.json` — зеркало, не источник правды.
- UI и schedule атомарно `tryMarkRunning` (без TOCTOU двух кликов).
- Долгие sync (`chats` / `vacancies` / `vacancies-full` / `resume-views` / …) — **nohup** + сразу `bindPid($!)` в статус; демон тикает дальше (~30 с), не ждёт конец Playwright.
- Живой pid **всегда** держит слот (таймаут «stale» больше не открывает второй Playwright, пока процесс существует). Orphan-scan `/proc` — если статус сбросили, а `hh.php vacancies|apply|…` ещё жив.
- `apply-offer` — короткий foreground exec: TG-оффер/poll **можно при занятом sync**; сам apply на `go` ждёт свободный слот (`pending_go` + `job_busy_on_go` → следующий тик, без повторного `go` в TG; в TG пишем «принял, жду слот»). При `pending_go` фоновый sync **не стартует**. Живой apply не сносится минутным тиком (`already_applying`). Owner-команды `help` / `status` — тот же тик.
- `vacancies` после SERP/DevAI **отпускает** Playwright-слот до тяжёлого owner-reconcile (иначе go часами ждёт).
- Playwright один: sync и apply не параллелятся.
- Поле `slot`: `sync` | `apply` (метка в статусе).
- Одна due-задача за тик.

## Старт

Канон после reboot — user-systemd ([autostart.md](autostart.md)):

```bash
systemctl --user restart job-search-2-schedule.service
```

Вручную (не вместе с unit):

```bash
nohup php bin/hh.php schedule >> data/cache/schedule.log 2>&1 &
php bin/hh.php schedule-status
```

После правки `schedule.json` — `systemctl --user restart job-search-2-schedule` (или `schedule-stop` + снова `schedule`).
