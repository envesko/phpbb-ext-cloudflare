#!/usr/bin/env bash

set -euo pipefail

phpbb_root="$(realpath "$(dirname "$0")/../phpBB")"
runtime="$(mktemp -d "${RUNNER_TEMP:?}/phpbb-web.XXXXXXXX")"
php_fpm="/usr/sbin/php-fpm${PHP_VERSION:?}"
port="${PHPBB_CI_PORT:?}"
packages=()

if [[ ! -x "$php_fpm" ]]; then
  packages+=("php${PHP_VERSION}-fpm")
fi
if ! command -v nginx >/dev/null || [[ ! -r /etc/nginx/fastcgi.conf ]]; then
  packages+=(nginx)
fi
if (( ${#packages[@]} )); then
  sudo apt-get update
  sudo apt-get install -y "${packages[@]}"
fi

# Keep the webserver configuration in the job temp directory and bind it to loopback.
cat > "$runtime/php-fpm.conf" <<EOF
[global]
pid = $runtime/php-fpm.pid
error_log = $runtime/php-fpm.log

[phpbb-ci]
listen = $runtime/php.sock
pm = static
pm.max_children = 2
pm.max_requests = 100
php_admin_value[memory_limit] = 128M
EOF

sed -e 's/server_name example\.com;/server_name localhost 127.0.0.1;/' \
    -e '/listen \[::\]:80;/d' \
    -e "s/listen 80;/listen 127.0.0.1:$port;/" \
    -e "s|root /path/to/phpbb;|root \"$phpbb_root\";|" \
    -e 's|include fastcgi.conf;|include /etc/nginx/fastcgi.conf;|' \
    -e "s|/var/log/nginx/|$runtime/|g" \
    "$phpbb_root/docs/nginx.sample.conf" > "$runtime/phpbb.conf"

cat > "$runtime/nginx.conf" <<EOF
pid "$runtime/nginx.pid";
error_log "$runtime/nginx.log";
events {}
http {
  include /etc/nginx/mime.types;
  access_log off;
  client_body_temp_path "$runtime/client";
  proxy_temp_path "$runtime/proxy";
  fastcgi_temp_path "$runtime/fastcgi";
  uwsgi_temp_path "$runtime/uwsgi";
  scgi_temp_path "$runtime/scgi";
  upstream php {
    server unix:$runtime/php.sock;
  }
  include "$runtime/phpbb.conf";
}
EOF

"$php_fpm" --daemonize --fpm-config "$runtime/php-fpm.conf"
nginx -c "$runtime/nginx.conf"

# Exercise the installed sample site's HTTP-to-FastCGI path before starting the functional suite.
probe="$(mktemp "$phpbb_root/phpbb-ci-ready.XXXXXXXX.php")"
trap 'rm -f -- "$probe"' EXIT
printf "<?php echo 'phpbb-ci-ready';\n" > "$probe"
for _ in {1..20}; do
  if response="$(curl --noproxy '*' --fail --silent --max-time 1 "http://127.0.0.1:$port/${probe##*/}")" &&
     [[ "$response" == phpbb-ci-ready ]]; then
    printf 'phpBB CI webserver ready on 127.0.0.1:%s\n' "$port"
    exit 0
  fi
  sleep 0.25
done

printf 'phpBB CI webserver did not return the PHP readiness response\n' >&2
tail -n 30 "$runtime/nginx.log" "$runtime/php-fpm.log" >&2
exit 1
