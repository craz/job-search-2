# Чаты HH (шаг 1)

**Зачем:** видеть переписки с работодателями у себя, не только на hh.ru.  
**Что делает сейчас:** скачивает **карточки списка** (вакансия, компания, статус, время, unread) в **Core Postgres**; после списка — точечно `chat_data` для кандидатов → накопительные входящие события + Telegram (T02.9.3).  
**Где код:** `ApplicantPages::listChats` / `fetchChatData`, `SyncChatList` / `ProcessChatInboundEvents`, `ListChats`, `CoreChatStore`, Core `hh_chats` + `/api/v1/hh-chats`, `ChatsPageView`, `hh.php chats`.

## Поток

1. Шапка справа → **Чат** → `/?page=chats`.
2. **Скачать с HH** → `busy=chats` → `php bin/hh.php chats` (Playwright + chatik API, пагинация `nextFrom`/`from`).
3. Авто: `php bin/hh.php schedule` (демон) читает `config/schedule.json` — задача `chats` каждые **10 мин**. Лог: `data/cache/schedule.log`. Стоп: `schedule-stop`. Один тик (cron): `schedule-once`.
4. `PUT /api/v1/hh-chats` → таблица `hh_chats` в Postgres контейнера Core. Полную историю в Core v1 не пишем.
5. **Входящие события (T02.9.3 / .3.2):** `GET chatik /chat_data` → primary `data/chat_inbound_raw.jsonl` (`kind=message|chat_fetch`, до classify) → `chat_inbound_events` + TG journal `data/chat_inbound_tg.jsonl` → DM по `config/chat_inbound_notify.json`. Ошибки inbound не роняют sync. Статичный `DISCARD`/`INTERVIEW` — **один** digests на отпечаток карточки (`chat_inbound_fetched_fp`), иначе очередь `chat_data` не схлопывалась. Исследование: `T02.9_resume_experiment/T02.9.3/HH_CHAT_RESEARCH.md`.
6. **Покинуть все отказы (N)** → `busy=leave_rejections` → `hh.php leave-rejections` → архив + chatik `/leave` + пересинк.
7. **Покинуть старше месяца (N)** → `busy=leave_old` → `hh.php leave-old` → `ChatHistoryArchive` + chatik `/leave` + пересинк. В UI остаются с бейджем «архив».

## Поля карточки

`chat_id`, `url`, `vacancy_title`, `company_name`, `status_label`, `list_position` (порядок как в chatik/HH), `last_message_at` (время в карточке HH), `last_activity_at`, `last_message_preview`, `unread_count`, `synced_at`.

Шаблон HH «уже закрыли эту позицию» в preview → отказ (`DISCARD`) + бейдж **Закрыта** (`ChatSummary::isVacancyClosed`), в компании/журнал отказов тоже.

Список в UI сортируется по `list_position`, не по `last_activity_at` (у HH свой порядок).

Даты в UI — через `RuDate` (`dd.mm.YYYY HH:mm:ss`, МСК).

## Резюме отклика (без Core applications)

Связка `vacancy_external_id → resume` живёт в локальном FileCache `applied_by_vacancy` (`AppliedByVacancyStore`), **не** в Core `applications` / `hh_chats`.

| Источник | Когда |
|--|--|
| Playwright `apply` | после успешного / already_applied — известный `resumeId` |
| chatik sync | `item.resources.RESUME` + `resources.resumeHashById` / `resumes[].title` |

В карточке чата UI: `резюме: …` (из карты по `vacancy_external_id`). Resume в Core PUT не пишем (миграции `hh_chats` нет в этом шаге).

## Журнал отказов

Шапка → **Отказы** → `/?page=rejections`: журнал `DISCARD` / «Отказ» = live `hh_chats` ∪ локальный архив `chat_rejections` (`ChatRejectionArchive`).  
Архив пишется при синке чатов и **до** leave — иначе `replaceAll` после «Покинуть» стирает DISCARD из Core, и компании теряют пометки.  
Действие «покинуть» — на странице **Чат**. Код: `ListRejections`, `LeaveRejectionChats`, `ChatRejectionArchive`.

Не путать с:
- **Компании → Отказы** — агрегат по работодателю;
- **Вакансии → Отказы** — suitable-вакансии компаний с отказом;
- **Исключения** — ручной список (Сбер и т.п.).

## Связанные docs

- [Скачивание вакансий](vacancies-fetch.md)
- [Browser-сессия](browser-session.md)
- [HTML UI и кеш](html-ui-cache.md)
- [Компании](companies.md)
