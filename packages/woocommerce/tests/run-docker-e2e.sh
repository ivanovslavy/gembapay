#!/usr/bin/env bash
# The WooCommerce plugin in a throwaway WordPress + WooCommerce (Docker), then tests/plugin-e2e.php against it.
# Nothing leaves this machine except the WordPress / WooCommerce downloads from wordpress.org. Everything is removed at
# the end unless KEEP=1.
#   packages/woocommerce/tests/run-docker-e2e.sh            # WP 7.2 + WooCommerce 11.4.1 (override: WP_VERSION, WC_VERSION)
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$HERE/../ivanov-payment-gateway-with-gembapay" && pwd)"
P="${PREFIX:-gpw2a}"; NET="$P-net"; DB="$P-db"; WPC="$P-wp"
WP_VERSION="${WP_VERSION:-7.2}"; WC_VERSION="${WC_VERSION:-11.4.1}"
cleanup() { [ "${KEEP:-0}" = 1 ] || { docker rm -f "$WPC" "$DB" >/dev/null 2>&1 || true; docker network rm "$NET" >/dev/null 2>&1 || true; }; }
trap cleanup EXIT

if ! docker inspect "$WPC" >/dev/null 2>&1; then
  docker network create "$NET" >/dev/null
  docker run -d --name "$DB" --network "$NET" -e MARIADB_ROOT_PASSWORD=rootpw -e MARIADB_DATABASE=wp -e MARIADB_USER=wp -e MARIADB_PASSWORD=wppw mariadb:11 >/dev/null
  docker run -d --name "$WPC" --network "$NET" -e WORDPRESS_DB_HOST="$DB" -e WORDPRESS_DB_USER=wp -e WORDPRESS_DB_PASSWORD=wppw -e WORDPRESS_DB_NAME=wp \
    -v "$PLUGIN:/var/www/html/wp-content/plugins/ivanov-payment-gateway-with-gembapay:ro" wordpress:php8.3-apache >/dev/null
  for _ in $(seq 1 30); do docker exec "$WPC" test -f /var/www/html/wp-config.php 2>/dev/null && break; sleep 1; done
  FRESH=1
fi
wp() { docker run --rm --network "$NET" --volumes-from "$WPC" -v "$HERE:/tests:ro" --user 33:33 -e HOME=/tmp -e GP_WP_HOST="$WPC" \
  -e WORDPRESS_DB_HOST="$DB" -e WORDPRESS_DB_USER=wp -e WORDPRESS_DB_PASSWORD=wppw -e WORDPRESS_DB_NAME=wp \
  --entrypoint php wordpress:cli-php8.3 -d memory_limit=1G /usr/local/bin/wp "$@"; }
if [ "${FRESH:-0}" = 1 ]; then
  for _ in $(seq 1 30); do wp db check >/dev/null 2>&1 && break; sleep 2; done
  wp core install --url="http://$WPC" --title=e2e --admin_user=a --admin_password=a --admin_email=a@example.com --skip-email >/dev/null
  wp core update --version="$WP_VERSION" >/dev/null
  wp plugin install woocommerce --version="$WC_VERSION" --activate >/dev/null
  # On a brand-new site the first activation right after WooCommerce's own can fail silently (plugin dependency check
  # before WooCommerce has finished installing) — try again, and stop loudly if it is still not active.
  wp plugin activate ivanov-payment-gateway-with-gembapay >/dev/null 2>&1 || true
  wp plugin is-active ivanov-payment-gateway-with-gembapay 2>/dev/null || wp plugin activate ivanov-payment-gateway-with-gembapay >/dev/null
fi
wp plugin is-active ivanov-payment-gateway-with-gembapay 2>/dev/null || { echo "the GembaPay plugin is not active" >&2; exit 1; }
wp option update woocommerce_gembapay_settings --format=json \
  '{"enabled":"yes","testmode":"yes","api_key":"gembapay_live_e2eLIVEkey000000000000","test_api_key":"gembapay_test_e2eTESTkey000000000000","webhook_secret":"whsec_e2e_secret_value","debug":"no"}' >/dev/null
echo "WordPress $(wp core version) · WooCommerce $(wp plugin get woocommerce --field=version) · plugin $(wp plugin get ivanov-payment-gateway-with-gembapay --field=version)"
wp eval-file /tests/plugin-e2e.php
