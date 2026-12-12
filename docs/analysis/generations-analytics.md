# Аналитика трёх поколений: job_search → job_search_ref → job_search_2

Сводка по состоянию на **09.12.2026** (Europe/Moscow).  
Источники: SQLite `job_search/data/job_search.db`, Core Postgres (`job_search_ref`), FileCache/schedule/TG `job_search_2`, git.  
Цель — не «всё подряд», а **что дала каждая эпоха** и где сейчас узкие места.

## 1. Одна линия продукта, три архитектуры

| | **job_search** | **job_search_ref** | **job_search_2** |
|--|--|--|--|
| Роль | Ручной трекер + посты в TG-канал | Local-first платформа (Core/Web/scoring) | Операторский контур HH на Core |
| Стек | Python CLI (~187 `.py`) | Python monorepo (~1861 `.py`) + Docker | PHP Onion (~201) + TS/Vite (23) |
| Данные | SQLite | Postgres Core (+ UI sync-таблицы) | FileCache + **тот же** Core |
| Активность git | 6 коммитов (июн–июл) | 354 коммита (авг–сен) | 12 коммитов в git (ноя); прод с Nov |
| Размер дерева | ~9.2 ГБ (много архивов/экспорта) | ~1.3 ГБ | ~228 МБ |
| Сейчас | Архив / справочник | **Инфра жива** (postgres, core, scoring, web) | **Основной ежедневный контур** |

Смысл эволюции: от «записать и запостить» → «платформа найма» → «автоматизировать норму 10 откликов/резюме/день на HH».

## 2. Воронка и объёмы (сквозные цифры Core)

Core общий для ref и `_2`. Разделение эпох — по `assessments.source`.

| Сущность (Core) | N | Комментарий |
|--|--:|--|
| vacancies | 11 756 | first_seen 20.08 → 09.12.2026; archived 2 729 |
| search_run_items | 299 277 | SERP-события (огромный хвост) |
| search_runs | 2 110 | |
| assessments | 7 566 | scoring всех эпох |
| ui_applied_events | 1 630 | карта откликов UI `_2` |
| applications (Core) | 686 | в основном эпоха ref (до 08.11) |
| hh_chats | 823 | живой синк `_2` |
| cover_letters | 121 | |
| ui_rejection_events | 243 | |
| offers / hiring_processes | 0 / 0 | до офферов в Core не доросли |

### Вердикты scoring по эпохам

| Эпоха | APPLY | MAYBE | SKIP | Σ | % apply+maybe |
|--|--:|--|--:|--:|--:|
| **job_search_ref** (`job-search-scoring` + legacy) | 8 | 547 | 547 | 1 102 | **50%** |
| **job_search_2** (devai + manual) | 550 | 1 355 | 4 559 | 6 464 | **29%** |

Интерпретация: `_2` режет жёстче (DevAI + policy SKIP) — в шортлист попадает меньше, но отклики идут пачками через Playwright/TG.

Источники assessments по времени:

| source | период | N |
|--|--|--:|
| legacy_job_search_scoring | 02.07–28.07 | 19 |
| job-search-scoring | 31.08–09.11 | 1 083 |
| job_search_2_manual | 09.11–26.11 | 390 |
| job-search-2-devai | 09.11–09.12 | **6 074** |

## 3. Эпоха 1 — job_search (ручной трекер)

Период данных: вакансии **30.04–30.07.2026**, отклики **08.06–02.07**.

| Метрика | Значение |
|--|--:|
| Вакансии в SQLite | 511 |
| Отклики | 407 (362 в июне, 45 в июле) |
| Компании | 1 366 |
| Дневные метрики | 81 день (29.08.2025–23.07.2026) |
| Σ views_new / applications / invitations | 560 / 408 / 93 |
| Посты в канал (content_logs) | 28 черновиков, 20 опубликовано |

Статусы вакансий (ручная доска):

| status | N |
|--|--:|
| viewed | 208 |
| applied | 150 |
| reject | 110 |
| interview | **30** |
| прочее | 13 |

**Вывод:** сильный **ручной** контур учёта и контента; собесы уже были (30). Автоматизации HH почти нет — потолок масштаба = дисциплина человека.

## 4. Эпоха 2 — job_search_ref (платформа)

Период scoring в Core: **конец авг → 09.11.2026**.  
Core applications: **686** (20.08–08.11).

| Метрика | Значение |
|--|--|
| Модель | find→score→decide→act→… (PROJECT_GOAL COMPLETE) |
| Scoring | отдельный сервис/worker (`job-search-scoring`) |
| Web | docker `job_search_ref-web` (:18080) |
| Инфра сейчас | postgres, core, scoring, rabbit, hh-egress — **Up** |

