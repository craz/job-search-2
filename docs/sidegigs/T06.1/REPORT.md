# T06.1 — Модуль «Подработки» (HH MVP)

Дата: 11.12.2026 (Europe/Moscow).

## Цель

Отдельный контур поиска проектной/частичной удалённой занятости на HH без нарушения эксперимента T02.9 (D7 = 17.12.2026).

## Архитектура и решения

- Канон HH: Playwright keyword-SERP (`employment_form=PROJECT|PART`, `work_format=REMOTE`), не OAuth API.
- Тела вакансий: Core `ingestVacancy` upsert по HH id (без `resume_suitable` SearchRun, без `AssignVacancyResume`).
- Overlay: `js2_cache.sidegigs_offers`, оценки: `js2_cache.sidegigs_assessments` (не Core assessments / не `job-search-2-devai`).
- Провайдер: `SideGigSource` → `HhSideGigSource` (FL/Workspace не реализованы).
- Отправка отклика **выключена** до D7; есть подготовка черновика (`contour=sidegig`).
- DevAI: отдельный промпт `config/sidegigs/scoring/…`; при `provider chain exhausted` — heuristic fallback по фактам объявления.

Словари HH (`GET /dictionaries`): `vacancy_search_employment_form` PROJECT=«Подработка», PART=«Частичная»; `work_format` REMOTE. `SIDE_JOB` в поиске нет.

## Созданные / изменённые файлы

### Новые

- `config/sidegigs/profiles.json` (+ scoring profile/prompt)
- `src/Domain/SideGig/*`
- `src/Application/SideGig/*` (Fetch/List/Score/Prepare/Stores/URL/Salary/Hourly/Heuristic)
- `src/Infrastructure/SideGig/HhSideGigSource.php`
- `src/Infrastructure/Scoring/LocalDevAiSideGigScoring.php`
- `src/Presentation/View/SideGigsPageView.php`
- `docs/sidegigs.md`
- `tests/unit/SideGigModuleTest.php`
- `docs/sidegigs/T06.1/*` (этот отчёт, логи, выборки)

### Изменённые

- `src/Domain/Applicant/ApplicantPages.php` + Infrastructure: `readKeywordSerpPage`
- `src/Presentation/Cli/HhCli.php`, `bin/hh.php`
- `public/index.php` (page/busy sidegigs)
- topbar во всех `*PageView.php`
- `docs/README.md`, `.cursor/rules/project.mdc`
- canvas `architecture.canvas.tsx` шаг 16

## База данных

Новых таблиц нет. Используются существующие:

- Core Postgres vacancies (upsert)
- `js2_cache` keys: `sidegigs_offers`, `sidegigs_assessments`, `sidegigs_reply_drafts`

## Алгоритм оценки

1. Парсинг фактов оплаты (`SideGigSalaryFacts`) → optional `HourlyRateCalculator`.
2. DevAI JSON (competence/economics/pay_speed/… + recommendation APPLY|MAYBE|SKIP).
3. Пороги из `config/sidegigs/scoring/profile.json` (гипотеза v1).
4. Fallback heuristic при недоступности DevAI (явная пометка в assessment).

## Тесты

| Команда | Exit | Лог |
|--|--|--|
| `php -l` (ключевые файлы) | 0 | `docs/sidegigs/T06.1/logs/T06.1_php_lint_20261211T201221Z.*` |
| `php tests/unit/SideGigModuleTest.php` | 0 | `docs/sidegigs/T06.1/logs/T06.1_unit_20261211T201221Z_rerun.*` |
| `php tests/unit/CommercialPrimaryGuardTest.php` | 0 | `docs/sidegigs/T06.1/logs/T06.1_guard_20261211T201221Z.*` |

## Живой поиск

| Профиль | Exit | Найдено | Ingest | Reuse | Fail | Лог |
|--|--|--|--|--|--|--|
| `php_web` | 0 | 23 | 12 | 10 | 1 | `docs/sidegigs/T06.1/logs/T06.1_live_php_web_20261211T201421Z.*` |
| `pm_delivery` | 0 | 26 | 23 | 2 | 1 | `docs/sidegigs/T06.1/logs/T06.1_live_pm_delivery_20261211T201515Z.*` |
| score 20+27 | 0 | — | — | — | 0 | `docs/sidegigs/T06.1/logs/T06.1_live_score_heuristic_*`, `…_score_rest_*` |

Итого в store: **47** предложений, **47** оценок (после догона), из них **26** с keyword-релевантностью к профилям (PHP/PM/delivery/…); **7** уже были в `applied_by_vacancy` основного контура.

Выборки: `docs/sidegigs/T06.1/sample_scored.json`, `docs/sidegigs/T06.1/sample_relevant.json` (≥10 релевантных).

## Изоляция T02.9

| Проверка | Результат |
|--|--|
| Основной `score_vacancy.txt` / LocalDevAiScoring | не менялись |
| Core assessments `job-search-2-devai` | sidegig не пишет |
| Suitable schedule / FetchSuitable | не вызываются |
| Apply send из модуля | disabled |
| Совпадение HH id | общий Core vacancy; UI «уже откликались» |

## Ограничения

- DevAI на контрольном прогоне был недоступен → heuristic; LLM-оценка включится при живом DevAI без смены API.
- SERP HH по text+фильтрам шумный (контент-менеджеры в php_web) — профили правятся в JSON.
- Без FL.ru / Workspace; без schedule-тика sidegigs; без auto-apply.

## Запуск / откат

```bash
php bin/hh.php sidegigs-search [profileId]
php bin/hh.php sidegigs-score [limit]
# UI: http://127.0.0.1:8888/?page=sidegigs
```

Откат: удалить/не использовать `/?page=sidegigs` и CLI; ключи `sidegigs_*` в `js2_cache` можно очистить; тела вакансий в Core остаются (общие HH id, без вреда suitable).
