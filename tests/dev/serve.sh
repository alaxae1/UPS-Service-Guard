#!/bin/bash
# Preview the WebGUI against mocks: tests/dev/serve.sh [port]   -> http://127.0.0.1:8090/
HERE="$(cd "$(dirname "$0")" && pwd)"; ROOT="$(cd "$HERE/../.." && pwd)"
T="${UPSGUARD_DEV_DIR:-/tmp/upsguard-dev}"
export MOCK_DIR="$T/mock" UPSGUARD_CONFIG_DIR="$T/config" UPSGUARD_RUN_DIR="$T/run" UPSGUARD_NUT_DIR="$T/nut3" UPSGUARD_NUT_ETC="$T/etcnut"
export UPSGUARD_UPSC="$ROOT/tests/mocks/upsc" UPSGUARD_DOCKER="$ROOT/tests/mocks/docker" UPSGUARD_VIRSH="$ROOT/tests/mocks/virsh"
export UPSGUARD_DOCKER_SOCK="$T/mock/docker.sock" UPSGUARD_LIBVIRT_SOCK="$T/mock/libvirt.sock" UPSGUARD_VAR_INI="$T/var.ini"
export UPSGUARD_PLUGIN_DIR="$ROOT/source/upsguard/usr/local/emhttp/plugins/upsguard"
mkdir -p "$MOCK_DIR/docker" "$MOCK_DIR/vm" "$UPSGUARD_CONFIG_DIR" "$UPSGUARD_NUT_DIR/ups" "$UPSGUARD_NUT_ETC"
touch "$UPSGUARD_DOCKER_SOCK" "$UPSGUARD_LIBVIRT_SOCK"
[ -f "$T/var.ini" ] || echo "csrf_token=\"$(head -c16 /dev/urandom | od -An -tx1 | tr -d ' \n')\"" > "$T/var.ini"
[ -f "$MOCK_DIR/ups.txt" ] || printf 'battery.charge: 78\nbattery.runtime: 1840\nups.load: 34\nups.realpower: 212\nups.status: OL CHRG\ndevice.mfr: APC\ndevice.model: Back-UPS Pro 1500\n' > "$MOCK_DIR/ups.txt"
for c in plex jellyfin homeassistant pihole nextcloud mariadb immich; do [ -f "$MOCK_DIR/docker/$c" ] || echo running > "$MOCK_DIR/docker/$c"; done
for v in "Windows 11" "Home Lab"; do [ -f "$MOCK_DIR/vm/$v" ] || echo running > "$MOCK_DIR/vm/$v"; done
for f in "$UPSGUARD_NUT_DIR/ups/xnut-notify-hooks.sh" "$UPSGUARD_NUT_ETC/xnut-notify-hooks.sh"; do
    [ -f "$f" ] || printf '#!/bin/bash\nONBATT () {\n    echo "ONBATT"\n}\n' > "$f"
done
echo "Mock data in $T  ·  http://127.0.0.1:${1:-8090}/"
exec php -S "127.0.0.1:${1:-8090}" "$HERE/router.php"
