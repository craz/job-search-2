# Подработки (sidegigs)

**Зачем:** отдельный контур поиска оплачиваемых задач / проектной и частичной занятости.  
**Что делает:** keyword-SERP HH (`employment_form=PROJECT|PART`, `work_format=REMOTE`) → Core ingest upsert → overlay `sidegigs_offers` → DevAI-оценка в `sidegigs_assessments` (не Core assessments).  
**Где код:** `Application/SideGig/*`, `Infrastructure/SideGig/HhSideGigSource`, `LocalDevAiSideGigScoring`, UI `/?page=sidegigs`, CLI `hh.php sidegigs-search|sidegigs-score`.

**Расписание:** отдельной задачи нет — поиск + оценка pending вшиты в job `vacancies` / `vacancies-full` (после suitable SERP). Ручной CLI/UI «Искать» / «Оценить» остаются.

## Границы

| Не трогаем | Делаем отдельно |
|--|--|
| `score_vacancy.txt`, Core `assessments` | `config/sidegigs/profiles.json`, `sidegigs_assessments` |
| Авто-apply / apply-offer | Черновик через DevAI (`GenerateSideGigReply`); **send до D7 (17.12.2026) выключен** |

Контур маркируется `contour=sidegig`. Совпадение с основной вакансией — тот же HH `external_id` / Core upsert; UI показывает «уже откликались» через `AppliedByVacancyStore`.

## Профили

Редактируются в `config/sidegigs/profiles.json` без смены кода. Дефолт: PROJECT+PART, REMOTE, `order_by=publication_time`.

## Запуск

```bash
php bin/hh.php sidegigs-search pm_delivery
php bin/hh.php sidegigs-search          # все профили
php bin/hh.php sidegigs-score 20
php bin/hh.php sidegigs-prepare 50      # черновики APPLY/MAYBE без письма
```

«Оценить» / `sidegigs-score` берёт **без DevAI**: нет записи или только heuristic fallback. Уже прошедшие DevAI не трогает (пока без `force`). Вкладка «Без оценки» — то же множество.

«Черновики писем» / `sidegigs-prepare` — DevAI-текст для **APPLY/MAYBE** без `reply_draft` (SKIP не трогает). По одной карточке — «Подготовить отклик».

UI: [http://127.0.0.1:8888/?page=sidegigs](http://127.0.0.1:8888/?page=sidegigs).

## Расширение источников

Порт `Domain/SideGig/SideGigSource`. Сейчас только `HhSideGigSource`. FL.ru / Workspace — отдельные адаптеры без смены List/Score use cases.

## Отчёт T06.1

Артефакты приёмки: каталог [`docs/sidegigs/T06.1/`](sidegigs/T06.1/REPORT.md).
