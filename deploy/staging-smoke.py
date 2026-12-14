#!/usr/bin/python3
"""Check staged releases against an isolated local SQLite copy."""

import argparse
import base64
import hashlib
import json
import os
from pathlib import Path
import pwd
import shutil
import signal
import socket
import sqlite3
import subprocess
import tarfile
import tempfile
import time
import urllib.error
import urllib.request


STAGING = Path("/var/lib/portfolio-ci/staging")
LIVE = Path("/var/www/sobirjon-portfolio")
PHP = "/usr/bin/php8.4"

ROUTER = """<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/_portfolio' || str_starts_with($path, '/_portfolio/')) {
    http_response_code(404);
    return;
}
if (preg_match('~^/(?:(?:en|ru)/)?(?:projects|blog|news)(?:/|$)~', $path)
    || $path === '/sitemap.xml') {
    require __DIR__ . '/api/portfolio/bridge.php';
    return;
}
if (str_starts_with($path, '/api/') || $path === '/up') {
    require __DIR__ . '/api/public/index.php';
    return;
}
return false;
"""


def unpack(root, component, expected):
    source = STAGING / f"{component}-latest.tar.gz"
    archive_path = root / source.name
    with source.open("rb") as original, archive_path.open("wb") as copied:
        shutil.copyfileobj(original, copied)
    with archive_path.open("rb") as archive:
        actual = hashlib.file_digest(archive, "sha256").hexdigest()
    if actual != expected:
        raise RuntimeError(f"{component} checksum differs from the Actions receipt")
    with tarfile.open(archive_path, "r:gz") as archive:
        if any(not (member.isfile() or member.isdir()) for member in archive):
            raise RuntimeError("staging archive contains links or special files")
        archive.extractall(root, filter="data")
    print(f"OK {component} archive checksum", flush=True)


def copy_database(root, user):
    data = root / "data"
    data.mkdir(mode=0o700)
    database = data / "portfolio.sqlite"
    with sqlite3.connect(f"file:{LIVE / 'data/portfolio.sqlite'}?mode=ro", uri=True) as live:
        with sqlite3.connect(database) as copied:
            live.backup(copied)
            if copied.execute("PRAGMA quick_check").fetchone() != ("ok",):
                raise RuntimeError("SQLite integrity check failed")
    for path in (data, database):
        os.chown(path, user.pw_uid, user.pw_gid)
    database.chmod(0o600)
    print("OK isolated SQLite copy", flush=True)
    return database


def prepare(root, user):
    seed = root / "portfolio-frontend/v9"
    seed.mkdir(parents=True)
    (root / "seed").rename(seed / "seed")
    api = root / "api"
    for name in ("app/public", "framework/cache/data", "framework/sessions",
                 "framework/views", "logs", "portfolio"):
        (api / "storage" / name).mkdir(parents=True, exist_ok=True)
    storage = api / "storage"
    for folder, directories, _ in os.walk(storage):
        for path in [Path(folder), *(Path(folder) / name for name in directories)]:
            os.chown(path, user.pw_uid, user.pw_gid)
            path.chmod(0o750)
    cache = api / "bootstrap/cache"
    cache.mkdir(exist_ok=True)
    os.chown(cache, user.pw_uid, user.pw_gid)
    cache.chmod(0o750)
    (root / "router.php").write_text(ROUTER, encoding="utf-8")
    return api


def get(base, path, expected=200):
    req = urllib.request.Request(base + path, headers={"Accept": "application/json, text/html"})
    try:
        with urllib.request.urlopen(req, timeout=8) as response:
            if response.status != expected or response.geturl() != base + path:
                raise RuntimeError(f"Unexpected HTTP response at {path}")
            return response.read()
    except urllib.error.HTTPError as error:
        if error.code == expected and error.geturl() == base + path:
            return error.read()
        raise RuntimeError(f"HTTP {error.code} at {path}") from None


