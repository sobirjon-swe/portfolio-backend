#!/usr/bin/env bash
set -euo pipefail

test "$(id -u)" = 0
test "$(getent passwd portfolio-ci | cut -d: -f6)" = /var/lib/portfolio-ci
test "$(stat -c '%U:%a' /var/lib/portfolio-ci/.ssh)" = root:755
test "$(stat -c '%U:%a' /var/lib/portfolio-ci/staging)" = portfolio-ci:700
grep -q '^restrict,command="/usr/local/libexec/portfolio-stage" ssh-ed25519 ' \
  /var/lib/portfolio-ci/.ssh/authorized_keys
test "$(ssh-keygen -lf /var/lib/portfolio-ci/.ssh/authorized_keys | awk '{print $2}')" \
  = 'SHA256:t7HmyQjPtjZ/sN0sW6LIX3tjMhhHiqCImSLsbqEkpPU'
test -s /etc/nginx/sites-enabled/sobirjonswe-com
test -r /var/www/sobirjon-portfolio/api/.env
test -d /var/www/sobirjon-portfolio/api/storage
systemctl is-active --quiet nginx php8.4-fpm

python3 -c 'import ast, pathlib, sys; [ast.parse(pathlib.Path(file).read_bytes()) for file in sys.argv[1:]]' \
  portfolio-stage portfolio-activate github_release_identity.py

sudoers=$(mktemp /etc/sudoers.d/.portfolio-release.XXXXXXXX)
trap 'rm -f -- "$sudoers"' EXIT
printf '%s\n' 'portfolio-ci ALL=(root) NOPASSWD: /usr/local/libexec/portfolio-activate ""' >"$sudoers"
chmod 440 "$sudoers"
visudo -cf "$sudoers"

install -o root -g root -m 0755 portfolio-activate /usr/local/libexec/portfolio-activate
install -o root -g root -m 0644 github_release_identity.py /usr/local/libexec/github_release_identity.py
mv -T -- "$sudoers" /etc/sudoers.d/portfolio-release
install -o root -g root -m 0755 portfolio-stage /usr/local/libexec/portfolio-stage
runuser -u portfolio-ci -- env SSH_ORIGINAL_COMMAND=ci-probe /usr/local/libexec/portfolio-stage
if printf '%s\n' '{}' | runuser -u portfolio-ci -- env SSH_ORIGINAL_COMMAND=activate \
  /usr/local/libexec/portfolio-stage; then
  echo 'An unauthenticated activation was unexpectedly accepted' >&2
  exit 1
fi
echo 'PRODUCTION_GATE_READY'
