#!/usr/bin/env bash
# Builds dist/lenden-woocommerce.zip: the plugin as WordPress installs it (no dev files).
set -euo pipefail
cd "$(dirname "$0")/.."
rm -rf dist && mkdir -p dist/lenden-woocommerce
cp -r lenden-woocommerce.php uninstall.php readme.txt LICENSE includes assets dist/lenden-woocommerce/
(cd dist && zip -qr lenden-woocommerce.zip lenden-woocommerce && rm -rf lenden-woocommerce)
echo "dist/lenden-woocommerce.zip"
