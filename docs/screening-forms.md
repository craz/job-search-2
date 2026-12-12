# Анкеты работодателя (screening)

**Зачем:** на части вакансий HH уводит на `/applicant/vacancy_response` с вопросами (`task_*`). Без ответов отклик не уходит.

**Что делает:** при apply детектит анкету → заполняет типовые/learned ответы → неизвестные: DevAI-черновик по корпусу твоих прошлых ответов → в Telegram только **подтверждение** (`ok` / правки / `skip`) → submit. Fail-closed: без TG не выдумывает и не шлёт.

## Поток

1. Click «Откликнуться» → модалка или `vacancy_response`.
2. `ScreeningFormFiller`: `collectTasks` → memory → `CommonScreeningRules`.
3. Неизвестные → `GenerateScreeningAnswers` (корпус `screening_answers_learned` + prompt) → TG `askConfirmDraft` (`ok` / правки / `skip`).
4. Если DevAI недоступен — fallback: ручной `askAndFill` (как раньше).
5. Если ещё `letter_required` — [сопроводительные](cover-letters.md) (DevAI → Core → TG).
6. Submit / проверка кнопки как раньше.

## Где код

| Зона | Файл |
|--|--|
| Оркестратор | `Infrastructure/Applicant/ScreeningFormFiller.php` |
| DevAI draft | `Application/Screening/GenerateScreeningAnswers.php` + `config/screening/prompt.txt` |
| DOM fill | `HhScreeningForm.php` |
| Типовые правила | `CommonScreeningRules.php` + `config/screening/common_answers.json` |
| TG | `TelegramScreeningSolver.php` (`askConfirmDraft` / `askAndFill`) |
| Memory | `Application/Screening/ScreeningAnswerStore.php` → FileCache `screening_answers_learned` (сид из `resume/drafts` + `config/screening/learned_seed.json`) |
| Врезка | `ApplicantPages::applyToVacancy` при `questions_required` |

## Env

- `TELEGRAM_DM_BOT_TOKEN` / `TELEGRAM_DM_CHAT_ID` — как у капчи/писем.
- `HH_SCREENING_TG` — опционально; по умолчанию on, если есть DM-токены.
- `HH_SCREENING_TG_TIMEOUT_S` — default 900.
- `HH_SCREENING_DEVAI` — опционально; по умолчанию on (черновик через DevAI). `0` — сразу ручной TG.
- `DEVAI_MODEL` — как у писем/scoring (default `devai/auto`).

TG при черновике: `ok` / `skip` / правки `1: b` (частичные поверх draft). Ручной fallback: `1: a` / `2: текст` / `skip`.

## Источник ответов

- Типовые правила: `config/screening/common_answers.json` + `CommonScreeningRules`.
- Сид в репо: `config/screening/learned_seed.json`.
- Runtime memory: FileCache `screening_answers_learned` (+ сид из `resume/drafts/screening-answers-learned.json`).
- Корпус для DevAI: `ScreeningAnswerStore::corpus()` — уникальные Q&A, свежие сверху.
- Подтверждённые/правленные ответы из TG дописываются в FileCache (`source=devai_ok|devai_edit|tg`).
