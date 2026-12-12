# Статистика (Grafana)

**Зачем:** временные ряды скачивания suitable, откликов по резюме, отказов/откликов %, SKIP/APPLY/MAYBE, owner.  
**Где смотреть:** [Поиск работы](http://127.0.0.1:3000/d/job-search-2/poisk-raboty) → row **Статистика**.  
**В UI:** ссылка «Статистика» в шапке / `/?page=statistics` → редирект на Grafana (`GRAFANA_STATS_URL`).

## Источники

| Что | Откуда | Таблица / серия |
|--|--|--|
| SERP / уже были / скачано | FileCache `suitable_run_stats` → sync | `ui_suitable_run_stats` |
| Отклики по резюме | FileCache `applied_by_vacancy` → sync | `ui_applied_events` |
| Отказы (для %) | FileCache `chat_rejections` → sync | `ui_rejection_events` |
| Owner вакансии→резюме | FileCache `vacancy_resume_owner` → sync | `ui_vacancy_owner` |
| Снимок по резюме | sync из кешей | `ui_resume_stats` |
| Вердикты DevAI | Core `assessments` (+ owner) | SQL на дашборде |
| Живой лог ops | `telegram_dm_events` (анкета/капча/оффер/письмо) + `schedule.log` + `ops_events.log` + `job_status` + user-systemd | `ui_ops_log` (row **Живой лог**) |

Панели **«Отказы / отклики % по неделям × резюме»** и **«Отказы по дням × резюме»**: доля = отказы/отклики за **полную** календарную неделю МСК по живым PHP/PM/TPM (range не обрезает понедельник); дата отказа ≈ сообщение в чате (лаг 1–14 дн., из‑за этого % может быть >100%); без даты и старые резюме не входят.

Синк: `scripts/grafana/sync_live_jobs.py` (live job каждые 2 с, статистика каждые 30 с).  
Дашборд дописывается скриптом `scripts/grafana/patch_stats_dashboard.py` (под каждым блоком — text/markdown «что считается»).

## Что убрано из PHP

Страница `/?page=statistics` и классы `ListStatistics` / `StatisticsPageView` / `ListSuitableBatches` / `RejectionRatesByResume` — больше не в приложении.  
`SuitableRunStatsStore` и `SyncDailyProgress` остались (пишут кеш / `daily_metrics`).