Оценка: ref создал **канон данных** (vacancies/assessments/applications), без которого `_2` не взлетел бы. Как ежедневный HH-оператор ref уступил `_2` по скорости отклика и TG-циклу.

## 5. Эпоха 3 — job_search_2 (операторский контур)

Период: **с 09.11.2026** (первый DevAI score) → сейчас.  
Schedule-демон: с **10.11** (~35 650 строк лога).

### Автоматика schedule

| Задача | ok | fail |
|--|--:|--:|
| apply_offer | 19 538 | 4 |
| chats | 3 579 | 52 |
| resume_views | 3 570 | 50 |
| vacancies | 695 | 16 |

### Suitable / ingest (кеш `suitable_run_stats`, 400 runs)

| День | runs | ingested | scored |
|--|--:|--:|--:|
| 25.11 | 97 | 130 | 130 |
| 26.11 | 67 | **0** | 0 |
| 07.12 | 75 | 528 | 528 |
| 08.12 | 129 | 165 | 165 |
| 09.12 | 32 | 5 | 5 |
| **Σ** | 400 | **828** | **828** |

**Простой 26.11–06.12:** bot-wall + пауза `vacancies` (~11 дней без притока) → «Смотрим»=0. Восстановление 07.12 дало скачок ingest/score.

### Owner assign (FileCache)

| source | N |
|--|--:|
| first | 5 481 |
| score | 2 148 |
| rules | 1 300 |
| devai | 34 |
| **Σ** | **8 963** |

### Отклики UI (`ui_applied_events` = 1 630)

Пик **09.11: 990** — похоже на импорт/бэкофилл, не дневную норму.  
Рабочие дни пачками: 14–27.11 по 14–85/день; после паузы почти ноль до ручного восстановления.

TG apply-offer (jsonl): **79** офферов → **15** go / **5** чисел / **5** no → **19** отчётов «Отклики:…».

### Качество отбора (из `docs/analysis/rejections_report.md`, срез 12.11)

- Отказов среди сопоставленных откликов ≈ **53%**; собес ≈ **3.7%**.
- Лучше по отказам: резюме PM (~37%); хуже Head of IT (~75%, роль снята).
- Много отказов без просмотра резюме (верхняя оценка автофильтра).

## 6. Сравнение «что умели → что умеем»

| Способность | v1 | ref | _2 |
|--|--|--|--|
| Учёт вакансий/откликов | ✅ SQLite | ✅ Core | ✅ Core + UI |
| Публичный TG-канал прогресса | ✅ | — | — |
| Авто-скачка suitable | — | частично | ✅ schedule |
| DevAI scoring + owner | — | scoring-сервис | ✅ inline DevAI |
| Playwright apply / письмо / анкета / капча | — | ограничено | ✅ |
| TG go / пачка / no | — | — | ✅ |
| Чаты + отказы + leave | — | — | ✅ |
| Норма 10/резюме/день | идея | метрики | продуктовый KPI UI |
| Hiring / offers в данных | гипотезы | таблицы пусты | таблицы пусты |

## 7. Главные выводы

1. **Объём scoring сместился в `_2`:** 6.5k DevAI-оценок vs 1.1k у ref; политика стала строже (% шортлиста 29% vs 50%).
2. **Отклики масштабировались пачками** (TG/Playwright), но **воронка до собеса всё ещё узкая** (~3–4% в отчёте отказов) — узкое место уже не «скачать», а «кого звать».
3. **Самый дорогой простой:** 11 дней без vacancies (bot-wall) обнулили «Смотрим» и офферы; восстановление 07.12 сразу вернуло сотни ingest.
4. **ref остаётся фундаментом** (Postgres/Core/scoring docker); `_2` — пульт. Выключать ref нельзя, пока Core там.
5. **v1** дал привычку метрик и 30 interview вручную — полезный baseline «что реально достижимо руками».
6. **Hiring/offers в Core = 0** — следующий смысловой слой продукта ещё не наполнен данными.

## 8. Что мониторить дальше (короткий набор)

| Сигнал | Где | Красный флаг |
|--|--|--|
| ingested/day по suitable runs | `suitable_run_stats` / Grafana | 0 несколько слотов подряд |
| assessments/day | Core | обрыв после DevAI timeout / chain exhausted |
| ui_applied_events/day | Core / Grafana | < нормы 10×резюме при Смотрим≥5 |
| apply_offer: go vs timeout/no | TG + schedule.log | только timeout/no при живом Смотрим |
| vacancies enabled | `config/schedule.json` | снова `enabled:false` без явной паузы |

---

Связанные материалы: [rejections_report.md](rejections_report.md), [statistics.md](../statistics.md), [scoring-devai.md](../scoring-devai.md), [schedule.md](../schedule.md).
