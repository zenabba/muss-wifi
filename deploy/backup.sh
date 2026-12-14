#!/usr/bin/env bash
# MUSS Wi-Fi — sauvegarde chiffrée quotidienne de la base, conservée 30 jours.
# Installé dans /etc/cron.daily/muss-wifi-backup par install.sh.
# Restauration (à tester avant la mise en production, cf. cahier des charges) :
#   openssl enc -d -aes-256-cbc -pbkdf2 -pass file:/etc/muss-wifi/backup.key -in FICHIER.sql.gz.enc | gunzip | mysql muss_wifi
set -euo pipefail

DB=muss_wifi
DIR=/var/backups/muss-wifi
KEY=/etc/muss-wifi/backup.key
mkdir -p "$DIR"
chmod 700 "$DIR"

FILE="$DIR/$DB-$(date -u +%Y%m%d-%H%M).sql.gz.enc"
mysqldump --single-transaction --routines --triggers "$DB" \
  | gzip -9 \
  | openssl enc -aes-256-cbc -pbkdf2 -salt -pass "file:$KEY" -out "$FILE"
chmod 600 "$FILE"

find "$DIR" -name "$DB-*.sql.gz.enc" -mtime +30 -delete
