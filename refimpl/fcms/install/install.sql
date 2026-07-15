-- FCMS module: WCPX — install-time schema
-- These tables live in the FusionCMS database (fusioncms), NOT the AC
-- characters DB (which has its own wcpx_imported_files ledger).

CREATE TABLE IF NOT EXISTS `wcpx_payment_intents` (
    `intent_token`         VARCHAR(64)   NOT NULL,
    `account_id`           INT UNSIGNED  NOT NULL,
    `file_bytes`           LONGBLOB      NOT NULL,
    `passphrase_encrypted` TEXT          NULL COMMENT 'AES-256-CBC encrypted, wiped after import',
    `preview_json`         MEDIUMTEXT    NULL COMMENT 'summary from mod /wcpx/v1/preview, cached for display',
    `status`               ENUM('previewed','pending','paid','imported','failed','expired') NOT NULL DEFAULT 'previewed',
    `stripe_session_id`    VARCHAR(128)  NULL,
    `new_character_id`     INT UNSIGNED  NULL,
    `last_error`           VARCHAR(500)  NULL,
    `created_at`           DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `expires_at`           DATETIME      NOT NULL COMMENT 'preview-based intents expire 15min after creation',
    `paid_at`              DATETIME      NULL,
    `imported_at`          DATETIME      NULL,
    `failed_at`            DATETIME      NULL,
    PRIMARY KEY (`intent_token`),
    KEY `idx_account_status` (`account_id`, `status`),
    KEY `idx_stripe_session` (`stripe_session_id`),
    KEY `idx_expires`        (`expires_at`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `wcpx_audit_log` (
    `id`         INT UNSIGNED   NOT NULL AUTO_INCREMENT,
    `account_id` INT UNSIGNED   NULL,
    `kind`       VARCHAR(16)    NOT NULL COMMENT 'export | preview | import | stripe | trust',
    `status`     VARCHAR(16)    NOT NULL COMMENT 'ok | fail | pending',
    `details`    TEXT           NULL,
    `created_at` DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_kind_created` (`kind`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
