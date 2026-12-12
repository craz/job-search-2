#!/usr/bin/env bash
# Установить/обновить user-systemd юниты job_search_2 и включить автозапуск.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
UNIT_DIR="${XDG_CONFIG_HOME:-$HOME/.config}/systemd/user"
SRC="$ROOT/deploy/systemd"

mkdir -p "$UNIT_DIR"
for f in job-search-2.target job-search-2-ui.service job-search-2-schedule.service job-search-2-grafana-sync.service; do
  install -m 644 "$SRC/$f" "$UNIT_DIR/$f"
done

systemctl --user daemon-reload
systemctl --user enable --now job-search-2.target

echo "OK: job-search-2.target enabled"
systemctl --user --no-pager --full status job-search-2.target job-search-2-ui.service job-search-2-schedule.service job-search-2-grafana-sync.service || true
