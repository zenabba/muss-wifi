#!/usr/bin/env bash
# MUSS Wi-Fi — installation sur un VPS Ubuntu (22.04 ou 24.04), en root, depuis le dossier du projet :
#
#   sudo DOMAIN=wifi.exemple.com SUPERADMIN_EMAIL=vous@exemple.com bash deploy/install.sh
#
# Rejouable : ne recrée ni la base, ni les mots de passe, ni le .env s'ils existent déjà.
set -euo pipefail

DOMAIN="${DOMAIN:?Indiquez DOMAIN=wifi.exemple.com}"
SUPERADMIN_EMAIL="${SUPERADMIN_EMAIL:?Indiquez SUPERADMIN_EMAIL=...}"
SUPERADMIN_NAME="${SUPERADMIN_NAME:-zen}"
APP_DIR=/var/www/muss-wifi
ETC=/etc/muss-wifi
DB=muss_wifi
SRC="$(cd "$(dirname "$0")/.." && pwd)"
FR=/etc/freeradius/3.0

say() { printf '\n\033[1;32m==> %s\033[0m\n' "$*"; }
rand() { openssl rand -hex "$(( ${1:-32} / 2 ))"; }

[ "$(id -u)" -eq 0 ] || { echo "Lancez ce script en root (sudo)."; exit 1; }

say "Paquets"
export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get install -y -q nginx mariadb-server php-fpm php-cli php-mysql php-curl php-mbstring php-xml \
  freeradius freeradius-mysql freeradius-utils certbot python3-certbot-nginx ufw rsync openssl curl cron openssh-client
timedatectl set-timezone UTC

say "Tailscale"
if ! command -v tailscale >/dev/null; then
  curl -fsSL https://tailscale.com/install.sh | sh
fi
if ! tailscale ip -4 >/dev/null 2>&1; then
  echo "Connectez ce serveur au réseau Tailscale : lancez « tailscale up » dans un autre terminal, puis relancez ce script."
  exit 1
fi
TS_IP="$(tailscale ip -4 | head -1)"
echo "Adresse Tailscale du serveur : $TS_IP (à mettre dans pfSense comme serveur RADIUS)"

say "Code de l'application → $APP_DIR"
mkdir -p "$APP_DIR" "$ETC"
rsync -a --delete --exclude .git --exclude .env --exclude 'storage/logs/*' "$SRC/" "$APP_DIR/"
mkdir -p "$APP_DIR/storage/logs"
chown -R root:root "$APP_DIR"
chmod -R u=rwX,go=rX "$APP_DIR"
chown -R www-data:www-data "$APP_DIR/storage"
chmod -R u=rwX,g=rX,o= "$APP_DIR/storage"

