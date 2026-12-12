# HTML UI и кеш

**Зачем:** смотреть аккаунт / город / резюме без блокировки страницы на Playwright.  
**Что делает:** читает `PostgresCache` (`js2_cache`); долгие операции — фон + экран busy.  
**Где код:** `public/index.php`, `Infrastructure/Cache/*`, `Presentation/View/HtmlPageView`, `bin/hh.php` (`refresh` / `job-set-city` / `vacancies`), `assets/ts/busy/*`. См. [postgres-cache.md](postgres-cache.md).

## Запуск

```bash
npm run ui
# открыть http://127.0.0.1:8888/  (не localhost, не :8890)
```

Снаружи **`:8888`** — Node-прокси (`scripts/ui_dev_server.mjs`): `/build/*` и CSS с диска; HTML/API → **пул** `php -S` (`scripts/ui_php_pool.mjs`, по умолчанию 4 воркера на `:18789`…`:18792`, round-robin). Один `php -S` однопоточный — пул держит параллель (poll статуса / PDF / соседняя вкладка), пока одна вкладка тянет тяжёлую главную. `UI_PHP_WORKERS`, `UI_PHP_PORT`. PDF и `job=status` дополнительно идут через CLI-bypass в прокси.

JS — same-origin `/build` (см. [frontend-vite](frontend-vite.md)).

## Ключи кеша (`js2_cache`)

| Key | Содержимое |
|--|--|
| `account` | снимок `/me` |
| `city` | текущий город сессии |
| `resumes` | список резюме |
| `resume_texts` | тексты TXT |
| `ui_home_summary` | сводка главной (vacancies + daily_progress), TTL ~20 с |
| `job_status` | состояние фонового job (`JobBusy`) |

Вакансии хранятся в **Core/Postgres** (SearchRun `resume_suitable`), не в операционном кеше — см. [vacancies-fetch.md](vacancies-fetch.md).

## Busy / jobs

Долгое (refresh, set_city, vacancies, apply) **никогда** не выполняется внутри запроса отрисовки UI:

1. `/?busy=refresh` (или `set_city` / `vacancies` / `apply` / `apply_consider`) → PHP сразу стартует `php bin/hh.php …` в фоне → `renderBusy`.
2. Inline-таймер секунд + бандл `busy.js` поллит `/?job=status&format=json`.
3. По `done` — редирект на `/` с flash (`apply` → обратно на карточку вакансии).

JSON: `/?job=refresh|set_city|vacancies|apply|status&format=json` (см. `JobApi.ts`).

## Экран

- Шапка: бренд + город (модалка Москва/Самара).
- Аккаунт + кнопка «Обновить данные».
- Цель и прогресс: сегодня N/10 + пачки; снимок дня в Core `daily_metrics` (Postgres).
- Таблица: название+прогресс | вакансии | «До 10 смотрим» / «Оценить N» / «Смотреть N» → `/?page=vacancies&resume=` (розовый skip, зелёный рассматриваем).
- Правила UI (без дублей CTA, без чёрного экрана): `.cursor/rules/project.mdc`.

## Ловушка `php -S`

Один поток на `:18789`: пока PHP крутит Core/тяжёлую страницу, другие PHP-запросы ждут. Статику отдаёт прокси на `:8888`, не PHP. Playwright/долгие job — только в `bin/`, не в HTTP UI. Core: connect 3 с / total 15 с, чтобы не висеть вечно.

## Фоновые скрипты

| Скрипт | Когда |
|--|--|
| `php bin/hh.php refresh` | load / refresh: account → city → resumes → resume_texts |
| `php bin/hh.php job-set-city` | смена города + запись city в кеш |
| `php bin/hh.php vacancies` | 10 подходящих → Core + сразу DevAI |
| `php bin/hh.php apply` | отклик на HH через Playwright (`busy=apply`) |
| `php bin/hh.php apply-consider` | пакет «Смотрим» (`busy=apply_consider`) |

См. также [vacancies-fetch.md](vacancies-fetch.md).

Статус пишут в `job.status.json` (`state`, `step`, `ok`, `message`, `updated_at`).

## Связанные docs

- [Текст резюме](resume-text.md)
- [Frontend (Vite)](frontend-vite.md)
- [Browser-сессия](browser-session.md)
