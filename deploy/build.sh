#!/usr/bin/env bash
# Build the release package: deploy/build.sh <output.tgz>
#   site/        what goes in the web root (tracked files only, so never
#                config.php, db.php or uploaded receipts)
#   deploy/ + migrations/   tools that run on the server, outside the web root
set -euo pipefail
out=$(realpath -m "${1:?usage: deploy/build.sh <output.tgz>}")
cd "$(dirname "$0")/.."
tmp=$(mktemp -d)
mkdir "$tmp/site"

git ls-files -z \
  | grep -zvE '^(\.github|tests|deploy|migrations)/|^\.gitignore$|^[^/]*\.md$' \
  | tar --null -T - -cf - | tar -xf - -C "$tmp/site"
cp -R deploy migrations "$tmp/"

for private in .env config.php db.php google_config.php uploads/receipts; do
  if [ -e "$tmp/site/$private" ]; then
    echo "build: $private must not be in the package" >&2
    exit 1
  fi
done
tar -czf "$out" -C "$tmp" site deploy migrations
echo "built $out ($(find "$tmp/site" -type f | wc -l) site files)"