say "Base de données"
[ -f "$ETC/db_app.pass" ] || rand 32 > "$ETC/db_app.pass"
[ -f "$ETC/db_radius.pass" ] || rand 32 > "$ETC/db_radius.pass"
[ -f "$ETC/backup.key" ] || rand 48 > "$ETC/backup.key"
chmod 600 "$ETC"/*.pass "$ETC/backup.key"
APP_PASS="$(cat "$ETC/db_app.pass")"
RAD_PASS="$(cat "$ETC/db_radius.pass")"

mysql -e "CREATE DATABASE IF NOT EXISTS $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
if ! mysql -N -e "SHOW TABLES FROM $DB LIKE 'radcheck'" | grep -q radcheck; then
  mysql "$DB" < "$FR/mods-config/sql/main/mysql/schema.sql"
fi
if ! mysql -N -e "SHOW TABLES FROM $DB LIKE 'tickets'" | grep -q tickets; then
  mysql "$DB" < "$APP_DIR/database/schema.sql"
fi

# Application : tous les droits de lecture/écriture, sauf sur le journal (INSERT + SELECT seulement).
mysql -e "CREATE USER IF NOT EXISTS 'muss_app'@'localhost' IDENTIFIED BY '$APP_PASS'; ALTER USER 'muss_app'@'localhost' IDENTIFIED BY '$APP_PASS';"
for T in $(mysql -N -e "SELECT table_name FROM information_schema.tables WHERE table_schema='$DB'"); do
  if [ "$T" = "activity_log" ]; then
    mysql -e "GRANT SELECT, INSERT ON $DB.$T TO 'muss_app'@'localhost';"
  else
    mysql -e "GRANT SELECT, INSERT, UPDATE, DELETE ON $DB.$T TO 'muss_app'@'localhost';"
  fi
done
# FreeRADIUS : lecture des tables RADIUS et des règles, écriture de l'accounting et des échecs.
mysql -e "CREATE USER IF NOT EXISTS 'muss_radius'@'localhost' IDENTIFIED BY '$RAD_PASS'; ALTER USER 'muss_radius'@'localhost' IDENTIFIED BY '$RAD_PASS';"
for T in radcheck radreply radgroupcheck radgroupreply radusergroup nas settings; do
  mysql -e "GRANT SELECT ON $DB.$T TO 'muss_radius'@'localhost';"
done
for T in radacct radpostauth; do
  mysql -e "GRANT SELECT, INSERT, UPDATE, DELETE ON $DB.$T TO 'muss_radius'@'localhost';"
done
mysql -e "GRANT SELECT, INSERT ON $DB.auth_failures TO 'muss_radius'@'localhost'; FLUSH PRIVILEGES;"

say "Fichier .env"
ENV="$APP_DIR/.env"
if [ ! -f "$ENV" ]; then
  KEY="$(php -r 'echo base64_encode(random_bytes(32));')"
  sed -e "s|^APP_URL=.*|APP_URL=https://$DOMAIN|" \
      -e "s|^APP_KEY=.*|APP_KEY=$KEY|" \
      -e "s|^DB_NAME=.*|DB_NAME=$DB|" \
      -e "s|^DB_USER=.*|DB_USER=muss_app|" \
      -e "s|^DB_PASS=.*|DB_PASS=$APP_PASS|" \
      -e "s|^SUPERADMIN_NAME=.*|SUPERADMIN_NAME=$SUPERADMIN_NAME|" \
      -e "s|^SUPERADMIN_EMAIL=.*|SUPERADMIN_EMAIL=$SUPERADMIN_EMAIL|" \
      "$APP_DIR/.env.example" > "$ENV"
  echo "# Phase de test (étapes 1 à 3) : mettre 1 pour autoriser les paiements simulés. JAMAIS en exploitation." >> "$ENV"
  echo "ALLOW_SIMULATED_PAYMENTS=0" >> "$ENV"
fi
chown root:www-data "$ENV"
chmod 640 "$ENV"

say "Données de départ (forfaits, SuperAdmin)"
runuser -u www-data -- php "$APP_DIR/bin/console.php" install --seed-only

say "FreeRADIUS"
sed -e "s|__RADIUS_DB_USER__|muss_radius|" -e "s|__RADIUS_DB_PASS__|$RAD_PASS|" -e "s|__RADIUS_DB_NAME__|$DB|" \
    "$APP_DIR/radius/mods-available/sql" > "$FR/mods-available/sql"
cp "$APP_DIR/radius/mods-available/sqlcounter" "$FR/mods-available/sqlcounter"
cp "$APP_DIR/radius/policy.d/muss" "$FR/policy.d/muss"
cp "$APP_DIR/radius/sites-available/muss" "$FR/sites-available/muss"
ln -sf ../mods-available/sql "$FR/mods-enabled/sql"
ln -sf ../mods-available/sqlcounter "$FR/mods-enabled/sqlcounter"
for m in expiration logintime pap preprocess attr_filter; do
  [ -e "$FR/mods-enabled/$m" ] || ln -sf "../mods-available/$m" "$FR/mods-enabled/$m"
done
# Modules d'authentification inutiles ici (EAP, LDAP…) : seuls ceux du serveur « muss » sont nécessaires.
rm -f "$FR/mods-enabled/eap"
rm -f "$FR/sites-enabled/default" "$FR/sites-enabled/inner-tunnel"
ln -sf ../sites-available/muss "$FR/sites-enabled/muss"
chown -R freerad:freerad "$FR/mods-available/sql" "$FR/mods-available/sqlcounter" "$FR/policy.d/muss" "$FR/sites-available/muss"
chmod 640 "$FR/mods-available/sql"
freeradius -CX >/tmp/freeradius-check.log 2>&1 || { echo "Configuration FreeRADIUS invalide, voir /tmp/freeradius-check.log"; tail -30 /tmp/freeradius-check.log; exit 1; }
systemctl enable --now freeradius
systemctl restart freeradius

say "nginx + HTTPS"
PHP_SOCK="$(ls /run/php/php*-fpm.sock | head -1)"
sed -e "s|__DOMAIN__|$DOMAIN|" -e "s|__PHP_SOCK__|$PHP_SOCK|" "$APP_DIR/deploy/nginx.conf" > /etc/nginx/sites-available/muss-wifi
ln -sf /etc/nginx/sites-available/muss-wifi /etc/nginx/sites-enabled/muss-wifi
rm -f /etc/nginx/sites-enabled/default
nginx -t && systemctl reload nginx
if [ ! -d "/etc/letsencrypt/live/$DOMAIN" ]; then
  certbot --nginx -d "$DOMAIN" --non-interactive --agree-tos -m "$SUPERADMIN_EMAIL" --redirect || \
    echo "Certificat non obtenu : vérifiez que $DOMAIN pointe vers ce serveur, puis : certbot --nginx -d $DOMAIN"
fi

say "Pare-feu : seuls SSH, HTTP(S) publics ; RADIUS uniquement par Tailscale"
ufw allow OpenSSH
ufw allow 80/tcp
ufw allow 443/tcp
ufw allow in on tailscale0 to any port 1812 proto udp
ufw allow in on tailscale0 to any port 1813 proto udp
ufw --force enable

say "Clé SSH pour les commandes vers pfSense"
if [ ! -f "$ETC/router_ed25519" ]; then
  ssh-keygen -t ed25519 -N '' -C muss-platform -f "$ETC/router_ed25519" >/dev/null
fi
touch "$ETC/known_hosts"
chown www-data:www-data "$ETC/router_ed25519" "$ETC/known_hosts"
chmod 600 "$ETC/router_ed25519"
chmod 644 "$ETC/known_hosts"

say "Tâches automatiques et sauvegarde"
crontab -u www-data "$APP_DIR/deploy/crontab"
install -m 755 "$APP_DIR/deploy/backup.sh" /etc/cron.daily/muss-wifi-backup
cat > /etc/logrotate.d/muss-wifi <<'EOF'
/var/www/muss-wifi/storage/logs/*.log {
    weekly
    rotate 8
    compress
    missingok
    notifempty
    copytruncate
    su www-data www-data
}
EOF

say "Terminé"
cat <<EOF

  Plateforme      : https://$DOMAIN/login
  RADIUS (pfSense): $TS_IP  ports 1812/1813
  Clé publique à coller dans pfSense (utilisateur muss-platform) :
    $(cat "$ETC/router_ed25519.pub")

  Étapes suivantes :
   1. Connectez-vous avec l'e-mail SuperAdmin et le mot de passe provisoire affiché plus haut (2FA demandée si REQUIRE_2FA=1).
   2. SuperAdmin > Sites et intégrations > Ajouter un site (NAS-Identifier + adresse Tailscale du pfSense),
      puis : systemctl restart freeradius
   3. Réglez pfSense : voir $APP_DIR/pfsense/REGLAGES.md
   4. Vérifications et test RADIUS : $APP_DIR/DEPLOIEMENT.md (section 7)
EOF
