#!/usr/bin/env bash
# Installeert een schone Joomla met de plugin in een tijdelijke map en laat de geplande taak echt draaien.
# Gebruik: tests/joomla/run.sh 6.2.2
# Vereist de testserver van tests/ldap/start.sh en de database van docker-compose.test.yml (zelfde TEST_DB_* variabelen
# als PHPUnit). Alleen tabellen met de prefix e2e_ worden aangepast.
set -euo pipefail

version="${1:?Gebruik: tests/joomla/run.sh <Joomla versie>}"
root="$(cd "$(dirname "$0")/../.." && pwd)"
work="${TMPDIR:-/tmp}/cbldapsync-joomla"
zip="$work/joomla-$version.zip"
site="$work/site"

mkdir -p "$work"
if [ ! -f "$zip" ]; then
    curl -fsSL -o "$zip.tmp" "https://github.com/joomla/joomla-cms/releases/download/$version/Joomla_$version-Stable-Full_Package.zip"
    mv "$zip.tmp" "$zip"
fi
rm -rf "$site"
unzip -q "$zip" -d "$site"

php "$root/tests/joomla/check.php" clean "$site"
php "$site/installation/joomla.php" install --no-interaction \
    --site-name=Test --admin-user=Beheer --admin-username=beheer --admin-password=alleen-voor-deze-test --admin-email=beheer@example.invalid \
    --db-type=mysqli --db-host="${TEST_DB_HOST:-127.0.0.1}:${TEST_DB_PORT:-33306}" --db-user="${TEST_DB_USER:-root}" \
    --db-pass="${TEST_DB_PASSWORD:-test}" --db-name="${TEST_DB_NAME:-joomla_test}" --db-prefix=e2e_

php "$root/build.php"
php "$site/cli/joomla.php" extension:install --no-interaction --path="$root/build/plg_task_cbldapsync.zip"
php "$root/tests/joomla/check.php" check "$site"
