# Réglages pfSense du site (Netgate 3100, pfSense Plus 26.07)

À appliquer après l'installation du serveur (voir `DEPLOIEMENT.md`). Les comptes locaux existants
(5 PC en pass-through MAC, comptes du User Manager) restent en place pendant la transition.

## 1. Tailscale

- VPN › Tailscale : connecté au même réseau Tailscale (tailnet) que le VPS.
- Notez l'adresse Tailscale du pfSense (100.x.y.z) : elle va dans SuperAdmin › Sites et intégrations › « Adresse Tailscale du routeur ».
- Aucune règle *Pass* sur le WAN : RADIUS et l'administration passent par Tailscale.

## 2. Serveur RADIUS (System › User Manager › Authentication Servers › Add)

| Réglage | Valeur |
|---|---|
| Type | RADIUS |
| Protocol | PAP |
| Hostname or IP | adresse **Tailscale du VPS** |
| Shared Secret | secret affiché dans SuperAdmin › Sites et intégrations (32 caractères) |
| Services offered | Authentication and Accounting |
| Authentication port | 1812 |
| Accounting port | 1813 |
| Authentication Timeout | 5 |
| RADIUS NAS IP Attribute | l'interface Tailscale |

## 3. Portail captif (Services › Captive Portal › zone `muss`)

| Réglage | Valeur |
|---|---|
| Authentication method | Use an Authentication backend |
| Authentication Server | le serveur RADIUS ci-dessus (+ Local Database pendant la transition) |
| Reauthenticate Users | **Coché** : suspension / expiration coupent la session en moins d'une minute |
| Send RADIUS accounting packets | Coché, Accounting updates : **Interim**, toutes les 5 min (300 s) |
| NAS Identifier | identique au **NAS-Identifier** du site dans la plateforme (ex. `muss-site1`) |
| RADIUS MAC address format | Default (`aa:bb:cc:dd:ee:ff`) |
| Per-user bandwidth restriction | Coché, débits par défaut **vides** (le débit vient de RADIUS) |
| Concurrent user logins | **Multiple** (la limite d'appareils par ticket est gérée par RADIUS) |
| Pass-through MAC Auto Entry | **Décoché** (sinon un ticket devient illimité) |
| Idle timeout | 15 minutes |
| Hard timeout | 1440 minutes (à valider : la durée RADIUS Session-Timeout doit l'emporter) |
| After authentication Redirection URL | `https://muss.digital/` |
| Enable HTTPS login | Coché, avec un certificat valide (nom de domaine du portail) |
| Portal page contents | `pfsense/portal.html` (après avoir remplacé PLATFORM_URL et NAS_ID) |
| Auth error page contents | le même `portal.html` (il affiche le message de refus) |
| Allowed Hostnames | domaine de la plateforme, domaines des API de paiement appelés par le navigateur, `wa.me` |

Vérification que le portail affiche bien le message de refus : tapez un faux code, le texte
« Ce code n'existe pas. Vérifiez-le ou contactez l'agence. » doit apparaître sous le champ.

## 4. Commandes de la plateforme (SSH par Tailscale)

1. System › Advanced › Admin Access › Secure Shell : activé, **clé seulement**, écoute limitée par le pare-feu à Tailscale.
2. Créez un utilisateur `muss-platform` (System › User Manager), sans accès à l'interface web, avec le privilège
   « User - System: Shell account access ».
3. Collez dans « Authorized SSH Keys » la clé publique générée sur le VPS (`/etc/muss-wifi/router_ed25519.pub`) en la préfixant :
   ```
   command="/usr/local/sbin/muss-cp",no-port-forwarding,no-X11-forwarding,no-agent-forwarding,no-pty ssh-ed25519 AAAA…
   ```
4. Copiez `pfsense/muss-cp` dans `/usr/local/sbin/muss-cp` (Diagnostics › Command Prompt › Upload), puis `chmod 755 /usr/local/sbin/muss-cp`.
   Vérifiez la variable `$ZONE` en haut du fichier (nom de la zone en minuscules).
5. Sur le VPS : `sudo -u www-data ssh -i /etc/muss-wifi/router_ed25519 -o UserKnownHostsFile=/etc/muss-wifi/known_hosts muss-platform@<ip-tailscale-pfsense> ping`
   doit répondre `{"ok":true,"message":"pong"}` (la 1re fois, acceptez l'empreinte : elle est enregistrée dans `/etc/muss-wifi/known_hosts`).
6. Dans le `.env` du VPS : `ROUTER_DRIVER=pfsense_ssh`.

⚠ Le script utilise des fonctions internes du portail captif : testez chaque bouton (Déconnecter, Bloquer,
Déconnecter tout le monde, Sauvegarder) sur le site avant la mise en service.

## 5. Tests de recette côté pfSense

- Ticket 1 h utilisé 30 min + 30 min → refusé à la 3e connexion avec « temps épuisé ».
- Ticket Journée → refusé 24 h après la 1re connexion.
- Ticket à 1 appareil → refusé sur un 2e appareil pendant qu'il est connecté sur le premier.
- Suspension depuis la plateforme → session coupée en moins de 2 min.
- « Ajouter 1 h » → la session continue au-delà de la fin prévue. Si pfSense ne relit pas la nouvelle durée
  à la réauthentification, il faut déconnecter le client après l'ajout (il retape son code) : à observer en test.
- Coupure Starlink de 20 min → aucun ticket bloqué en « déjà connecté » (tâche « Nettoyage des sessions »).
