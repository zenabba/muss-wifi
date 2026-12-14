# muss-wifi

Monétisation du Wi-Fi MUSS Digital : vente de tickets payés par Orange Money / MTN MoMo,
codes validés par FreeRADIUS pour le portail captif pfSense.

## Organisation

| Dossier | Contenu |
|---|---|
| `app/Core` | socle : configuration, base, sessions, sécurité (CSRF, 2FA, limites), affichage |
| `app/Domain` | règles métier : forfaits, tickets, réglages modifiables, synchronisation RADIUS, tâches automatiques |
| `app/Payments` | module de paiement (interface `PaymentProvider` + opérateurs) |
| `app/Sms` | module SMS (interface `SmsProvider` + fournisseurs) |
| `app/RouterControl` | commandes vers pfSense (SSH) |
| `app/Http/Controllers`, `views` | portail client, espace Admin, espace SuperAdmin |
| `radius/` | configuration FreeRADIUS 3 |
| `pfsense/` | page du portail, script de commandes, réglages à faire (`REGLAGES.md`) |
| `deploy/` | installation Ubuntu, nginx, tâches cron, sauvegarde |
| `database/schema.sql` | tables métier |

Toutes les règles du cahier des charges (heures d'ouverture, essais de code, droits des admins,
délais de paiement, SMS, débits…) sont modifiables dans **SuperAdmin › Règles**, globalement ou par site.

## À compléter par le prestataire paiement / SMS

- `app/Payments/Providers/OrangeMoneyProvider.php` : à écrire (instructions dans `PaymentProvider.php`).
- `app/Payments/Providers/MtnMomoProvider.php` : squelette « Collection / requesttopay » non testé.
- `app/Sms/Providers/HttpSmsProvider.php` : à écrire.

Activation par le `.env` : `PAYMENT_ORANGE_DRIVER=orange`, `PAYMENT_MTN_DRIVER=mtn`, `SMS_DRIVER=http`.
Tant que ce n'est pas fait, le mode simulé permet de tout tester (voir ci-dessous).

## Développement local (XAMPP)

```bash
cp .env.example .env               # APP_ENV=local, base muss_wifi_dev
php bin/console.php key:generate   # copier la clé dans APP_KEY
php bin/console.php install --dev  # tables + forfaits + SuperAdmin (mot de passe provisoire affiché)
php bin/console.php site:create "Site 1" muss-site1 100.64.0.10
php -S 127.0.0.1:8089 -t public public/index.php
```

- Portail : http://127.0.0.1:8089/ · Admin : http://127.0.0.1:8089/login
- Paiements simulés (selon les 2 derniers chiffres du numéro) : `…00` refusé, `…11` solde insuffisant,
  `…22` sans réponse, `…33` mauvais montant, autre → payé après 8 s. Page `/dev/payments` pour forcer un résultat.
- SMS : écrits dans `storage/logs/sms.log`.
- Tâches automatiques : `php bin/cron.php all`.

## Mise en production (VPS Ubuntu)

**Guide complet pour la personne qui déploie : [`DEPLOIEMENT.md`](DEPLOIEMENT.md)** (prérequis, étapes, vérifications, pannes fréquentes).

```bash
sudo DOMAIN=wifi.exemple.com SUPERADMIN_EMAIL=... bash deploy/install.sh
```

Le script installe nginx, PHP, MariaDB, FreeRADIUS, le certificat HTTPS, le pare-feu (RADIUS uniquement
par Tailscale), les tâches automatiques et la sauvegarde chiffrée quotidienne. Il crée deux comptes MySQL
(application : pas de modification ni de suppression possible du journal ; FreeRADIUS : accès limité).
Ensuite : [`pfsense/REGLAGES.md`](pfsense/REGLAGES.md).

Les secrets (clés API, secret RADIUS, clé SSH) restent dans `/var/www/muss-wifi/.env` et `/etc/muss-wifi/`,
jamais dans Git.
