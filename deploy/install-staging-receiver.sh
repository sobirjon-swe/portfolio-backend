#!/usr/bin/env bash
set -euo pipefail

source_file=${1:?Supply the verified portfolio-stage file}
expected_digest=${2:?Supply its SHA-256}
account_home=/var/lib/portfolio-ci
authorized_keys=$account_home/.ssh/authorized_keys
receiver=/usr/local/libexec/portfolio-stage

test "$(id -u)" = 0
test "$(getent passwd portfolio-ci | cut -d: -f6)" = "$account_home"
test "$(stat -c '%U:%a' "$account_home/.ssh")" = 'root:755'
test "$(stat -c '%U:%a' "$account_home/staging")" = 'portfolio-ci:700'
test "$(stat -c '%U:%a' "$authorized_keys")" = 'root:644'
test "$(sha256sum "$source_file" | cut -d' ' -f1)" = "$expected_digest"
test "$(wc -l <"$authorized_keys")" = 1
test "$(ssh-keygen -lf "$authorized_keys" | awk '{print $2}')" = 'SHA256:t7HmyQjPtjZ/sN0sW6LIX3tjMhhHiqCImSLsbqEkpPU'

old_prefix='restrict,command="/usr/bin/touch -h -- /var/lib/portfolio-ci/staging/github-ssh-ok && /usr/bin/echo portfolio-ci-ok" '
new_prefix='restrict,command="/usr/local/libexec/portfolio-stage" '
IFS= read -r current_key <"$authorized_keys"
case "$current_key" in
  "$old_prefix"*) public_key=${current_key#"$old_prefix"} ;;
  *) echo 'Unexpected authorized_keys content. Review it before installing.' >&2; exit 1 ;;
esac

install -D -o root -g root -m 0755 "$source_file" "$receiver"
new_keys=$(mktemp "$account_home/.ssh/.keys.XXXXXXXX")
trap 'rm -f -- "$new_keys"' EXIT
printf '%s%s\n' "$new_prefix" "$public_key" >"$new_keys"
chmod 644 "$new_keys"
mv -T -- "$new_keys" "$authorized_keys"
runuser -u portfolio-ci -- env SSH_ORIGINAL_COMMAND=ci-probe "$receiver"
