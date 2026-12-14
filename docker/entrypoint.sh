#!/bin/sh
set -eu

port="${HTTP_PORT:-80}"
case "$port" in
  ''|*[!0-9]*)
    echo "Invalid HTTP_PORT '$port': expected a number between 1 and 65535." >&2
    exit 1
    ;;
esac
if [ "$port" -lt 1 ] || [ "$port" -gt 65535 ]; then
  echo "Invalid HTTP_PORT '$port': expected a number between 1 and 65535." >&2
  exit 1
fi

# The nginx config is generated with port 80 at build time; rewrite it at
# startup so host networking can bind a non-privileged or occupied-free port.
sed -i -E "s/^([[:space:]]*listen[[:space:]]+)80;/\1${port};/" /etc/nginx/nginx.conf

exec "$@"
