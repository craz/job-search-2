# Telegram DM (капча / письмо / анкета)

**Зачем:** один chat на владельца; без сериализации letter и captcha из разных apply «спорят» за ответы.  
**Что делает:** flock на весь диалог send→wait; журнал исходящих/входящих в Core Postgres (+ JSONL fallback).  
**Где код:** `TelegramDmClient`, `TelegramDmGate`, `TelegramDmJournal`; Core `telegram_dm_events`; solvers letter/captcha/screening.

Капча сначала идёт в **2captcha** ([captcha.md](captcha.md)); TG — fallback и журнал auto-попыток (`kind=captcha`).

## Последовательность

В **одном** apply порядок уже жёсткий: screening → letter → submit → captcha.  
Гонка бывает между **процессами** (два apply / schedule + ручной): оба шлют в один DM.

`TelegramDmGate` (`data/locks/telegram_dm.lock`): пока один процесс ждёт ответ в TG, второй блокируется на lock (в журнале `lock_wait` → `lock_acquired` с `wait_ms`).

## Журнал

| Куда | Путь |
|--|--|
| Core Postgres | таблица `telegram_dm_events` · `POST/GET /api/v1/telegram-dm-events` |
| Fallback | `data/telegram_dm.jsonl` (если Core недоступен) |

| direction | смысл |
|--|--|
| `out` | сообщение/фото в TG |
| `in` | ответ владельца |
| `meta` | lock_wait / lock_acquired / wait_start / wait_timeout |

`kind`: `letter` | `captcha` | `screening` | `apply_offer` | …

## Оффер «Смотрим» (go / число / no)

Schedule `apply-offer` (~1 мин): в окне **10:00–23:00 МСК**, если сумма «Смотрим» (stillConsidering) по всем резюме **≥ 5** и нет snooze — DM «можем откликнуться на N». Ответ **10 мин**: `go`/`го` → все; число `1`…`50` (напр. `10`) → суммарная пачка по резюме; `no` / тишина → snooze **30 мин**. На go/число: `ApplyConsiderAllResumes` (+ `apply_limit` в `apply_offer_state`); если Playwright занят — `pending_go` и повтор на следующем тике (новый ответ не нужен, можно отменить `no`). После snooze, если порог не набран — одно сообщение «оффер не шлю, Смотрим=N». Тик: короткий `pollText`. `tg_offset` при оффере не сбрасывать в 0 (иначе старый `no`/`go` снова читается).

## Owner-команды в DM

Тот же тик `apply-offer` (~1 мин) читает команды (со `/` или без):

| Команда | Ответ |
|--|--|
| `help` / `/help` / `помощь` | список команд |
| `status` / `/status` / `статус` | HH job (busy/state/msg), apply-offer, «Смотрим» по резюме, last schedule tasks, хвост `schedule.log`, open apply-errors |

Меню кнопки «/» в поле ввода — Bot API `setMyCommands` (`EnsureTelegramBotCommands`, раз в сутки с apply-offer или вручную).

```bash
php bin/hh.php tg-set-commands
php bin/hh.php apply-offer
php bin/hh.php tg-log 50
```

Запись best-effort: сбой Core/файла не роняет apply (stderr `TG_DM_LOG … fail`).

## Связанное

- [Сопроводительные](cover-letters.md)
- [Анкеты](screening-forms.md)
- [Ошибки](errors.md)
