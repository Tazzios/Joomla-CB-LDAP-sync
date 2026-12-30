#!/usr/bin/env bash
# Start een tijdelijke OpenLDAP server met verzonnen gebruikers op ldap://127.0.0.1:33389, voor de LDAP tests.
# Vereist slapd en ldap-utils (Debian/Ubuntu). Stoppen: tests/ldap/start.sh stop
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
dir="${TMPDIR:-/tmp}/cbldapsync-ldap"

if [ -f "$dir/slapd.pid" ]; then
    kill "$(cat "$dir/slapd.pid")" 2>/dev/null || true
    sleep 1
fi
rm -rf "$dir"
if [ "${1:-}" = stop ]; then
    exit 0
fi

mkdir -p "$dir/db"
# Een kopie, want het AppArmor profiel van /usr/sbin/slapd staat alleen de standaardmappen toe
cp "$(PATH="$PATH:/usr/sbin" command -v slapd)" "$dir/slapd"
sed "s#@DIR@#$dir#g; s#@HERE@#$here#g" "$here/slapd.conf" > "$dir/slapd.conf"
php "$here/data.php" > "$dir/data.ldif"
"$dir/slapd" -T add -f "$dir/slapd.conf" -l "$dir/data.ldif"
"$dir/slapd" -f "$dir/slapd.conf" -h ldap://127.0.0.1:33389
echo 'OpenLDAP draait op ldap://127.0.0.1:33389'
