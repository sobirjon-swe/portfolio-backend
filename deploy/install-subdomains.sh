#!/usr/bin/env bash
set -euo pipefail

readonly apex=sobirjonswe.com
readonly site=/etc/nginx/sites-available/portfolio-subdomains
readonly active=/etc/nginx/sites-enabled/portfolio-subdomains
readonly production_config=/etc/nginx/sites-enabled/sobirjonswe-com
readonly acme=/var/lib/portfolio-acme
readonly certificate=/etc/letsencrypt/live/portfolio-subdomains
readonly -a hosts=("client.$apex" "recruiter.$apex" "my.$apex")

test "$(id -u)" = 0
for program in nginx certbot curl; do command -v "$program" >/dev/null; done
root=$(awk '$1 == "root" && $2 ~ /^\/var\/www\/sobirjon-portfolio\/com-web-/ { sub(/;$/, "", $2); print $2; exit }' "$production_config")
[[ $root =~ ^/var/www/sobirjon-portfolio/com-web-[A-Za-z0-9_-]+$ ]]
test -s "$root/for-clients/index.html"
test -s "$root/for-hr/index.html"
test -s "$root/admin/index.html"
test -S /run/php/php8.4-fpm.sock

for domain in "${hosts[@]}"; do
  if ! getent ahostsv4 "$domain" | awk '{print $1}' | grep -Fxq 45.80.148.97; then
    printf 'DNS not ready for %s\n' "$domain" >&2
    exit 1
  fi
done

if [[ -e $site ]]; then
  grep -Fxq '# Managed portfolio subdomain configuration' "$site"
fi
if [[ -L $active ]]; then
  test "$(readlink -f "$active")" = "$site"
elif [[ -e $active ]]; then
  printf 'Unexpected existing configuration at %s\n' "$active" >&2
  exit 1
fi

install -d -m 0755 "$acme"
work=$(mktemp -d)
trap 'rm -f -- "$work/http" "$work/https" "$work/backup" "$work/reload"; rmdir -- "$work"' EXIT

cat >"$work/http" <<'NGINX'
# Managed portfolio subdomain configuration
server {
  listen 80;
  listen [::]:80;
  server_name client.sobirjonswe.com recruiter.sobirjonswe.com my.sobirjonswe.com;
  location ^~ /.well-known/acme-challenge/ {
    root /var/lib/portfolio-acme;
    try_files $uri =404;
  }
  location / { return 308 https://$host$request_uri; }
}
NGINX

apply_config() {
  local candidate=$1 had_config=false
  if [[ -e $site ]]; then
    cp -p -- "$site" "$work/backup"
    had_config=true
  fi
  install -m 0644 "$candidate" "$site"
  if [[ ! -L $active ]]; then ln -s "$site" "$active"; fi
  if nginx -t && systemctl reload nginx; then return; fi
  if "$had_config"; then
    cp -p -- "$work/backup" "$site"
  else
    rm -f -- "$active" "$site"
  fi
  nginx -t && systemctl reload nginx
  return 1
}

if [[ ! -r $certificate/fullchain.pem || ! -r $certificate/privkey.pem ]]; then
  apply_config "$work/http"
  certbot certonly --webroot --webroot-path "$acme" --non-interactive --agree-tos \
    --email sobirjon.swe@gmail.com --keep-until-expiring --cert-name portfolio-subdomains \
    -d "${hosts[0]}" -d "${hosts[1]}" -d "${hosts[2]}"
fi

cp -- "$work/http" "$work/https"
cat >>"$work/https" <<'NGINX'

map $host $portfolio_audience_path {
  client.sobirjonswe.com /for-clients;
  recruiter.sobirjonswe.com /for-hr;
}
map $arg_lang $portfolio_language_prefix {
  default "";
  en /en;
  ru /ru;
}

server {
  listen 443 ssl;
  listen [::]:443 ssl;
  server_name client.sobirjonswe.com recruiter.sobirjonswe.com;
  ssl_certificate /etc/letsencrypt/live/portfolio-subdomains/fullchain.pem;
  ssl_certificate_key /etc/letsencrypt/live/portfolio-subdomains/privkey.pem;
  ssl_protocols TLSv1.2 TLSv1.3;
  root __PORTFOLIO_ROOT__;
  index index.html;
  add_header X-Content-Type-Options nosniff always;
  add_header Referrer-Policy strict-origin-when-cross-origin always;

  location = / { return 302 $portfolio_language_prefix$portfolio_audience_path$is_args$args; }
  location = /api/v1/portfolio/admin { return 404; }
  location ~ ^/admin(?:/|$) { return 308 https://my.sobirjonswe.com/admin; }
  location ^~ /api/v1/ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME /var/www/sobirjon-portfolio/api/public/index.php;
    fastcgi_param HTTPS on;
    fastcgi_pass unix:/run/php/php8.4-fpm.sock;
  }
  location ~* \.(?:php[0-9]*|phtml|phar)$ { return 404; }
  location ~ /\. { return 404; }
  location / { try_files $uri $uri/index.html $uri/ =404; }
}

server {
  listen 443 ssl;
  listen [::]:443 ssl;
  server_name my.sobirjonswe.com;
  ssl_certificate /etc/letsencrypt/live/portfolio-subdomains/fullchain.pem;
  ssl_certificate_key /etc/letsencrypt/live/portfolio-subdomains/privkey.pem;
  ssl_protocols TLSv1.2 TLSv1.3;
  root __PORTFOLIO_ROOT__;
  index index.html;
  client_max_body_size 20M;
  add_header X-Robots-Tag "noindex, nofollow" always;
  add_header X-Frame-Options DENY always;
  add_header X-Content-Type-Options nosniff always;
  add_header Referrer-Policy same-origin always;

  location = / { return 302 /admin$is_args$args; }
  location = /admin { try_files /admin/index.html =404; }
  location /admin/ { try_files $uri $uri/index.html =404; }
  location /admin-assets/ { try_files $uri =404; }
  location /assets/ { try_files $uri =404; }
  location ^~ /api/v1/portfolio/ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME /var/www/sobirjon-portfolio/api/public/index.php;
    fastcgi_param HTTPS on;
    fastcgi_pass unix:/run/php/php8.4-fpm.sock;
  }
  location ~* \.(?:php[0-9]*|phtml|phar)$ { return 404; }
  location ~ /\. { return 404; }
  location / { return 404; }
}
NGINX

sed -i "s|__PORTFOLIO_ROOT__|$root|g" "$work/https"
if ! apply_config "$work/https"; then
  echo 'Subdomain HTTPS configuration failed the Nginx check' >&2
  exit 1
fi

check() {
  local host=$1 route=$2
  curl -fsSL --max-time 10 --retry 4 --retry-delay 2 --retry-all-errors \
    --resolve "$host:443:45.80.148.97" "https://$host$route" >/dev/null
  printf 'OK https://%s%s\n' "$host" "$route"
}

cat >"$work/reload" <<'SHELL'
#!/bin/sh
if [ "${RENEWED_LINEAGE:-}" = /etc/letsencrypt/live/portfolio-subdomains ]; then
  /usr/sbin/nginx -t && /usr/bin/systemctl reload nginx
fi
SHELL
install -D -m 0755 "$work/reload" /etc/letsencrypt/renewal-hooks/deploy/portfolio-subdomains-reload

check "${hosts[0]}" '/?lang=en'
check "${hosts[0]}" '/en/for-clients'
check "${hosts[1]}" '/ru/for-hr'
check "${hosts[2]}" '/admin'
check "${hosts[2]}" '/api/v1/portfolio/admin?action=session'
echo 'SUBDOMAINS_READY'
