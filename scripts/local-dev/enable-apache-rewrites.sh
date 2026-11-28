#!/usr/bin/env bash
set -euo pipefail

CONF_SRC="$(cd "$(dirname "$0")" && pwd)/apache-allowoverride.conf"
CONF_DST="/etc/apache2/conf-available/veggie-tokri-local.conf"

if [[ "$(id -u)" -ne 0 ]]; then
  echo "Run with sudo: sudo $0" >&2
  exit 1
fi

apache2ctl -M 2>/dev/null | grep -q rewrite_module || {
  echo "Enabling mod_rewrite..."
  a2enmod rewrite
}

cp -a "$CONF_SRC" "$CONF_DST"
a2enconf veggie-tokri-local
apache2ctl configtest
systemctl reload apache2
echo "Apache reloaded. Test: curl -I http://localhost/veggie_tokri/category/fresh-chopped"