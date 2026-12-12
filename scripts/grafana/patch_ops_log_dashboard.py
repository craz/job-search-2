#!/usr/bin/env python3
"""Добавить row «Живой лог» внизу дашборда job-search-2."""

from __future__ import annotations

import json
import sys
import urllib.request
import base64

GRAFANA = "http://127.0.0.1:3000"
AUTH = ("admin", "admin")
DASH_UID = "job-search-2"
DS = {"type": "grafana-postgresql-datasource", "uid": "bg49606iro7pcd"}

ROW_ID = 400
TABLE_ID = 401

OPS_SQL = """
SELECT
  ts AS "время",
  CASE source
    WHEN 'schedule' THEN 'расписание'
    WHEN 'busy' THEN 'процесс'
    WHEN 'apply' THEN 'отклик'
    WHEN 'apply_offer' THEN 'оффер TG'
    WHEN 'captcha' THEN 'капча'
    WHEN 'screening' THEN 'анкета'
    WHEN 'letter' THEN 'письмо'
    WHEN 'systemd' THEN 'сервис'
    ELSE source
  END AS "откуда",
  CASE level
    WHEN 'error' THEN 'ошибка'
    WHEN 'warn' THEN 'внимание'
    ELSE 'инфо'
  END AS "уровень",
  line AS "что происходит"
FROM ui_ops_log
ORDER BY ts DESC, id DESC
LIMIT 200
"""


def api(method: str, path: str, body: dict | None = None) -> dict:
    data = None if body is None else json.dumps(body).encode()
    req = urllib.request.Request(
        GRAFANA + path,
        data=data,
        method=method,
        headers={"Content-Type": "application/json", "Accept": "application/json"},
    )
    token = base64.b64encode(f"{AUTH[0]}:{AUTH[1]}".encode()).decode()
    req.add_header("Authorization", f"Basic {token}")
    with urllib.request.urlopen(req, timeout=30) as resp:
        return json.loads(resp.read().decode())


def main() -> int:
    wrap = api("GET", f"/api/dashboards/uid/{DASH_UID}")
    dash = wrap["dashboard"]
    panels = dash.get("panels") or []
    max_y = 0
    for p in panels:
        g = p.get("gridPos") or {}
        max_y = max(max_y, int(g.get("y") or 0) + int(g.get("h") or 0))

    panels = [p for p in panels if p.get("id") not in (ROW_ID, TABLE_ID)]
    y = max_y
    row = {
        "id": ROW_ID,
        "type": "row",
        "title": "Живой лог",
        "gridPos": {"h": 1, "w": 24, "x": 0, "y": y},
        "collapsed": False,
        "panels": [],
    }
    table = {
        "id": TABLE_ID,
        "type": "table",
        "title": "Что сейчас происходит (schedule / busy / systemd, ~2 с)",
        "description": "Хвост schedule.log + смены job_status + active/failed user-systemd. Источник: ui_ops_log ← sync_live_jobs.py",
        "gridPos": {"h": 14, "w": 24, "x": 0, "y": y + 1},
        "datasource": DS,
        "targets": [
            {
                "datasource": DS,
                "editorMode": "code",
                "format": "table",
                "rawQuery": True,
                "rawSql": OPS_SQL.strip(),
                "refId": "A",
            }
        ],
        "fieldConfig": {
            "defaults": {
                "custom": {
                    "align": "auto",
                    "cellOptions": {"type": "auto"},
                    "filterable": True,
                    "inspect": False,
                },
            },
            "overrides": [
                {
                    "matcher": {"id": "byName", "options": "уровень"},
                    "properties": [
                        {
                            "id": "mappings",
                            "value": [
                                {
                                    "type": "value",
                                    "options": {
                                        "ошибка": {
                                            "color": "red",
                                            "index": 0,
                                            "text": "ошибка",
                                        },
                                        "внимание": {
                                            "color": "orange",
                                            "index": 1,
                                            "text": "внимание",
                                        },
                                        "инфо": {
                                            "color": "green",
                                            "index": 2,
                                            "text": "инфо",
                                        },
                                    },
                                }
                            ],
                        },
                        {
                            "id": "custom.cellOptions",
                            "value": {"type": "color-text"},
                        },
                    ],
                },
                {
                    "matcher": {"id": "byName", "options": "время"},
                    "properties": [
                        {"id": "unit", "value": "dateTimeAsIso"},
                        {"id": "custom.width", "value": 190},
                    ],
                },
                {
                    "matcher": {"id": "byName", "options": "откуда"},
                    "properties": [{"id": "custom.width", "value": 110}],
                },
                {
                    "matcher": {"id": "byName", "options": "уровень"},
                    "properties": [{"id": "custom.width", "value": 100}],
                },
            ],
        },
        "options": {
            "cellHeight": "sm",
            "footer": {"show": False, "reducer": ["sum"], "countRows": False, "fields": ""},
            "showHeader": True,
            "sortBy": [{"displayName": "время", "desc": True}],
        },
    }
    panels.extend([row, table])
    dash["panels"] = panels
    if not dash.get("refresh"):
        dash["refresh"] = "5s"

    api(
        "POST",
        "/api/dashboards/db",
        {
            "dashboard": dash,
            "folderUid": wrap.get("meta", {}).get("folderUid") or None,
            "message": "add ops live log row",
            "overwrite": True,
        },
    )
    print(f"ok: row {ROW_ID} + table {TABLE_ID} at y={y}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
