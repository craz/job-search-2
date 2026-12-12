# Капча HH (авто + TG)

**Зачем:** HH показывает «Пройдите капчу» / «не робот» (текст с картинки) при **apply** и при **login**.  
**Что делает:** crop img → 2captcha/rucaptcha ImageToText → ввод; при fail — TG DM.  
**Где код:** `ServiceCaptchaSolver`, `CaptchaForm`, `TelegramCaptchaSolver`; wiring `HhCli::applicantPages`; login — `LoginSession` → `solveCaptchaIfPresent`.

## Поток

1. Detect **реальной** модалки (`CaptchaForm::pageHasCaptcha`: img/поле/«Пройдите капчу» — не красный текст на форме логина).
2. `element.screenshot` только `img` капчи. Полный viewport в TG **не** шлём.
3. `createTask` / `getTaskResult` (`ImageToTextTask`, `languagePool=rn`) — в ответе `cost`.
4. `CaptchaForm::typeAndSubmit` → если капча осталась — refresh + retry (до `HH_CAPTCHA_AUTO_ATTEMPTS`).
5. TG: «пройдена + стоимость + баланс» в ₽ (`cost` из getTaskResult + `getBalance`).
6. Если авто не сняло / нет ключа → `TelegramCaptchaSolver` (только crop в DM; без crop — abort).

## Конфиг

| Env | Роль |
|--|--|
| `TWOCAPTCHA_API_KEY` | ключ → `api.2captcha.com` |
| `RUCAPTCHA_API_KEY` | если нет 2captcha → `api.rucaptcha.com` |
| `HH_CAPTCHA_AUTO` | default on при ключе; `0` = off |
| `HH_CAPTCHA_AUTO_TIMEOUT_S` | ожидание ответа API (default 120) |
| `HH_CAPTCHA_AUTO_ATTEMPTS` | попыток auto (default 4) |
| `HH_CAPTCHA_TG` / `TELEGRAM_DM_*` | fallback |

## Bot-wall при скачивании

«Подтвердите, что вы не робот» на **странице вакансии** → id в `bot_wall_rehydrate`.  
Перекачка `hh.php rehydrate-bot-wall` / `/?page=rehydrate`: `clearBotWallIfPresent` (клик «не робот» → auto/TG) + retry detail.  
В `vacancies` — **одна** попытка снять wall за run (иначе весь SERP = failed). Schedule `vacancies` можно временно выключить, пока wall не снят.

## Связанное

- [Telegram DM](telegram-dm.md) — flock + журнал
- [Ошибки](errors.md)
- [Вакансии → Core](vacancies-fetch.md)
