# job_search_2 — документация

PHP-приложение для работы с аккаунтом HeadHunter: OAuth `/me`, browser-сессия (Playwright), HTML UI с кешем и текстами резюме.

Стек: **PHP 8.5 · MVC + Onion · playwright-php · TypeScript + Vite**. Секреты только в `.env`.

Правила отбора (SKIP/OK) — [scoring-policy.md](scoring-policy.md) + [project.mdc](../.cursor/rules/project.mdc). Оценка: [scoring-devai.md](scoring-devai.md) (промпты в `config/scoring/`, без Python scoring).

## Быстрый старт

1. Скопировать `.env.example` → `.env`, заполнить токен / UA / прокси.  
2. `composer install` && `npm install`.  
3. `npm run hh:browser:login` — сохранить cookies.  
4. `npm run ui` → открыть [http://127.0.0.1:8888/](http://127.0.0.1:8888/) (не `localhost`).

## Как читать

Сначала этот файл (оглавление). Дальше — **один** тематический doc по нужной зоне. Детали не дублируем: правда в тематическом файле, здесь только указатель.

## Оглавление

| Документ | О чём |
|--|--|
| [Архитектура MVC + Onion](architecture-mvc.md) | Presentation / Application / Domain / Infrastructure, Canvas |
| [HH API](hh-api.md) | OAuth, `GET /me`, прокси, коды выхода CLI |
| [Browser-сессия](browser-session.md) | Login, storageState, город, список резюме |
| [Текст резюме](resume-text.md) | Скачивание TXT через UI-конвертер, кеш, модалка |
| [PDF резюме](resume-pdf.md) | Журнал PDF-версий в Core Postgres (BYTEA), кнопка у «Вакансий» |
| [Postgres cache](postgres-cache.md) | Операционный кеш `js2_cache` / blobs вместо `data/cache/*.json` |
| [HTML UI и кеш](html-ui-cache.md) | Экран, PostgresCache, busy/jobs, однопоточный `php -S` |
| [Вакансии → Core](vacancies-fetch.md) | новые suitable → Core → DevAI; дедуп owner; `busy=apply`; перекачка bot-wall `/?page=rehydrate` |
| [Подработки](sidegigs.md) | отдельный контур PROJECT/PART+REMOTE; оценка в js2_cache; send до D7 выключен |
| [Оценка DevAI](scoring-devai.md) | Промпты/правила в репо → DevAI → Core assessments |
| [Политика отбора](scoring-policy.md) | Канон SKIP/OK для агента и промпта |
| [Чаты HH](chats.md) | Шаг 1: список чатов → Core `hh_chats`; журнал отказов `/?page=rejections` |
| [Планировщик](schedule.md) | Авто-задачи: nohup sync + JobBusy flock; apply-offer TG |
| [Автозапуск](autostart.md) | systemd user: UI + schedule + grafana-sync после reboot |
| [Компании](companies.md) | Справочник работодателей из suitable + отказы; исключения (`/?page=exclusions`) |
| [Просмотры резюме](resume-views.md) | History HH → PostgresCache → бейдж/фильтр на вакансиях |
| [Журнал ошибок](errors.md) | Сбои apply* → `js2_cache.app_errors` → `/?page=errors` |
| [Статистика](statistics.md) | Grafana row «Статистика» (suitable / apply / skip) · `/?page=statistics` → редирект |
| [Анкеты HH](screening-forms.md) | Screening: common/learned → DevAI draft → TG ok |
| [Сопроводительные](cover-letters.md) | DevAI черновик → Core → TG ok/правка/skip → apply |
| [Telegram DM](telegram-dm.md) | flock letter/captcha/screening + оффер go/no на «Смотрим» |
| [Капча HH](captcha.md) | 2captcha ImageToText → TG fallback |
| [Frontend (Vite)](frontend-vite.md) | TS OOP, `npm run ui`, live-reload, HMR |
| [Анализ: 3 поколения](analysis/generations-analytics.md) | job_search → ref → `_2`: воронки, объёмы, выводы |
| [Анализ: отказы](analysis/rejections_report.md) | Воронка отклик→отказ/собес по резюме |
| T01 analytics export | Каталог `T01_analytics_export/` + архивы `T01_reports.zip` / `T01_full_export.zip` (read-only выгрузка для независимого исследования) |
| T01.1 reconstruction | Каталог `T01.1_reconstructed/` + `T01.1_reconstructed.zip` — целостность связей, факты откликов, ternary outcomes |

Правила объёма docs и стиля кода: [`.cursor/rules/project.mdc`](../.cursor/rules/project.mdc).  
Схема слоёв: Cursor Canvas `architecture.canvas.tsx` (шаги 1–15).

Корневой [README.md](../README.md) только указывает сюда — не дублирует оглавление.
