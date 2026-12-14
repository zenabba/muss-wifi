-- MUSS Wi-Fi — tables métier.
-- Les tables FreeRADIUS (radcheck, radreply, radgroupcheck, radgroupreply, radusergroup,
-- radacct, radpostauth, nas) sont créées à partir du schéma livré avec FreeRADIUS
-- (voir deploy/install.sh), ou de database/radius-dev.sql en développement.
-- Toutes les dates sont en UTC.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS sites (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name            VARCHAR(80)  NOT NULL,
  city            VARCHAR(80)  NOT NULL DEFAULT '',
  nas_identifier  VARCHAR(64)  NOT NULL COMMENT 'NAS-Identifier envoyé par le pfSense du site',
  router_ip       VARCHAR(45)  NULL COMMENT 'Adresse Tailscale du pfSense',
  radius_secret   TEXT         NULL COMMENT 'Chiffré (App\\Core\\Crypto)',
  is_online       TINYINT(1)   NOT NULL DEFAULT 0,
  last_seen_at    DATETIME     NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_sites_nas (nas_identifier)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Règles métier modifiables depuis l'interface. site_id = 0 : valeur globale.
CREATE TABLE IF NOT EXISTS settings (
  site_id     INT UNSIGNED NOT NULL DEFAULT 0,
  `key`       VARCHAR(64)  NOT NULL,
  value       TEXT         NOT NULL COMMENT 'JSON',
  updated_by  INT UNSIGNED NULL,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (site_id, `key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Forfaits. site_id NULL = grille « Forfaits par défaut » copiée à la création d'un site.
CREATE TABLE IF NOT EXISTS plans (
  id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  site_id           INT UNSIGNED NULL,
  name              VARCHAR(30)  NOT NULL,
  price             INT UNSIGNED NOT NULL,
  duration_minutes  INT UNSIGNED NOT NULL,
  count_mode        ENUM('consumed','fixed') NOT NULL COMMENT 'consumed = temps consommé, fixed = durée fixe depuis la 1re connexion',
  use_within_days   SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  devices           TINYINT UNSIGNED NOT NULL DEFAULT 1,
  hours_start       TIME NULL COMMENT 'NULL = toute la journée',
  hours_end         TIME NULL,
  rate_down_kbps    INT UNSIGNED NULL,
  rate_up_kbps      INT UNSIGNED NULL,
  volume_mb         INT UNSIGNED NULL,
  sold_on_portal    TINYINT(1)   NOT NULL DEFAULT 1,
  sort_order        SMALLINT     NOT NULL DEFAULT 0,
  radius_group      VARCHAR(64)  NULL,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_plans_site_name (site_id, name),
  UNIQUE KEY uq_plans_group (radius_group),
  CONSTRAINT fk_plans_site FOREIGN KEY (site_id) REFERENCES sites(id),
  CONSTRAINT ck_plans_price CHECK (price > 0),
  CONSTRAINT ck_plans_duration CHECK (duration_minutes > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admins (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name            VARCHAR(80)  NOT NULL,
  email           VARCHAR(190) NOT NULL,
  phone           VARCHAR(20)  NULL,
  role            ENUM('admin','superadmin') NOT NULL DEFAULT 'admin',
  password_hash   VARCHAR(255) NOT NULL,
  totp_secret     TEXT         NULL COMMENT 'Chiffré',
  totp_enabled    TINYINT(1)   NOT NULL DEFAULT 0,
  permissions     JSON         NULL,
  active          TINYINT(1)   NOT NULL DEFAULT 1,
  failed_logins   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  locked_until    DATETIME     NULL,
  last_login_at   DATETIME     NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_admins_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_sites (
  admin_id  INT UNSIGNED NOT NULL,
  site_id   INT UNSIGNED NOT NULL,
  PRIMARY KEY (admin_id, site_id),
  CONSTRAINT fk_as_admin FOREIGN KEY (admin_id) REFERENCES admins(id),
  CONSTRAINT fk_as_site  FOREIGN KEY (site_id)  REFERENCES sites(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS payments (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  site_id             INT UNSIGNED NOT NULL,
  reference           VARCHAR(40)  NOT NULL COMMENT 'Référence interne, aléatoire (sert aussi au suivi par le portail)',
  operator            ENUM('orange','mtn') NOT NULL,
  operator_reference  VARCHAR(100) NULL,
  phone               VARCHAR(20)  NOT NULL COMMENT 'Format 2376XXXXXXXX',
  plan_id             INT UNSIGNED NOT NULL,
  amount              INT UNSIGNED NOT NULL,
  confirmed_amount    INT UNSIGNED NULL,
  status              ENUM('initiated','pending','paid','failed','expired','refunded','to_verify') NOT NULL DEFAULT 'initiated',
  failure_reason      ENUM('refused','insufficient_funds','timeout','cancelled','technical') NULL,
  review_reason       VARCHAR(40)  NULL COMMENT 'Non NULL = apparaît dans « Paiements à vérifier »',
  reviewed_at         DATETIME     NULL,
  reviewed_by         INT UNSIGNED NULL,
  ticket_id           BIGINT UNSIGNED NULL,
  check_count         SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  last_checked_at     DATETIME     NULL,
  client_ip           VARCHAR(45)  NULL,
  created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  paid_at             DATETIME     NULL,
  UNIQUE KEY uq_payments_ref (reference),
  UNIQUE KEY uq_payments_opref (operator, operator_reference),
  KEY ix_payments_site_status (site_id, status, created_at),
  KEY ix_payments_phone (phone),
  KEY ix_payments_review (review_reason, reviewed_at),
  CONSTRAINT fk_pay_site FOREIGN KEY (site_id) REFERENCES sites(id),
  CONSTRAINT fk_pay_plan FOREIGN KEY (plan_id) REFERENCES plans(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tickets (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  site_id           INT UNSIGNED NOT NULL COMMENT 'Site d''émission',
  code              VARCHAR(20)  NOT NULL COMMENT 'Forme canonique sans tirets, ex. MUSS7K4P29QX = User-Name RADIUS',
  type              ENUM('sold','unlimited','staff') NOT NULL,
  plan_id           INT UNSIGNED NULL,
  payment_id        BIGINT UNSIGNED NULL,
  price             INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Copié à la vente',
  duration_minutes  INT UNSIGNED NULL COMMENT 'Copié à la vente / NULL = sans limite',
  count_mode        ENUM('consumed','fixed') NULL,
  added_minutes     INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Temps ajouté par un admin',
  devices           TINYINT UNSIGNED NOT NULL DEFAULT 1,
  phone             VARCHAR(20)  NULL,
  status            ENUM('active','suspended','expired','refunded','archived') NOT NULL DEFAULT 'active'
                    COMMENT 'État administratif / l''état affiché (non utilisé, actif, épuisé) est calculé avec radacct',
  status_reason     VARCHAR(160) NULL,
  issued_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  use_before        DATETIME     NULL COMMENT 'Date limite de 1re connexion',
  first_login_at    DATETIME     NULL,
  expires_at        DATETIME     NULL COMMENT 'Durée fixe : 1re connexion + durée / illimité : date de fin',
  beneficiary       VARCHAR(80)  NULL,
  reason            VARCHAR(80)  NULL COMMENT 'Motif (ticket illimité)',
  owner_admin_id    INT UNSIGNED NULL COMMENT 'Accès personnel : admin propriétaire',
  allowed_sites     JSON         NULL COMMENT 'NULL = site d''émission seulement / [] = tous les sites / [1,2] = liste',
  all_hours         TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = ignore les heures d''ouverture',
  rate_down_kbps    INT UNSIGNED NULL,
  rate_up_kbps      INT UNSIGNED NULL,
  volume_mb         INT UNSIGNED NULL,
  created_by        INT UNSIGNED NULL,
  updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_tickets_code (code),
  UNIQUE KEY uq_tickets_payment (payment_id),
  KEY ix_tickets_site_type (site_id, type, status),
  KEY ix_tickets_phone (phone),
  CONSTRAINT fk_tk_site FOREIGN KEY (site_id) REFERENCES sites(id),
  CONSTRAINT fk_tk_plan FOREIGN KEY (plan_id) REFERENCES plans(id),
  CONSTRAINT fk_tk_payment FOREIGN KEY (payment_id) REFERENCES payments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE payments ADD CONSTRAINT fk_pay_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id);

CREATE TABLE IF NOT EXISTS payment_events (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  payment_id    BIGINT UNSIGNED NULL,
  operator      VARCHAR(20)  NOT NULL,
  direction     ENUM('out','in') NOT NULL COMMENT 'out = appel vers l''opérateur, in = callback reçu',
  kind          VARCHAR(30)  NOT NULL,
  http_status   SMALLINT     NULL,
  request_body  MEDIUMTEXT   NULL,
  response_body MEDIUMTEXT   NULL,
  remote_ip     VARCHAR(45)  NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_pe_payment (payment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sms_messages (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  site_id           INT UNSIGNED NOT NULL,
  ticket_id         BIGINT UNSIGNED NULL,
  phone             VARCHAR(20)  NOT NULL,
  body              VARCHAR(480) NOT NULL,
  idempotency_key   VARCHAR(80)  NULL COMMENT 'Empêche un double envoi (ex. ticket:12:initial)',
  status            ENUM('pending','sent','failed','gave_up') NOT NULL DEFAULT 'pending',
  attempts          TINYINT UNSIGNED NOT NULL DEFAULT 0,
  provider_id       VARCHAR(100) NULL,
  provider_response TEXT         NULL,
  last_attempt_at   DATETIME     NULL,
  created_by        INT UNSIGNED NULL,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_sms_idem (idempotency_key),
  KEY ix_sms_ticket (ticket_id),
  KEY ix_sms_status (status, last_attempt_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS blocked_devices (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  site_id     INT UNSIGNED NOT NULL,
  mac         CHAR(17)     NOT NULL COMMENT 'aa:bb:cc:dd:ee:ff',
  reason      VARCHAR(160) NULL,
  admin_id    INT UNSIGNED NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_blocked (site_id, mac)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Journal : l'utilisateur MySQL de l'application n'a que INSERT/SELECT sur cette table.
CREATE TABLE IF NOT EXISTS activity_log (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  site_id     INT UNSIGNED NULL,
  actor_id    INT UNSIGNED NULL,
  actor_label VARCHAR(80)  NOT NULL,
  category    ENUM('Admins','Tickets','Forfaits','Clients','Connexion','Paiements','Réglages','Système') NOT NULL,
  action      VARCHAR(255) NOT NULL,
  target      VARCHAR(120) NULL,
  KEY ix_log_date (created_at),
  KEY ix_log_site_cat (site_id, category, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS refunds (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  payment_id       BIGINT UNSIGNED NOT NULL,
  request_reason   VARCHAR(255) NOT NULL,
  requested_by     INT UNSIGNED NULL,
  decision         ENUM('pending','accepted','refused') NOT NULL DEFAULT 'pending',
  decision_reason  VARCHAR(255) NULL,
  decided_by       INT UNSIGNED NULL,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  decided_at       DATETIME     NULL,
  UNIQUE KEY uq_refund_payment (payment_id),
  CONSTRAINT fk_ref_payment FOREIGN KEY (payment_id) REFERENCES payments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Échecs de code par appareil (alimenté par FreeRADIUS, voir radius/policy.d/muss).
CREATE TABLE IF NOT EXISTS auth_failures (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mac         VARCHAR(50)  NOT NULL,
  username    VARCHAR(64)  NOT NULL DEFAULT '',
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_af_mac (mac, created_at)
) ENGINE=InnoDB;

-- Limites de fréquence côté plateforme (connexion admin, recherche par numéro, paiements).
CREATE TABLE IF NOT EXISTS rate_hits (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  bucket      VARCHAR(120) NOT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_rate (bucket, created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS cron_runs (
  task              VARCHAR(40) PRIMARY KEY,
  last_started_at   DATETIME     NULL,
  last_finished_at  DATETIME     NULL,
  last_status       ENUM('ok','error','running') NULL,
  last_message      TEXT         NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS alerts (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  site_id      INT UNSIGNED NULL,
  kind         VARCHAR(40)  NOT NULL,
  message      VARCHAR(255) NOT NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  resolved_at  DATETIME     NULL,
  KEY ix_alerts_open (resolved_at, kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Débit par appareil lu sur pfSense (rafraîchi toutes les 30 s).
CREATE TABLE IF NOT EXISTS device_stats (
  site_id        INT UNSIGNED NOT NULL,
  mac            VARCHAR(17)  NOT NULL,
  ip             VARCHAR(45)  NULL,
  rate_down_bps  BIGINT UNSIGNED NOT NULL DEFAULT 0,
  rate_up_bps    BIGINT UNSIGNED NOT NULL DEFAULT 0,
  updated_at     DATETIME     NOT NULL,
  PRIMARY KEY (site_id, mac)
) ENGINE=InnoDB;

-- Agrégats pour les courbes (tâche « statistiques », toutes les 15 min).
CREATE TABLE IF NOT EXISTS stats_snapshots (
  site_id         INT UNSIGNED NOT NULL,
  taken_at        DATETIME     NOT NULL,
  online_count    INT UNSIGNED NOT NULL DEFAULT 0,
  sales_amount    INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Ventes du jour à cet instant',
  tickets_sold    INT UNSIGNED NOT NULL DEFAULT 0,
  bandwidth_bps   BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (site_id, taken_at)
) ENGINE=InnoDB;
