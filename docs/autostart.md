# Автозапуск после перезагрузки

**Зачем:** после reboot сами поднимаются UI, schedule и grafana-sync (без ручного `nohup`).  
**Как:** user-systemd target `job-search-2` (Linger уже включён у пользователя).  
**Где юниты:** [`deploy/systemd/`](../deploy/systemd/) → `~/.config/systemd/user/`.

## Что стартует

| Юнит | Процесс |
|--|--|
| `job-search-2-ui.service` | `npm run ui` → http://127.0.0.1:8888/ |
| `job-search-2-schedule.service` | `php bin/hh.php schedule` (chats / vacancies / apply-offer) |
| `job-search-2-grafana-sync.service` | `scripts/grafana/sync_live_jobs.py --loop` |
| `job-search-2.target` | тянет три сервиса выше |

Зависимость: после `job-search.service` (Compose Core из `job_search_ref`) и монтирования `/data`. DevAI router — отдельно (`devai-router.service`).

## Установка / обновление юнитов

```bash
bash deploy/systemd/install-user.sh
```

Или вручную: скопировать `*.service` / `*.target` в `~/.config/systemd/user/`, затем:

```bash
systemctl --user daemon-reload
systemctl --user enable --now job-search-2.target
```

Проверка Linger (нужен для старта без графического логина):

```bash
loginctl show-user "$USER" -p Linger   # Linger=yes
# иначе: loginctl enable-linger "$USER"
```

## Команды

```bash
systemctl --user status job-search-2.target
systemctl --user restart job-search-2-ui.service
systemctl --user restart job-search-2-schedule.service
journalctl --user -u job-search-2-ui -u job-search-2-schedule -u job-search-2-grafana-sync -f
```

Стоп всего стека job_search_2:

```bash
systemctl --user stop job-search-2.target
```

Не запускай параллельно ручной `nohup npm run ui` / `hh.php schedule` — займут порты и pid.
