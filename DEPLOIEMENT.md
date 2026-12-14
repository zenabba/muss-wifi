# Guide de déploiement — MUSS Wi-Fi

Ce guide s'adresse à la personne qui installe la plateforme sur le serveur et règle le routeur du site.
Il ne suppose aucune connaissance du code. Comptez **1 h pour le serveur** et **1 h pour le pfSense**.

En cas de doute sur une étape, arrêtez-vous et demandez : une erreur sur le portail captif coupe Internet
aux clients du site.

---

## Sommaire

1. [Ce que fait la plateforme](#1-ce-que-fait-la-plateforme)
2. [À obtenir du propriétaire avant de commencer](#2-à-obtenir-du-propriétaire-avant-de-commencer)
3. [Préparer le VPS](#3-préparer-le-vps)
4. [Installer la plateforme](#4-installer-la-plateforme)
5. [Premier passage dans la plateforme](#5-premier-passage-dans-la-plateforme)
6. [Régler le pfSense](#6-régler-le-pfsense)
7. [Vérifications avant de rendre la main](#7-vérifications-avant-de-rendre-la-main)
8. [Ce qui n'est pas encore actif](#8-ce-qui-nest-pas-encore-actif)
9. [Mises à jour, sauvegardes, restauration](#9-mises-à-jour-sauvegardes-restauration)
10. [Pannes fréquentes](#10-pannes-fréquentes)
11. [Règles de sécurité à respecter](#11-règles-de-sécurité-à-respecter)
12. [Où sont les choses sur le serveur](#12-où-sont-les-choses-sur-le-serveur)

---

## 1. Ce que fait la plateforme

```
 Téléphone du client ──Wi-Fi──► pfSense du site (portail captif)
                                   │  « ce code est-il valable ? »  (RADIUS, ports 1812/1813)
                                   ▼  par Tailscale (Starlink interdit les connexions entrantes)
                              VPS Ubuntu
                               ├─ FreeRADIUS  : accepte / refuse le code, compte le temps
                               ├─ MariaDB     : tickets, paiements, réglages
                               └─ nginx + PHP : portail d'achat, espace Admin, espace SuperAdmin (HTTPS)
```

- Le client achète un forfait (Orange Money / MTN MoMo) et reçoit un **code** (ex. `MUSS-7K4P-29QX`).
- Il tape ce code sur la page du portail captif ; le pfSense interroge FreeRADIUS sur le VPS.
- Les admins gèrent le site depuis `https://<domaine>/login`.

Tout est installé par **un seul script** : `deploy/install.sh`.

## 2. À obtenir du propriétaire avant de commencer

| Information | Exemple | Pourquoi |
|---|---|---|
| Accès root (ou sudo) au VPS | `ssh root@203.0.113.10` | installation |
| Version d'Ubuntu | 22.04 ou 24.04 | seules versions testées |
| Nom de domaine de la plateforme | `wifi.muss.digital` | certificat HTTPS (obligatoire pour se connecter) |
| Accès à la zone DNS du domaine | — | créer l'enregistrement A |
| E-mail du SuperAdmin | `prenom@exemple.com` | premier compte, avis Let's Encrypt |
| Accès au compte Tailscale | — | relier le VPS et le pfSense |
| Accès administrateur au pfSense | `https://192.168.1.1` | réglages du portail |
| Nom de la zone du portail captif | `muss` | réglages et script de commandes |

Ne demandez **aucun** mot de passe par e-mail ou messagerie en clair ; préférez une remise en main propre
ou un gestionnaire de mots de passe.

## 3. Préparer le VPS

1. **DNS** : créez un enregistrement **A** `wifi.muss.digital → IP publique du VPS`. Vérifiez depuis votre PC :
   ```bash
   nslookup wifi.muss.digital        # doit renvoyer l'IP du VPS
   ```
2. **Ports chez l'hébergeur** (pare-feu du fournisseur, s'il y en a un) : ouvrez **22, 80, 443** en entrée.
   N'ouvrez **pas** 1812/1813 ni 3306 : ils passent uniquement par Tailscale.
3. **Tailscale** sur le VPS :
   ```bash
   curl -fsSL https://tailscale.com/install.sh | sh
   sudo tailscale up            # ouvrez le lien affiché et validez avec le compte du propriétaire
   tailscale ip -4              # notez cette adresse (100.x.y.z) : c'est l'adresse RADIUS pour le pfSense
   ```
4. **Git** : `sudo apt-get install -y git`

## 4. Installer la plateforme

```bash
git clone https://github.com/zenabba/muss-wifi.git ~/muss-wifi
cd ~/muss-wifi
sudo DOMAIN=wifi.muss.digital SUPERADMIN_EMAIL=prenom@exemple.com bash deploy/install.sh
```

Le script dure 3 à 10 minutes. Il affiche des étapes vertes `==> …` et se termine par **« Terminé »** suivi
d'un récapitulatif. Il installe et règle :

- nginx, PHP, MariaDB (écoute locale uniquement), FreeRADIUS, certificat HTTPS (Let's Encrypt) ;
- le pare-feu Ubuntu (SSH, 80, 443 ouverts ; RADIUS seulement sur l'interface Tailscale) ;
- deux comptes MySQL à droits limités (l'application ne peut ni modifier ni supprimer le journal d'activité) ;
- les tâches automatiques (toutes les 1 à 15 min) et une sauvegarde chiffrée quotidienne ;
- une clé SSH dédiée pour les commandes vers le pfSense.

**Pendant l'installation, notez deux choses** :

1. La ligne `Mot de passe provisoire : ……` (sous « SuperAdmin créé ») : **elle n'est affichée qu'une fois.**
   Transmettez-la au propriétaire en main propre.
2. La **clé publique** affichée à la fin (`ssh-ed25519 AAAA… muss-platform`) : elle sert à l'étape 6.

Si le certificat HTTPS n'a pas pu être obtenu (message « Certificat non obtenu »), le DNS ne pointe pas
encore vers le VPS : attendez la propagation, puis `sudo certbot --nginx -d wifi.muss.digital`.

Le script peut être **relancé sans risque** : il ne recrée ni la base, ni les mots de passe, ni le `.env`.

## 5. Premier passage dans la plateforme

À faire avec le propriétaire (c'est lui qui configure la double authentification sur son téléphone).

1. Ouvrir `https://wifi.muss.digital/login`, se connecter avec l'e-mail et le mot de passe provisoire.
2. Scanner le QR code avec **Google Authenticator** ou **Authy**, saisir le code à 6 chiffres.
3. **Mon compte** (en bas du menu) : changer le mot de passe provisoire (10 caractères minimum).
4. **Forfaits par défaut** : mettre les **vrais prix** (ils sont à 100 F à l'installation).
   À faire **avant** de créer le site : chaque nouveau site reçoit une copie de ces forfaits.
5. **Sites et intégrations › Ajouter un site** :
   - Nom : ex. `MUSS Agence`
   - NAS-Identifier : ex. `muss-site1` (lettres, chiffres, tirets ; **le même** sera saisi dans pfSense)
   - Adresse Tailscale du routeur : l'adresse `100.x.y.z` du **pfSense** (pas celle du VPS)
   - Après enregistrement, **notez le secret RADIUS** affiché (32 caractères) : il va dans pfSense.
6. Sur le VPS : `sudo systemctl restart freeradius` (FreeRADIUS lit la liste des sites au démarrage).
7. **Admins › Nouvel admin** : nom, e-mail, **cocher le site**, choisir les droits. Un mot de passe
   provisoire s'affiche une seule fois : le remettre à l'admin. (Un admin sans site ne peut pas être créé.)
8. **Règles et réglages** : vérifier horaires d'ouverture, numéros WhatsApp, délais de paiement.

## 6. Régler le pfSense

Suivez **`pfsense/REGLAGES.md`**, dans l'ordre :

1. Tailscale sur le pfSense, même compte que le VPS.
2. Serveur RADIUS : adresse Tailscale **du VPS**, secret RADIUS du site, PAP, ports 1812/1813.
3. Portail captif : réglages du tableau (réauthentification, accounting toutes les 5 min, NAS Identifier…).
4. Page du portail : dans `pfsense/portal.html`, remplacez `PLATFORM_URL` et `NAS_ID`, puis téléversez-la
   comme *Portal page contents* **et** *Auth error page contents*.
5. Commandes SSH (déconnecter, bloquer, redémarrer) : utilisateur `muss-platform`, clé publique de l'étape 4,
   script `pfsense/muss-cp`. Puis, sur le VPS, dans `/var/www/muss-wifi/.env` : `ROUTER_DRIVER=pfsense_ssh`.

**Conseil** : gardez les anciens accès (comptes locaux, MAC autorisées des PC) actifs tant que les tests de
l'étape 7 ne sont pas tous bons.

## 7. Vérifications avant de rendre la main

### Sur le VPS

```bash
curl -s https://wifi.muss.digital/api/health          # → {"ok":true,...}
sudo systemctl status freeradius nginx mariadb --no-pager | grep Active   # → 3 × active (running)
sudo crontab -u www-data -l | grep -c cron.php        # → 6
sudo ls /var/backups/muss-wifi/                       # → un fichier .sql.gz.enc après la 1re nuit
```

Créer un code de test (remplacez `<id>` par le numéro d'un forfait du site) :
```bash
sudo mysql muss_wifi -e "SELECT id, name FROM plans WHERE site_id IS NOT NULL"
sudo runuser -u www-data -- php /var/www/muss-wifi/bin/console.php ticket:create <id>
```
Tester ce code directement contre FreeRADIUS (sans le pfSense) :
```bash
printf 'User-Name = "MUSSXXXXXXXX"\nUser-Password = "MUSSXXXXXXXX"\nNAS-Identifier = "muss-site1"\n' \
  | radclient -x 127.0.0.1 auth testing123
# → Access-Accept avec Session-Timeout. Un faux code → Access-Reject « Ce code n'existe pas… »
```
(Le code s'écrit **sans tirets** pour ce test : `MUSS-XXXX-XXXX` → `MUSSXXXXXXXX`.)

### Sur le site, avec un téléphone

| Test | Résultat attendu |
|---|---|
| Se connecter au Wi-Fi | la page du portail MUSS s'ouvre seule |
| Taper un faux code | « Ce code n'existe pas. Vérifiez-le ou contactez l'agence. » |
| Taper le code de test | accès à Internet |
| Même code sur un 2e téléphone | « Ce ticket est déjà connecté sur un autre appareil. » |
| Espace admin › Utilisateurs connectés | le téléphone apparaît (sous 5 min) |
| Bouton « Déconnecter » | le téléphone perd Internet (si l'étape 6.5 est faite) |
| Suspendre le ticket (SuperAdmin) | coupure en moins de 2 min |

Cochez aussi la liste de `pfsense/REGLAGES.md` § 5.

## 8. Ce qui n'est pas encore actif

| Fonction | État | Ce que voit le client |
|---|---|---|
| Paiement Orange Money / MTN MoMo | à brancher par le prestataire paiement (voir `README.md`) | « L'achat en ligne sera bientôt disponible » |
| Envoi des SMS | à brancher (`SMS_DRIVER=log` : écrits dans `storage/logs/sms.log`) | le code reste affiché à l'écran après paiement |
| Vente au comptoir (tickets imprimés) | prévue en V2 par le cahier des charges | — |

En attendant, les codes peuvent être créés par le SuperAdmin (**Tickets illimités**, **accès du personnel**)
ou en ligne de commande (`ticket:create`).

**Démonstration sans argent réel** : `ALLOW_SIMULATED_PAYMENTS=1` dans `/var/www/muss-wifi/.env` active un faux
opérateur (tout numéro est « payé » au bout de 8 s). **Il donne des tickets gratuits à n'importe qui** :
à n'utiliser que le temps d'une démonstration, puis remettre `0`.

Quand le prestataire a fini : dans `.env`, `PAYMENT_ORANGE_DRIVER=orange` / `PAYMENT_MTN_DRIVER=mtn` et les clés
fournies par les opérateurs ; `SMS_DRIVER=http` et les clés SMS. Aucun redémarrage n'est nécessaire.

## 9. Mises à jour, sauvegardes, restauration

**Mettre à jour le code** (nouvelle version poussée sur GitHub) :
```bash
cd ~/muss-wifi && git pull
sudo DOMAIN=wifi.muss.digital SUPERADMIN_EMAIL=prenom@exemple.com bash deploy/install.sh
```

**Sauvegardes** : chaque nuit dans `/var/backups/muss-wifi/`, chiffrées, gardées 30 jours.
**Copiez régulièrement ces fichiers hors du VPS**, ainsi que la clé `/etc/muss-wifi/backup.key`
(sans elle, les sauvegardes sont illisibles ; ne la stockez pas au même endroit que les sauvegardes).

**Restaurer** une sauvegarde (à tester une fois avant la mise en service) :
```bash
F=/var/backups/muss-wifi/muss_wifi-AAAAMMJJ-HHMM.sql.gz.enc
sudo openssl enc -d -aes-256-cbc -pbkdf2 -pass file:/etc/muss-wifi/backup.key -in "$F" | gunzip | sudo mysql muss_wifi
sudo systemctl restart freeradius
```

**Mot de passe d'un admin perdu** (y compris le SuperAdmin) :
```bash
sudo runuser -u www-data -- php /var/www/muss-wifi/bin/console.php admin:reset-password prenom@exemple.com
# ajouter --2fa si le téléphone avec l'application d'authentification est perdu
```

## 10. Pannes fréquentes

| Symptôme | Cause probable | Que faire |
|---|---|---|
| `https://…/login` ne répond pas | DNS, ports 80/443 fermés chez l'hébergeur | `nslookup`, pare-feu de l'hébergeur, `sudo systemctl status nginx` |
| « Formulaire expiré » à la connexion admin | site ouvert en `http://` | utiliser `https://` ; vérifier le certificat (`sudo certbot certificates`) |
| Tous les codes refusés sur le site | secret RADIUS ou NAS-Identifier différent entre pfSense et plateforme ; FreeRADIUS pas redémarré après la création du site | comparer les deux, puis `sudo systemctl restart freeradius` |
| « Ce code n'est pas valable sur ce site » | NAS-Identifier du pfSense ≠ celui du site | corriger dans pfSense (portail captif › NAS Identifier) |
| Le pfSense n'obtient aucune réponse RADIUS | Tailscale coupé d'un côté | `tailscale status` sur le VPS ; état Tailscale dans pfSense |
| Alerte « Routeur hors ligne » | Starlink ou Tailscale coupé, pfSense éteint | vérifier sur place ; les sessions se nettoient seules au retour |
| « Ce ticket est déjà connecté… » alors que le client est parti | session restée ouverte (coupure) | attendre 10 min (nettoyage automatique) ou « Déconnecter » |
| Comprendre un refus précis | — | `sudo systemctl stop freeradius && sudo freeradius -X`, refaire l'essai, lire, Ctrl+C, `sudo systemctl start freeradius` |
| Erreur dans une page de la plateforme | — | `sudo tail -50 /var/www/muss-wifi/storage/logs/php-error.log` |

## 11. Règles de sécurité à respecter

- Le fichier **`.env`** du serveur contient les secrets : ne jamais le copier dans Git, un e-mail ou un chat.
- Ne jamais ouvrir **1812/1813** (RADIUS) ni **3306** (MySQL) sur Internet : uniquement Tailscale / local.
- La double authentification (`REQUIRE_2FA=1`) est **obligatoire** en exploitation (cahier des charges).
- `ALLOW_SIMULATED_PAYMENTS` doit rester à **0** dès que le Wi-Fi est ouvert au public.
- Le journal d'activité ne doit jamais être modifié ni vidé (le compte MySQL de l'application ne le peut pas).
- La clé SSH `/etc/muss-wifi/router_ed25519` ne doit pas quitter le serveur.

### Remise au propriétaire

- [ ] Mot de passe provisoire SuperAdmin remis en main propre, 2FA configurée sur **son** téléphone
- [ ] Mot de passe provisoire changé
- [ ] Vrais prix des forfaits saisis
- [ ] Tests de l'étape 7 tous bons
- [ ] Une restauration de sauvegarde testée
- [ ] Emplacement de `/etc/muss-wifi/backup.key` (copie hors serveur) connu du propriétaire
- [ ] Anciens accès du pfSense retirés (ou planifiés) une fois la plateforme validée

## 12. Où sont les choses sur le serveur

| Quoi | Où |
|---|---|
| Code (copie installée) | `/var/www/muss-wifi` (le dossier `~/muss-wifi` ne sert qu'aux mises à jour) |
| Secrets (`.env`) | `/var/www/muss-wifi/.env` (root + www-data seulement) |
| Mots de passe MySQL, clé de sauvegarde, clé SSH | `/etc/muss-wifi/` |
| Sauvegardes | `/var/backups/muss-wifi/` |
| Logs de l'application | `/var/www/muss-wifi/storage/logs/` (`php-error.log`, `cron.log`, `sms.log`) |
| Configuration FreeRADIUS | `/etc/freeradius/3.0/` (`sites-enabled/muss`, `policy.d/muss`, `mods-available/sql`) |
| Site nginx | `/etc/nginx/sites-available/muss-wifi` |
| Tâches automatiques | `sudo crontab -u www-data -l` |
| Commandes utiles | `php bin/console.php` sans argument (liste) |
