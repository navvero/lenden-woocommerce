#!/usr/bin/env bash
# The plugin header, LENDEN_WC_VERSION and readme.txt's Stable tag must agree (and match the tag, if given).
set -euo pipefail
cd "$(dirname "$0")/.."
header=$(sed -n 's/^ \* Version: *//p' lenden-woocommerce.php | tr -d '[:space:]')
constant=$(sed -n "s/^define( 'LENDEN_WC_VERSION', '\(.*\)' );/\1/p" lenden-woocommerce.php)
stable=$(sed -n 's/^Stable tag: *//p' readme.txt | tr -d '[:space:]')
echo "header=$header constant=$constant stable=$stable"
[ -n "$header" ] && [ "$header" = "$constant" ] && [ "$header" = "$stable" ] || { echo "Versions differ." >&2; exit 1; }
if [ $# -gt 0 ] && [ "${1#v}" != "$header" ]; then echo "Tag $1 doesn't match version $header." >&2; exit 1; fi
grep -q "^= $header =" readme.txt || { echo "readme.txt has no changelog entry for $header." >&2; exit 1; }
