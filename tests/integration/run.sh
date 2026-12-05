#!/bin/bash
#
# End-to-end test of the real CLI, runner process, locks and queue against mocked
# upsc/docker/virsh. Touches nothing outside a temporary directory.
#
set -u
HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../.." && pwd)"
CLI="$ROOT/source/upsguard/usr/local/emhttp/plugins/upsguard/scripts/upsguard"
T="$(mktemp -d)"
trap 'pkill -f "$T" 2>/dev/null; rm -rf "$T"' EXIT

export MOCK_DIR="$T/mock" UPSGUARD_CONFIG_DIR="$T/config" UPSGUARD_RUN_DIR="$T/run" UPSGUARD_NUT_DIR="$T/nut3" UPSGUARD_NUT_ETC="$T/etcnut"
export UPSGUARD_PLUGIN_DIR="$ROOT/source/upsguard/usr/local/emhttp/plugins/upsguard"
export UPSGUARD_UPSC="$ROOT/tests/mocks/upsc" UPSGUARD_DOCKER="$ROOT/tests/mocks/docker" UPSGUARD_VIRSH="$ROOT/tests/mocks/virsh"
export UPSGUARD_DOCKER_SOCK="$T/mock/docker.sock" UPSGUARD_LIBVIRT_SOCK="$T/mock/libvirt.sock"
mkdir -p "$MOCK_DIR/docker" "$MOCK_DIR/vm" "$UPSGUARD_CONFIG_DIR"
touch "$UPSGUARD_DOCKER_SOCK" "$UPSGUARD_LIBVIRT_SOCK"
echo running > "$MOCK_DIR/docker/plex"; echo running > "$MOCK_DIR/docker/pihole"; echo exited > "$MOCK_DIR/docker/old"
echo running > "$MOCK_DIR/vm/Windows 11"

PASS=0; FAIL=0
ok()   { echo "  ok   $1"; PASS=$((PASS+1)); }
bad()  { echo "  FAIL $1"; FAIL=$((FAIL+1)); }
check() { if eval "$2"; then ok "$1"; else bad "$1"; fi; }
ups()  { printf 'battery.charge: %s\nbattery.runtime: 900\nups.load: 30\nups.status: %s\n' "$2" "$1" > "$MOCK_DIR/ups.txt"; }
waitfor() { local _n; for _n in $(seq 1 "$2"); do eval "$1" && return 0; sleep 1; done; return 1; }

cat > "$UPSGUARD_CONFIG_DIR/config.json" <<JSON
{"schema_version":1,"general":{"dry_run":false,"onbatt_delay":2,"poll_interval":2,"restore_delay":2,"restore_gap":0,"watchdog":false,"hook_integration":false},
 "stages":[{"id":1,"after_seconds":0},{"id":2,"battery_below":50},{"id":3,"enabled":false}],
 "services":[{"id":"plex","type":"docker","target":"plex","action":"stop","stage":1,"priority":10},
             {"id":"win","type":"vm","target":"Windows 11","action":"stop","stage":2,"priority":5,"timeout":10},
             {"id":"old","type":"docker","target":"old","action":"stop","stage":1,"priority":20}],
 "protected":[{"type":"docker","target":"pihole"}]}
JSON

echo "== 1. ONBATT -> delay -> stage 1"
ups "OB DISCHRG" 90
"$CLI" event ONBATT
check "runner started" "waitfor 'pgrep -f \"upsguard runner\" >/dev/null' 3"
check "plex stopped after the delay" "waitfor 'grep -q exited \"$MOCK_DIR/docker/plex\"' 10"
check "already stopped container not touched" "! grep -q 'stop.*old' \"$MOCK_DIR/calls.log\""
check "VM not stopped yet (stage 2 needs battery < 50%)" "grep -q running \"$MOCK_DIR/vm/Windows 11\""