def verify(base, commit):
    marker = json.loads(get(base, f"/api/v1/portfolio/release?commit={commit}"))
    if marker.get("commit") != commit:
        raise RuntimeError("Incorrect backend release marker")
    for page in ("/", "/for-clients/", "/en/for-clients/", "/ru/for-hr/", "/en/resume/", "/admin/"):
        if b"<!doctype html" not in get(base, page).lower():
            raise RuntimeError(f"Missing HTML at {page}")
    sitemap = get(base, "/sitemap.xml").decode()
    for lang, prefix in (("uz", ""), ("en", "/en"), ("ru", "/ru")):
        content = json.loads(get(base, f"/api/v1/portfolio/content/{lang}"))
        if not all(key in content["roads"] for key in ("planner", "cycle")):
            raise RuntimeError(f"Incomplete journey content for {lang}")
        for row in content["collections"]["projects"]:
            route = f"{prefix}/projects/{row['id']}"
            if row["published"] is not True or f"<loc>https://sobirjonswe.com{route}</loc>" not in sitemap:
                raise RuntimeError(f"Project publication mismatch for {lang}")
            if b"data-server-publication" not in get(base, route):
                raise RuntimeError(f"Missing server-rendered project at {route}")
        get(base, f"{prefix}/projects/staging-smoke-unknown", 404)
        get(base, f"{prefix}/staging-smoke-unknown", 404)
    get(base, "/_portfolio/en/case.html", 404)
    for name in ("Sobirjon-Qurbonov-CV-uz.pdf", "Sobirjon-Qurbonov-CV.pdf",
                 "Sobirjon-Qurbonov-CV-ru.pdf"):
        if not get(base, f"/api/v1/portfolio/cv/{name}").startswith(b"%PDF"):
            raise RuntimeError(f"Invalid CV: {name}")
    session = json.loads(get(base, "/api/v1/portfolio/admin?action=session"))
    if session.get("mode") != "laravel" or session.get("auth") or session.get("setup"):
        raise RuntimeError("Admin session did not use the expected Laravel owner")
    for check in (f"backend {commit}", "6 HTML routes", "3 language APIs", "3 CV PDFs",
                  "dynamic projects, sitemap and 404s", "unauthenticated Laravel admin session"):
        print(f"OK {check}", flush=True)


def serve(root, api, database, user):
    with socket.socket() as probe:
        probe.bind(("127.0.0.1", 0))
        port = probe.getsockname()[1]
    base = f"http://127.0.0.1:{port}"
    env = {
        "PATH": "/usr/bin:/bin", "APP_ENV": "testing", "APP_DEBUG": "false",
        "APP_KEY": "base64:" + base64.b64encode(os.urandom(32)).decode(),
        "APP_URL": base, "DB_CONNECTION": "sqlite", "DB_DATABASE": str(database),
        "DB_URL": "", "MAIL_MAILER": "array", "QUEUE_CONNECTION": "sync",
        "CACHE_STORE": "array", "SESSION_DRIVER": "array",
        "PORTFOLIO_DATA": str(api / "storage/portfolio"),
        "PORTFOLIO_FRONTEND_ROOT": str(root / "site"),
    }
    commit = json.loads((api / "portfolio/release.json").read_text())["commit"]
    subprocess.run(
        [PHP, "artisan", "migrate", "--force", "--no-interaction"], cwd=api, env=env,
        user=user.pw_uid, group=user.pw_gid, extra_groups=[], check=True, timeout=30,
    )
    print("OK candidate migrations on isolated SQLite copy", flush=True)
    with (root / "server.log").open("wb") as log:
        server = subprocess.Popen(
            [PHP, "-S", f"127.0.0.1:{port}", "-t", str(root / "site"), str(root / "router.php")],
            cwd=api, env=env, user=user.pw_uid, group=user.pw_gid, extra_groups=[],
            stdout=log, stderr=log, start_new_session=True,
        )
        try:
            for attempt in range(30):
                if server.poll() is not None:
                    raise RuntimeError("Local staging PHP server failed to start")
                try:
                    get(base, "/")
                    break
                except urllib.error.URLError:
                    if attempt == 29:
                        raise
                    time.sleep(0.1)
            verify(base, commit)
        finally:
            if server.poll() is None:
                os.killpg(server.pid, signal.SIGTERM)
                server.wait(timeout=5)


def main():
    args = argparse.ArgumentParser()
    args.add_argument("frontend_sha256")
    args.add_argument("backend_sha256")
    values = args.parse_args()
    if os.geteuid() != 0:
        raise SystemExit("Run the staging smoke test from the VPS root session")
    # Shell launchers may use umask 077. The isolated www-data worker still
    # needs to read the router and seed tree. SQLite has its own 0700 directory.
    os.umask(0o022)
    user = pwd.getpwnam("www-data")
    with tempfile.TemporaryDirectory(prefix="portfolio-smoke-", dir="/var/tmp") as directory:
        root = Path(directory)
        root.chmod(0o711)
        unpack(root, "frontend", values.frontend_sha256)
        unpack(root, "backend", values.backend_sha256)
        database = copy_database(root, user)
        api = prepare(root, user)
        serve(root, api, database, user)
    print("STAGING_SMOKE_OK")


if __name__ == "__main__":
    main()
