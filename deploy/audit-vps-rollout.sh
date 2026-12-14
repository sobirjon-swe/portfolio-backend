#!/usr/bin/env bash
# Operator-assisted rollout of the reviewed portfolio audit release.
set -euo pipefail

B=/var/www/sobirjon-portfolio
APP=$B/api
DB=$B/data/portfolio.sqlite
R=/var/backups/portfolio-audit-e5efaeec
SHA=e5efaeec20281366fc6ca02ab865ccd1b3a07c2b
RAW=https://raw.githubusercontent.com/sobirjon-swe/portfolio-backend/$SHA
M=2026_12_14_000000_add_delivery_tracking_to_messages_table.php
PHP=/usr/bin/php8.4
A=/usr/local/libexec/portfolio-activate
test "$(id -u)" = 0
umask 022
install -d -m 0755 "$R" "$R/verified"
install -d -m 0700 "$R/backups"

fetch_verified() {
    local path=$1 hash=$2 out=$3
    curl -fSsL --proto '=https' --max-time 30 "$RAW/$path" -o "$out.download"
    printf '%s  %s\n' "$hash" "$out.download" | sha256sum -c -
    mv -T "$out.download" "$out"
}

verify_backend() {
    curl -fSs --max-time 12 https://sobirjonswe.com/api/v1/portfolio/release |
        python3 -c 'import json,sys; assert json.load(sys.stdin)["commit"] == sys.argv[1]' "$SHA"
}

case "${1:-}" in
schema)
    active=$(readlink -f "$APP")
    case "$active" in
      "$B"/.ci-releases/backend-755e3d92e2a9-*/api) ;;
      *) echo 'Unexpected active backend; stopped before migration.' >&2; exit 1 ;;
    esac
    fetch_verified "database/migrations/$M" bcb55f0d9081b121f8ec259847b31ce933a6b41ffaf7c5646fc02474134f57f2 "$R/verified/$M"
    fetch_verified deploy/portfolio-activate 7c2b91b366b1f7350987658ff76e7f79044a2af57e12b3e6e06992e5142798a5 "$R/verified/portfolio-activate"
    test -s "$DB"
    test -f "$A"
    active_db=$(
      cd "$APP"
      runuser -u www-data -- "$PHP" -r '
        require "vendor/autoload.php";
        $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        if ($app["config"]->get("database.default") !== "sqlite") { exit(1); }
        $path = realpath($app["config"]->get("database.connections.sqlite.database"));
        if (!$path) { exit(1); }
        echo $path;
      '
    )
    test "$active_db" = "$(readlink -f "$DB")"
    backup="$R/backups/portfolio-$(date -u +%Y%m%dT%H%M%SZ).sqlite"
    python3 - "$DB" "$backup" <<'PY'
import os, sqlite3, sys
source, target = sys.argv[1:]
assert not os.path.exists(target)
with sqlite3.connect(f"file:{source}?mode=ro", uri=True) as db, sqlite3.connect(target) as copy:
    db.backup(copy)
    assert copy.execute("PRAGMA quick_check").fetchall() == [("ok",)]
os.chmod(target, 0o600)
print("Backup integrity: OK", target)
PY
    runuser -u www-data -- "$PHP" "$APP/artisan" migrate --path="$R/verified/$M" --realpath --force
    python3 - "$DB" "$M" <<'PY'
import sqlite3, sys
with sqlite3.connect(f"file:{sys.argv[1]}?mode=ro", uri=True) as db:
    migration = sys.argv[2].removesuffix(".php")
    assert db.execute("SELECT 1 FROM migrations WHERE migration=?", (migration,)).fetchone()
    columns = {row[1]:row[3] for row in db.execute("PRAGMA table_info('messages')")}
    assert columns["idempotency_key"] == 0 and columns["telegram_delivery"] == 0
    assert any(row[1] == "messages_idempotency_key_unique" and row[2] for row in db.execute("PRAGMA index_list('messages')"))
print("MIGRATION_VERIFIED")
PY
    install -m 0644 "$R/verified/$M" "$APP/database/migrations/$M"
    cmp "$R/verified/$M" "$APP/database/migrations/$M"
    if [ ! -e "$R/backups/portfolio-activate" ]; then cp -p "$A" "$R/backups/portfolio-activate"; fi
    python3 -c 'import ast,sys; ast.parse(open(sys.argv[1]).read())' "$R/verified/portfolio-activate"
    install -o root -g root -m 0755 "$R/verified/portfolio-activate" "$A.audit-new"
    mv -T "$A.audit-new" "$A"
    echo SCHEMA_AND_ACTIVATOR_READY
    ;;
