#!/usr/bin/env bash
# Build an installable plugin zip with the PHP SDK bundled under lib/.
#   woocommerce/build.sh            -> woocommerce/dist/taxid-etims-for-woocommerce-<version>.zip
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
slug="taxid-etims-for-woocommerce"
version="$(sed -n "s/^define( 'TAXID_ETIMS_WC_VERSION', '\(.*\)' );$/\1/p" "$here/$slug/$slug.php")"
[ -n "$version" ] || { echo "could not read the plugin version" >&2; exit 1; }

stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT
cp -R "$here/$slug" "$stage/$slug"
mkdir -p "$stage/$slug/lib/taxid-etims"
cp -R "$here/../php/src" "$here/../php/autoload.php" "$stage/$slug/lib/taxid-etims/"

mkdir -p "$here/dist"
out="$here/dist/$slug-$version.zip"
rm -f "$out"
(cd "$stage" && zip -qr -X "$out" "$slug")
echo "$out"
