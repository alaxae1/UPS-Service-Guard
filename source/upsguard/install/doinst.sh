#!/bin/sh
# Package post-install (installpkg/upgradepkg). Configuration lives on the flash drive and is
# never touched here; the plugin's .plg runs "upsguard boot" after this.
P=usr/local/emhttp/plugins/upsguard
chmod 0755 $P/scripts/upsguard $P/scripts/upsguard-hook $P/event/stopping $P/event/started 2>/dev/null
mkdir -p var/run/upsguard && chmod 0700 var/run/upsguard