echo "== 2. battery drops -> stage 2"
ups "OB DISCHRG" 45
check "VM shut down" "waitfor 'grep -q \"shut off\" \"$MOCK_DIR/vm/Windows 11\"' 10"

echo "== 3. repeated event is idempotent"
n=$(grep -c 'docker stop' "$MOCK_DIR/calls.log")
"$CLI" event ONBATT; sleep 3
check "no second docker stop" "[ \"\$(grep -c 'docker stop' \"$MOCK_DIR/calls.log\")\" = \"$n\" ]"

echo "== 4. ONLINE -> restore in reverse order"
ups "OL CHRG" 50
"$CLI" event ONLINE
check "plex running again" "waitfor 'grep -q running \"$MOCK_DIR/docker/plex\"' 15"
check "VM running again" "waitfor 'grep -q running \"$MOCK_DIR/vm/Windows 11\"' 5"
check "plex (prio 10) restored before VM (prio 5)" "[ \"\$(grep -nE 'docker start|virsh start' \"$MOCK_DIR/calls.log\" | head -1 | grep -c docker)\" = 1 ]"
check "runner exits when idle" "waitfor '! pgrep -f \"$CLI runner\" >/dev/null' 10"
check "state back to idle" "grep -q '\"phase\": \"idle\"' \"$UPSGUARD_CONFIG_DIR/state.json\""

echo "== 5. LOWBATT -> shutdown stage, then array stop hook returns"
ups "OB DISCHRG" 90
"$CLI" event ONBATT; sleep 1
ups "OB LB" 8
"$CLI" event LOWBATT
check "shutdown stage stopped plex and VM" "waitfor 'grep -q exited \"$MOCK_DIR/docker/plex\" && grep -q \"shut off\" \"$MOCK_DIR/vm/Windows 11\"' 15"
check "protected pihole never touched" "! grep -q 'pihole' \"$MOCK_DIR/calls.log\""
check "shutdown_done saved" "waitfor 'grep -q \"\\\"shutdown_done\\\": true\" \"$UPSGUARD_CONFIG_DIR/state.json\"' 5"
start=$(date +%s%N); "$CLI" stopping; dur=$(( ($(date +%s%N) - start) / 1000000 ))
check "stopping hook returns quickly after shutdown is done (${dur} ms)" "[ $dur -lt 15000 ]"

echo "== 6. reboot during outage -> boot resumes and restores"
pkill -f "$CLI runner"; sleep 1
rm -rf "$UPSGUARD_RUN_DIR"
ups "OL CHRG" 60
"$CLI" boot
check "services restored after boot" "waitfor 'grep -q running \"$MOCK_DIR/docker/plex\" && grep -q running \"$MOCK_DIR/vm/Windows 11\"' 20"

echo "== 7. watchdog catches a missed ONBATT"
cfg="$UPSGUARD_CONFIG_DIR/config.json"
sed -i 's/"watchdog":false/"watchdog":true/' "$cfg"
waitfor "! pgrep -f \"upsguard runner\" >/dev/null" 10
ups "OB DISCHRG" 90
"$CLI" watchdog
check "watchdog started the outage handling" "waitfor 'grep -q \"\\\"phase\\\": \\\"onbatt\\\"\" \"$UPSGUARD_CONFIG_DIR/state.json\"' 5"
ups "OL" 90; "$CLI" event ONLINE
waitfor "! pgrep -f \"upsguard runner\" >/dev/null" 15

echo "== 8. normal array stop (no outage) is not delayed"
start=$(date +%s%N); "$CLI" stopping; dur=$(( ($(date +%s%N) - start) / 1000000 ))
check "stopping returns immediately (${dur} ms)" "[ $dur -lt 2000 ]"

echo "== 9. log file + rotation target exist, history written"
check "log file written" "[ -s \"$UPSGUARD_CONFIG_DIR/logs/upsguard.log\" ]"
check "history written" "[ -s \"$UPSGUARD_CONFIG_DIR/history.jsonl\" ]"

echo
echo "integration: $PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
