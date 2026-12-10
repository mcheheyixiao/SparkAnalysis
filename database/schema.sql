-- Spark AI Analyzer - MySQL 8 Schema
-- Charset: utf8mb4 / Collation: utf8mb4_unicode_ci

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `admin_users` (
  `id` CHAR(36) NOT NULL,
  `username` VARCHAR(64) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `role` VARCHAR(32) NOT NULL DEFAULT 'admin',
  `enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `last_login_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_admin_users_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_settings` (
  `id` CHAR(36) NOT NULL,
  `provider` VARCHAR(32) NOT NULL DEFAULT 'deepseek',
  `base_url` VARCHAR(512) NOT NULL,
  `api_key_encrypted` TEXT NOT NULL,
  `model` VARCHAR(128) NOT NULL,
  `temperature` DECIMAL(4,2) NOT NULL DEFAULT 0.30,
  `max_tokens` INT NOT NULL DEFAULT 4096,
  `timeout_ms` INT NOT NULL DEFAULT 60000,
  `enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `prompt_templates` (
  `id` CHAR(36) NOT NULL,
  `name` VARCHAR(128) NOT NULL,
  `type` VARCHAR(32) NOT NULL,
  `content` LONGTEXT NOT NULL,
  `is_default` TINYINT(1) NOT NULL DEFAULT 0,
  `version` INT NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_prompt_templates_type_default` (`type`, `is_default`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `system_settings` (
  `id` CHAR(36) NOT NULL,
  `setting_key` VARCHAR(128) NOT NULL,
  `setting_value` TEXT NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_system_settings_key` (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `spark_reports` (
  `id` CHAR(36) NOT NULL,
  `spark_code` VARCHAR(128) NOT NULL,
  `spark_url` VARCHAR(512) NOT NULL,
  `report_type` VARCHAR(32) NOT NULL DEFAULT 'unknown',
  `status` VARCHAR(32) NOT NULL DEFAULT 'pending',
  `progress` INT NOT NULL DEFAULT 0,
  `stage` VARCHAR(64) NULL DEFAULT NULL,
  `platform` VARCHAR(64) NULL DEFAULT NULL,
  `minecraft_version` VARCHAR(32) NULL DEFAULT NULL,
  `spark_version` VARCHAR(32) NULL DEFAULT NULL,
  `server_brand` VARCHAR(128) NULL DEFAULT NULL,
  `duration_seconds` INT NULL DEFAULT NULL,
  `raw_metadata_json` LONGTEXT NULL,
  `normalized_json` LONGTEXT NULL,
  `rule_analysis_json` LONGTEXT NULL,
  `error_code` VARCHAR(64) NULL DEFAULT NULL,
  `error_message` VARCHAR(512) NULL DEFAULT NULL,
  `error_detail_json` TEXT NULL,
  `client_ip_hash` VARCHAR(128) NOT NULL,
  `started_at` DATETIME NULL DEFAULT NULL,
  `completed_at` DATETIME NULL DEFAULT NULL,
  `locked_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `expires_at` DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_spark_reports_code` (`spark_code`),
  KEY `idx_spark_reports_code_status_created` (`spark_code`, `status`, `created_at`),
  KEY `idx_spark_reports_status` (`status`),
  KEY `idx_spark_reports_ip_created` (`client_ip_hash`, `created_at`),
  KEY `idx_spark_reports_expires_at` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `analysis_results` (
  `id` CHAR(36) NOT NULL,
  `report_id` CHAR(36) NOT NULL,
  `severity` VARCHAR(32) NULL DEFAULT NULL,
  `summary` VARCHAR(512) NULL DEFAULT NULL,
  `ai_result_json` LONGTEXT NULL,
  `markdown_report` LONGTEXT NULL,
  `is_fallback` TINYINT(1) NOT NULL DEFAULT 0,
  `model` VARCHAR(128) NULL DEFAULT NULL,
  `prompt_template_id` VARCHAR(64) NULL DEFAULT NULL,
  `prompt_version` INT NULL DEFAULT NULL,
  `input_tokens` INT NULL DEFAULT NULL,
  `output_tokens` INT NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_analysis_results_report_id` (`report_id`),
  CONSTRAINT `fk_analysis_results_report`
    FOREIGN KEY (`report_id`) REFERENCES `spark_reports` (`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `system_logs` (
  `id` CHAR(36) NOT NULL,
  `level` VARCHAR(16) NOT NULL,
  `module` VARCHAR(64) NOT NULL,
  `message` TEXT NOT NULL,
  `context_json` TEXT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_system_logs_level_created` (`level`, `created_at`),
  KEY `idx_system_logs_module_created` (`module`, `created_at`),
  KEY `idx_system_logs_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `admin_audit_logs` (
  `id` CHAR(36) NOT NULL,
  `admin_user_id` CHAR(36) NOT NULL,
  `action` VARCHAR(64) NOT NULL,
  `target_type` VARCHAR(64) NULL DEFAULT NULL,
  `target_id` VARCHAR(64) NULL DEFAULT NULL,
  `detail_json` TEXT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_admin_audit_user_created` (`admin_user_id`, `created_at`),
  KEY `idx_admin_audit_action_created` (`action`, `created_at`),
  CONSTRAINT `fk_admin_audit_user`
    FOREIGN KEY (`admin_user_id`) REFERENCES `admin_users` (`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rate_limits` (
  `rate_key` VARCHAR(191) NOT NULL,
  `hit_count` INT UNSIGNED NOT NULL DEFAULT 1,
  `window_start` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`rate_key`),
  KEY `idx_rate_limits_window` (`window_start`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
