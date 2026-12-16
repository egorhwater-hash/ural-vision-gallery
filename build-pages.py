#!/usr/bin/env python3
"""Сборка статической версии сайта для GitHub Pages (запускать из корня репозитория).

Запускать при работающем локальном PHP-сервере:
    python3 build-pages.py
Данные берутся из API (SQLite) и замораживаются в docs/static-data.js.
Публичные разделы работают без сервера; вход и админка отключены.
"""
from __future__ import annotations

import json
import shutil
import sys
import urllib.parse
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parent
SITE = ROOT / "uvg"
DOCS = ROOT / "docs"
BASE = "http://127.0.0.1:8000/api/"


def get(path: str):
    with urllib.request.urlopen(BASE + path, timeout=15) as r:
        return json.loads(r.read().decode("utf-8"))


def main() -> int:
    try:
        me = get("auth.php?action=me")
        prices = get("tickets.php?action=prices")
        ex_list = get("exhibitions.php?action=list")
    except Exception as e:  # noqa: BLE001
        print("Не удалось получить данные с http://127.0.0.1:8000:", e)
        return 1

    data = {
        "me": {"ok": True, "role": "guest", "admin": None, "user": None, "csrf": ""},
        "prices": prices,
        "list": ex_list,
        "exhibitions": {},
        "reviews": {},
    }
    for item in ex_list.get("items", []):
        slug = item["slug"]
        data["exhibitions"][slug] = get(
            "exhibitions.php?action=get&slug=" + urllib.parse.quote(slug)
        )
        data["reviews"][slug] = get(
            "reviews.php?action=list&slug=" + urllib.parse.quote(slug)
        )

    if DOCS.exists():
        shutil.rmtree(DOCS)
    DOCS.mkdir(parents=True)

    for name in ("assets", "images"):
        shutil.copytree(SITE / name, DOCS / name)

    (DOCS / "static-data.js").write_text(
        "window.__STATIC_DATA__ = " + json.dumps(data, ensure_ascii=False) + ";\n",
        encoding="utf-8",
    )
    shutil.copyfile(SITE / "static-api.js", DOCS / "static-api.js")
    (DOCS / ".nojekyll").write_text("", encoding="utf-8")

    html = (SITE / "index.html").read_text(encoding="utf-8")
    html = html.replace(
        '<link rel="stylesheet" href="assets/site.css">',
        '<link rel="stylesheet" href="assets/site.css">\n'
        "<style>.demo-note{background:#171513;color:#fff;padding:8px 16px;"
        "font:14px/1.4 'Golos Text',Arial,sans-serif;text-align:center}"
        ".demo-note a{color:#fff;text-decoration:underline}</style>",
        1,
    )
    html = html.replace(
        "</header>",
        "</header>\n"
        '<div class="demo-note">Демонстрационная версия на GitHub Pages: '
        "публичные разделы. Вход, отзывы и админ-панель работают в локальной "
        "PHP-версии.</div>",
        1,
    )
    html = html.replace(
        "<script>",
        '<script src="static-data.js"></script>\n<script src="static-api.js"></script>\n<script>',
        1,
    )
    (DOCS / "index.html").write_text(html, encoding="utf-8")

    print("Готово:", DOCS)
    print("Выставок в снимке:", len(data["exhibitions"]))
    return 0


if __name__ == "__main__":
    sys.exit(main())
