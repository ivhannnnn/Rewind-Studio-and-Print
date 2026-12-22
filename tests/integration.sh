#!/usr/bin/env bash
# Builds the package, then migrates and releases it to a temporary folder the
# same way the servers are deployed, and tests the running site.
# Needs DB_HOST, DB_PORT, DB_USER, DB_PASS and an empty DB_NAME ending in _test.
set -euo pipefail
case "${DB_NAME:-}" in
  *_test) ;;
  *) echo "DB_NAME must end in _test: this suite writes to and alters the database" >&2; exit 1 ;;
esac
cd "$(dirname "$0")/.."
work=$(mktemp -d)
app="$work/app"
mkdir "$app" "$work/package"

export APP_ENV=local
sql() { php -r 'require $argv[1]; $r = $conn->query($argv[2]); if ($r instanceof mysqli_result) echo $r->fetch_row()[0] ?? "";' "$app/db.php" "$1"; }
check() { if [ "$2" = "$3" ]; then echo "  ok    $1"; else echo "  FAIL  $1: expected '$2', got '$3'"; exit 1; fi; }
migrate() { php "$work/package/deploy/migrate.php" "--app=$app"; }

deploy/build.sh "$work/package.tgz"
tar -xzf "$work/package.tgz" -C "$work/package"
cp deploy/config.example.php "$app/config.php"
cp deploy/db.example.php "$app/db.php"
cp env.php "$app/env.php"
check "database starts empty" 0 "$(sql 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')"

echo "migrations"
migrate
check "second run changes nothing" "nothing to apply" "$(migrate)"

echo 'CREATE TABLE ci_probe (id INT); INSERT INTO ci_probe VALUES (7);' > "$work/package/migrations/9999_01_01_probe.sql"
migrate
check "a new migration is applied" 7 "$(sql 'SELECT id FROM ci_probe')"
check "and only once" "nothing to apply" "$(migrate)"

sql 'DROP TABLE schema_migrations'
sql 'ALTER TABLE bookings DROP COLUMN phone_number'
if migrate 2> "$work/error"; then check "an outdated database is refused" refused accepted; fi
check "an outdated database is refused, naming the column" 1 "$(grep -c 'ALTER TABLE `bookings` ADD COLUMN `phone_number`' "$work/error")"
check "and left unchanged" 0 "$(sql "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'schema_migrations'")"
sql "ALTER TABLE bookings ADD COLUMN phone_number VARCHAR(20) NOT NULL DEFAULT ''"
sql 'DROP TABLE ci_probe'
migrate

echo "release"
mkdir -p "$app/uploads/receipts"
echo receipt > "$app/uploads/receipts/keep.jpg"
echo old > "$work/package/site/dropped page.php"
"$work/package/deploy/release.sh" "$app"
mv "$work/package/site/dropped page.php" "$work/dropped"
"$work/package/deploy/release.sh" "$app"
check "files dropped from the project are removed" no "$([ -e "$app/dropped page.php" ] && echo yes || echo no)"
check "uploads are kept" receipt "$(cat "$app/uploads/receipts/keep.jpg")"
check "config.php is kept" yes "$(cmp -s deploy/config.example.php "$app/config.php" && echo yes)"
check "deploy tools stay out of the web root" no "$([ -e "$app/deploy" ] || [ -e "$app/migrations" ] && echo yes || echo no)"

echo "site"
port=${TEST_PORT:-8099}
google="http://127.0.0.1:$((port + 1))"
export APP_URL="http://127.0.0.1:$port" GOOGLE_CLIENT_ID=test-id GOOGLE_CLIENT_SECRET=test-secret
export RSP_COOKIE_SECRET=test-cookie-secret-0123456789abcdef
export ADMIN_REGISTRATION_CODE=test-invite-code
export SMTP_HOST=127.0.0.1 SMTP_PORT=1   # nothing listens there, so no email leaves the tests
sed -i -e "s#https://accounts.google.com/o/oauth2/v2/auth#$google/auth#" \
  -e "s#https://oauth2.googleapis.com/token#$google/token#" \
  -e "s#https://www.googleapis.com/oauth2/v3/userinfo#$google/userinfo#" "$app/google_auth.php"
php -S "127.0.0.1:$((port + 1))" tests/fake_google.php > "$work/google.log" 2>&1 &
fake=$!
php -S "127.0.0.1:$port" -t "$app" > "$work/server.log" 2>&1 &
server=$!
trap 'kill $server $fake' EXIT
for _ in $(seq 50); do curl -s -o /dev/null "http://127.0.0.1:$port/robots.txt" && break; sleep 0.1; done
if ! php tests/integration.php "$app" "http://127.0.0.1:$port"; then
  tail -40 "$work/server.log"
  exit 1
fi
  