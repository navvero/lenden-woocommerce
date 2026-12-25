#!/usr/bin/env bash
# Installs WordPress, WooCommerce (BDT store with one product) and activates the plugin.
set -euo pipefail
cd "$(dirname "$0")"
wp() { docker compose exec -T cli php -d memory_limit=512M /usr/local/bin/wp "$@"; }
until wp db check >/dev/null 2>&1; do sleep 2; done
wp core is-installed 2>/dev/null || wp core install --url=http://localhost:8091 --title="Lenden Test Store" \
  --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email
wp rewrite structure '/%postname%/' --hard >/dev/null
wp plugin is-installed woocommerce || wp plugin install woocommerce
wp plugin activate woocommerce lenden-woocommerce
wp option update woocommerce_currency BDT
wp option update woocommerce_default_country BD:BD-13
wp option update woocommerce_onboarding_profile '{"skipped":true}' --format=json
wp option update woocommerce_coming_soon no
wp wc tool run install_pages --user=admin >/dev/null 2>&1 || true
if [ -z "$(wp post list --post_type=product --format=ids)" ]; then
  wp wc product create --name="Test Product" --regular_price=150 --user=admin >/dev/null
fi
echo "Store: http://localhost:8091  (admin / admin)"
