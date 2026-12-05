#!/bin/bash
#
# Build the Slackware package for UPS Service Guard and update upsguard.plg.
#
#   build/build.sh          build packages/upsguard-<VERSION>-noarch-1.txz (+ .md5/.sha256), update the .plg
#   build/build.sh --check  verify version consistency and that the committed package matches a fresh,
#                           reproducible build of source/ (used by CI); changes nothing
#
# The archive is reproducible: sorted entries, fixed owner/mode/mtime, single-threaded xz.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"
VERSION="$(tr -d ' \n' < VERSION)"
PKG="upsguard-${VERSION}-noarch-1"
SRC="source/upsguard"
OUT="packages"
PLG="upsguard.plg"
# file timestamps = release date from CHANGELOG.md, so the same source always gives the same archive
REL_DATE="$(sed -n "s/^## \[$VERSION\] - \([0-9-]*\).*/\1/p" CHANGELOG.md 2>/dev/null | head -1)"
EPOCH="${SOURCE_DATE_EPOCH:-$(date -u -d "${REL_DATE:-1970-01-01} 00:00:00" +%s)}"
CHECK=0
[ "${1:-}" = "--check" ] && CHECK=1

fail() { echo "ERROR: $*" >&2; exit 1; }

[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || fail "VERSION is not semantic versioning: $VERSION"
grep -q "const VERSION = '$VERSION';" "$SRC/usr/local/emhttp/plugins/upsguard/include/bootstrap.php" || fail "bootstrap.php VERSION differs"
grep -q "\$ug_ver = '$VERSION';" "$SRC/usr/local/emhttp/plugins/upsguard/UPSGuard.page" || fail "UPSGuard.page version differs"
grep -q "^## \[$VERSION\]" CHANGELOG.md || fail "CHANGELOG.md has no entry for $VERSION"
grep -q "$VERSION" README.md || fail "README.md does not mention $VERSION"
grep -q "<!ENTITY version   \"$VERSION\">" "$PLG" || fail "$PLG version entity differs"

build() { # $1 = output file
    local tmp
    tmp="$(mktemp -d)"
    cp -a "$SRC/." "$tmp/"
    find "$tmp" -name '.gitkeep' -delete
    (cd "$tmp" && tar --sort=name --mtime="@$EPOCH" --owner=0 --group=0 --numeric-owner \
        --mode='u+rwX,go+rX,go-w' --format=gnu -cf - install usr) | xz -9 -T1 -c > "$1"
    rm -rf "$tmp"
}

if [ "$CHECK" = 1 ]; then
    [ -f "$OUT/$PKG.txz" ] || fail "$OUT/$PKG.txz missing - run build/build.sh"
    fresh="$(mktemp)"
    build "$fresh"
    want="$(sha256sum "$fresh" | cut -d' ' -f1)"; rm -f "$fresh"
    have="$(sha256sum "$OUT/$PKG.txz" | cut -d' ' -f1)"
    [ "$want" = "$have" ] || fail "committed package does not match source/ (rebuild with build/build.sh)"
    grep -q "<!ENTITY pkgSHA256 \"$have\">" "$PLG" || fail "$PLG SHA256 does not match the package"
    grep -q "<!ENTITY pkgMD5    \"$(md5sum "$OUT/$PKG.txz" | cut -d' ' -f1)\">" "$PLG" || fail "$PLG MD5 does not match the package"
    echo "OK: version $VERSION consistent, package reproducible, checksums match."
    exit 0
fi

mkdir -p "$OUT"
build "$OUT/$PKG.txz"
SHA="$(sha256sum "$OUT/$PKG.txz" | cut -d' ' -f1)"
MD5="$(md5sum "$OUT/$PKG.txz" | cut -d' ' -f1)"
echo "$SHA  $PKG.txz" > "$OUT/$PKG.txz.sha256"
echo "$MD5  $PKG.txz" > "$OUT/$PKG.txz.md5"
sed -i -E "s|<!ENTITY pkgSHA256 \"[0-9a-f]*\">|<!ENTITY pkgSHA256 \"$SHA\">|; s|<!ENTITY pkgMD5    \"[0-9a-f]*\">|<!ENTITY pkgMD5    \"$MD5\">|" "$PLG"
xmllint --noout "$PLG"
echo "Built $OUT/$PKG.txz"
echo "  SHA256 $SHA"
echo "  MD5    $MD5"