import)
    verify_backend
    cd "$APP"
    runuser -u www-data -- "$PHP" portfolio/import-editorial.php
    runuser -u www-data -- "$PHP" portfolio/import-editorial.php --apply
    runuser -u www-data -- "$PHP" portfolio/import-editorial.php
    ;;
nginx)
    verify_backend
    fetch_verified deploy/nginx-portfolio-public.conf 9dec28fc66ee73cd260649bdb5e8a4bf8d6791896830cf85da5d94171501da8c "$R/verified/portfolio-public-routes.conf"
    python3 - "$R" <<'PY'
import os, re, shutil, subprocess, sys
from pathlib import Path
root = Path(sys.argv[1])
backup = root / "backups"
target = Path("/etc/nginx/snippets/portfolio-public-routes.conf")
rule = re.compile(r"(?m)^([ \t]*)location /[ \t]*\{[ \t]*try_files[^\n{}]*\}[ \t]*(?=\n|$)")
include = f"include {target};"
paths = [
    (Path("/etc/nginx/sites-enabled/sobirjonswe-com").resolve(strict=True), ("sobirjonswe.com",)),
    (Path("/etc/nginx/sites-enabled/portfolio-subdomains").resolve(strict=True), ("client.sobirjonswe.com", "recruiter.sobirjonswe.com")),
]
files = {}
for path, hosts in paths:
    assert path.parent == Path("/etc/nginx/sites-available"), path
    content = path.read_text()
    assert all(host in content for host in hosts), path
    if include in content:
        assert content.count(include) == 1 and target.read_bytes() == (root / "verified/portfolio-public-routes.conf").read_bytes()
        continue
    candidate, count = rule.subn(lambda m: m[1] + include, content)
    if count != 1:
        raise RuntimeError(f"Expected one portfolio catch-all in {path}; found {count}")
    files[path] = candidate.encode()
if not files:
    subprocess.run(["nginx", "-t"], check=True)
    print("NGINX_ALREADY_CONFIGURED")
    raise SystemExit
if len(files) != len(paths):
    raise RuntimeError("The two vhosts must be updated together.")
if target.exists():
    raise RuntimeError(f"Unexpected existing include: {target}")
for path in files:
    save = backup / (path.name + ".nginx-before")
    if save.exists() and save.read_bytes() != path.read_bytes():
        raise RuntimeError(f"Existing backup differs from active configuration: {path}")
    if not save.exists():
        shutil.copy2(path, save)
changed = []
try:
    shutil.copyfile(root / "verified/portfolio-public-routes.conf", target)
    os.chmod(target, 0o644)
    for path, data in files.items():
        tmp = path.with_name(path.name + ".audit-new")
        tmp.write_bytes(data)
        shutil.copystat(path, tmp)
        os.replace(tmp, path)
        changed.append(path)
    subprocess.run(["nginx", "-t"], check=True)
    subprocess.run(["systemctl", "reload", "nginx"], check=True)
    checks = [
        ("sobirjonswe.com", "/", "200"),
        ("sobirjonswe.com", "/sitemap.xml", "200"),
        ("sobirjonswe.com", "/missing-audit-release-e5efaeec", "404"),
        ("sobirjonswe.com", "/projects/missing-audit-release-e5efaeec", "404"),
        ("client.sobirjonswe.com", "/for-clients", "200"),
        ("recruiter.sobirjonswe.com", "/for-hr", "200"),
    ]
    for domain, path, expected in checks:
        status = subprocess.check_output(["curl","-sS","--max-time","12","--resolve",f"{domain}:443:127.0.0.1","-o","/dev/null","-w","%{http_code}",f"https://{domain}{path}"], text=True)
        print(status, domain + path)
        if status != expected:
            raise RuntimeError(f"Expected {expected}, received {status} for {domain}{path}")
except BaseException:
    for path in changed:
        shutil.copy2(backup / (path.name + ".nginx-before"), path)
    target.unlink(missing_ok=True)
    subprocess.run(["nginx", "-t"], check=True)
    subprocess.run(["systemctl", "reload", "nginx"], check=True)
    raise
print("NGINX_CUTOVER_VERIFIED")
PY
    ;;
*)
    echo 'Usage: audit-vps-rollout.sh schema|import|nginx' >&2
    exit 2
    ;;
esac
