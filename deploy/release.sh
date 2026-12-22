#!/usr/bin/env bash
# Copy an unpacked package into the web root. Runs on the server:
#   deploy/release.sh <web root>
# Deletes only files that an earlier release put there and this one dropped,
# so config.php, db.php, uploads/ and gallery/ are left alone.
set -euo pipefail
export LC_ALL=C
app=${1:?usage: deploy/release.sh <web root>}
package=$(cd "$(dirname "$0")/.." && pwd)
manifest="$app/.deploy-manifest"

for required in config.php db.php; do
  if [ ! -f "$app/$required" ]; then
    echo "release: $app/$required is missing, stopping" >&2
    exit 1
  fi
done

(cd "$package/site" && find . -type f | sort) > "$package/manifest"
cp -R "$package/site/." "$app/"
if [ -f "$manifest" ]; then
  comm -23 "$manifest" "$package/manifest" | while IFS= read -r file; do
    rm -f -- "${app:?}/${file:?}"
    echo "removed $file"
  done
fi
cp "$package/manifest" "$manifest"
echo "released $(wc -l < "$manifest") files to $app"
