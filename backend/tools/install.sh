#!/usr/bin/env bash
# Installs/updates the sinitPHONE backend code on the server. Run ON THE SERVER as root from a copy of
# this backend/ directory (e.g. after: scp -r backend root@synitlabs.de:/root/sinitphone-backend):
#   bash tools/install.sh
# Code goes to /opt/sinitphone (outside the web root); the AGI script to Asterisk's agi-bin.
# Does NOT touch the database, the Asterisk dialplan/SIP config or the web API — see README.md.
set -euo pipefail
SRC="$(cd "$(dirname "$0")/.." && pwd)"
DEST=/opt/sinitphone

install -d -m 755 "$DEST"
for d in lib migrate tools sql asterisk; do
  rm -rf "${DEST:?}/$d"
  cp -R "$SRC/$d" "$DEST/$d"
done
find "$DEST" -type d -exec chmod 755 {} +
find "$DEST" -type f -exec chmod 644 {} +
chmod 755 "$DEST"/tools/*.sh

install -m 755 "$SRC/agi/sinitphone.php" /var/lib/asterisk/agi-bin/sinitphone.php

# Config readable by the AGI (runs as asterisk, without supplementary groups) and by Apache/php-fpm
# (www-data, which on this server is also in the asterisk group) — not by anyone else.
install -d -m 750 -o root -g asterisk /etc/sinitphone
if [[ ! -f /etc/sinitphone/config.php ]]; then
  install -m 640 -o root -g asterisk "$SRC/config.sample.php" /etc/sinitphone/config.php
  echo ">> Created /etc/sinitphone/config.php from the sample — fill in the passwords."
fi
chgrp asterisk /etc/sinitphone /etc/sinitphone/config.php
chmod 750 /etc/sinitphone; chmod 640 /etc/sinitphone/config.php
install -d -m 770 -o root -g www-data /var/lib/sinitphone

echo "Installed to $DEST and /var/lib/asterisk/agi-bin/sinitphone.php"
