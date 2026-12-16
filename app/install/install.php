<?php
// install.php

// 1. Učitavanje konfiguracije i autoloadera
// Pretpostavka je da se ovaj fajl poziva iz konteksta gde je ROOT_PATH definisan
if (!defined('ROOT_PATH')) {
    // Ako nije, definišemo ga na osnovu lokacije ovog fajla
    define('ROOT_PATH', dirname(__DIR__, 2) . '/');
}
require_once ROOT_PATH . 'vendor/autoload.php';
require_once ROOT_PATH . 'config.php';

use App\Models\Database;
use App\Support\BigCommerceStoreSchema;
use App\Support\MigrationRunner;

// Funkcija za prikaz poruka
function message($text, $type = 'info') {
    // Jednostavan ispis za sada, može se proširiti za CLI boje ili HTML
    echo "[$type] $text\n";
}

message("--- Starting Database Installation/Update ---", 'info');

try {
    // 2. Konekcija na bazu
    $db = Database::getInstance();
    message("✓ Successfully connected to the database.", 'success');

    // 3. SQL za kreiranje tabela (preuzeto iz glavnog install.php fajla)
    $sqlStatements = [
        // Tabela za prodavnice
        "CREATE TABLE IF NOT EXISTS `bigcommerce_stores` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `store_hash` VARCHAR(255) NOT NULL UNIQUE,
            `access_token` TEXT NOT NULL,
            `context` VARCHAR(255) NOT NULL,
            `scope` TEXT,
            `user_id` VARCHAR(255) NULL,
            `user_email` VARCHAR(255) NULL,
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            `installed_at` DATETIME NOT NULL,
            `last_accessed` DATETIME NULL,
            `enable_omnibus` TINYINT(1) NOT NULL DEFAULT 0,
            `currency` VARCHAR(10) NOT NULL DEFAULT 'USD',
            `settings` JSON NULL,
            `updated_at` DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

        // Tabela za keširanje proizvoda
        "CREATE TABLE IF NOT EXISTS `products_cache` (
            `id` VARCHAR(255) PRIMARY KEY,
            `store_hash` VARCHAR(255) NOT NULL,
            `type` ENUM('product','variant') NOT NULL DEFAULT 'product',
            `product_id` INT UNSIGNED NOT NULL,
            `variant_id` INT UNSIGNED NULL,
            `name` VARCHAR(255) NULL,
            `sku` VARCHAR(255) NULL,
            `price` DECIMAL(20, 4) NOT NULL DEFAULT 0.0000,
            `sale_price` DECIMAL(20, 4) NULL,
            `price_inherited` TINYINT(1) NULL,
            `variant_roster_verified` TINYINT(1) NOT NULL DEFAULT 1,
            `cost_price` DECIMAL(20, 4) NULL,
            `retail_price` DECIMAL(20, 4) NULL,
            `tax_class_id` INT UNSIGNED NULL,
            `tax_rate` DECIMAL(10, 4) NULL,
            `weight` DECIMAL(20, 4) NULL,
            `inventory_level` INT NOT NULL DEFAULT 0,
            `inventory_warning_level` INT NOT NULL DEFAULT 0,
            `brand_id` INT UNSIGNED NULL,
            `brand_name` VARCHAR(255) NULL,
            `categories` JSON NULL,
            `is_visible` TINYINT(1) NOT NULL DEFAULT 1,
            `is_featured` TINYINT(1) NOT NULL DEFAULT 0,
            `availability` VARCHAR(50) NULL,
            `condition` VARCHAR(50) NULL,
            `option_values` JSON NULL,
            `date_created` DATETIME NULL,
            `date_modified` DATETIME NULL,
            `custom_fields` JSON NULL,
            `images` JSON NULL,
            `cached_at` DATETIME NOT NULL,
            UNIQUE KEY `store_product_variant` (`store_hash`, `product_id`, `variant_id`),
            INDEX `idx_store_hash` (`store_hash`),
            INDEX `idx_type` (`type`),
            INDEX `idx_brand_id` (`brand_id`),
            INDEX `idx_sku` (`sku`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

        "CREATE TABLE IF NOT EXISTS `product_custom_field_index` (
            `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
            `store_hash` VARCHAR(255) NOT NULL,
            `product_id` INT UNSIGNED NOT NULL,
            `field_name` VARCHAR(255) NOT NULL,
            `field_value` VARCHAR(255) NOT NULL,
            UNIQUE KEY `uniq_store_product_field_value` (`store_hash`, `product_id`, `field_name`, `field_value`),
            INDEX `idx_store_field_name_value` (`store_hash`, `field_name`, `field_value`),
            INDEX `idx_store_product` (`store_hash`, `product_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

        // Tabela za promocije
        "CREATE TABLE IF NOT EXISTS `promotions` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `store_hash` VARCHAR(255) NOT NULL,
            `name` VARCHAR(255) NOT NULL,
            `custom_field_value` VARCHAR(255) NULL,
            `discount_percent` DECIMAL(5, 2) NOT NULL,
            `start_date` DATETIME NOT NULL,
            `end_date` DATETIME NOT NULL,
            `priority` INT NOT NULL DEFAULT 0,
            `filters` JSON NOT NULL,
            `category_assignment_enabled` TINYINT(1) NOT NULL DEFAULT 0,
            `promotion_category_id` INT UNSIGNED NULL,
            `status` VARCHAR(50) NOT NULL DEFAULT 'inactive',
            `color` VARCHAR(20) NULL,
            `description` TEXT NULL,
            `created_at` DATETIME NOT NULL,
            `omnibus_terms_updated_at` DATETIME NULL,
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_store_hash_status` (`store_hash`, `status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

        "CREATE TABLE IF NOT EXISTS `promotion_category_claims` (
            `store_hash` VARCHAR(255) NOT NULL,
            `promotion_id` INT NOT NULL,
            `product_id` INT UNSIGNED NOT NULL,
            `category_id` INT UNSIGNED NOT NULL,
            PRIMARY KEY (`store_hash`, `promotion_id`, `product_id`, `category_id`),
            INDEX `idx_store_product_category` (`store_hash`, `product_id`, `category_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

        "CREATE TABLE IF NOT EXISTS `promotion_category_assignments` (
            `store_hash` VARCHAR(255) NOT NULL,
            `product_id` INT UNSIGNED NOT NULL,
            `category_id` INT UNSIGNED NOT NULL,
            `preexisting` TINYINT(1) NOT NULL DEFAULT 0,
            `state` VARCHAR(20) NOT NULL DEFAULT 'pending_add',
            PRIMARY KEY (`store_hash`, `product_id`, `category_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

        // Tabela za vezu proizvoda i promocija
        "CREATE TABLE IF NOT EXISTS `promotion_products` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `store_hash` VARCHAR(255) NOT NULL,
            `promotion_id` INT NOT NULL,
            `product_id` INT UNSIGNED NOT NULL,
            `variant_id` INT UNSIGNED NULL,
            `product_name` VARCHAR(255) NOT NULL,
            `original_price` DECIMAL(20, 4) NOT NULL,
            `promo_price` DECIMAL(20, 4) NOT NULL,
            `custom_field_id` INT UNSIGNED NULL,
            `first_applied_at` DATETIME NULL,
            `omnibus_reference_at` DATETIME NULL,
            `synced_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `store_product_variant` (`store_hash`, `product_id`, `variant_id`),
            INDEX `idx_promotion_id` (`promotion_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

        // Audit trag za kontrolisane korekcije aktivnih promocija
        "CREATE TABLE IF NOT EXISTS `promotion_revisions` (
            `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `store_hash` VARCHAR(255) NOT NULL,
            `promotion_id` INT NOT NULL,
            `change_type` VARCHAR(50) NOT NULL,
            `reason` TEXT NOT NULL,
            `actor_source` VARCHAR(50) NOT NULL,
            `actor_user_id` VARCHAR(255) NULL,
            `actor_email` VARCHAR(255) NULL,
            `actor_is_owner` TINYINT(1) NOT NULL DEFAULT 0,
            `old_discount_percent` DECIMAL(5, 2) NOT NULL,
            `new_discount_percent` DECIMAL(5, 2) NOT NULL,
            `old_terms` LONGTEXT NULL,
            `new_terms` LONGTEXT NULL,
            `created_at` DATETIME NOT NULL,
            INDEX `idx_store_promotion_created` (`store_hash`, `promotion_id`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

        // Trajna izuzeca proizvoda/varijanti iz promocija nakon auditovanog ponistavanja greske
        "CREATE TABLE IF NOT EXISTS `promotion_product_exclusions` (
            `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `store_hash` VARCHAR(255) NOT NULL,
            `promotion_id` INT NOT NULL,
            `product_id` INT UNSIGNED NOT NULL,
            `variant_id` INT UNSIGNED NULL,
            `correction_id` BIGINT UNSIGNED NULL,
            `reason` TEXT NULL,
            `created_at` DATETIME NOT NULL,
            UNIQUE KEY `uniq_store_promotion_product_variant` (`store_hash`, `promotion_id`, `product_id`, `variant_id`),
            INDEX `idx_store_product_variant` (`store_hash`, `product_id`, `variant_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

        // Audit trag za ponistavanje pogresne primjene promocije na proizvod/varijantu
        "CREATE TABLE IF NOT EXISTS `promotion_application_corrections` (
            `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `store_hash` VARCHAR(255) NOT NULL,
            `promotion_id` INT NOT NULL,
            `product_id` INT UNSIGNED NOT NULL,
            `variant_id` INT UNSIGNED NULL,
            `sku_snapshot` VARCHAR(255) NULL,
            `operation` VARCHAR(50) NOT NULL DEFAULT 'void_promotion_application',
            `status` VARCHAR(50) NOT NULL DEFAULT 'pending',
            `reason` TEXT NOT NULL,
            `visibility_confirmed` TINYINT(1) NOT NULL DEFAULT 0,
            `actor_source` VARCHAR(50) NOT NULL,
            `actor_user_id` VARCHAR(255) NULL,
            `actor_email` VARCHAR(255) NULL,
            `actor_is_owner` TINYINT(1) NOT NULL DEFAULT 0,
            `before_state` LONGTEXT NULL,
            `after_state` LONGTEXT NULL,
            `ignored_history_row_ids` LONGTEXT NULL,
            `replacement_promotion_id` INT NULL,
            `error_message` TEXT NULL,
            `created_at` DATETIME NOT NULL,
            `applied_at` DATETIME NULL,
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_store_created` (`store_hash`, `created_at`),
            INDEX `idx_store_product_variant` (`store_hash`, `product_id`, `variant_id`),
            INDEX `idx_store_promotion` (`store_hash`, `promotion_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

        // Arhiva zavrsenih promocija
        "CREATE TABLE IF NOT EXISTS `promotion_archives` (
            `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `store_hash` VARCHAR(255) NOT NULL,
            `promotion_id` INT NOT NULL,
            `name` VARCHAR(255) NOT NULL,
            `custom_field_value` VARCHAR(255) NULL,
            `discount_percent` DECIMAL(5, 2) NOT NULL,
            `start_date` DATETIME NOT NULL,
            `end_date` DATETIME NOT NULL,
            `priority` INT NOT NULL DEFAULT 0,
            `filters` JSON NOT NULL,
            `filters_text` TEXT NULL,
            `status_at_archive` VARCHAR(50) NOT NULL DEFAULT 'expired',
            `color` VARCHAR(20) NULL,
            `description` TEXT NULL,
            `archive_reason` VARCHAR(50) NOT NULL DEFAULT 'expired_cleanup',
            `archived_at` DATETIME NOT NULL,
            `cleanup_completed_at` DATETIME NULL,
            `product_count` INT NOT NULL DEFAULT 0,
            `backfill_status` VARCHAR(50) NOT NULL DEFAULT 'complete',
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_store_promotion_archive` (`store_hash`, `promotion_id`),
            INDEX `idx_store_archived_at` (`store_hash`, `archived_at`),
            INDEX `idx_store_period` (`store_hash`, `start_date`, `end_date`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

        // Istorija proizvoda/varijanti koji su ikad bili na promociji
        "CREATE TABLE IF NOT EXISTS `promotion_product_history` (
            `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `store_hash` VARCHAR(255) NOT NULL,
            `promotion_id` INT NOT NULL,
            `archive_id` BIGINT UNSIGNED NULL,
            `product_id` INT UNSIGNED NOT NULL,
            `variant_id` INT UNSIGNED NULL,
            `cache_id` VARCHAR(255) NULL,
            `product_name` VARCHAR(255) NULL,
            `sku` VARCHAR(255) NULL,
            `type` VARCHAR(20) NULL,
            `original_price` DECIMAL(20, 4) NULL,
            `promo_price` DECIMAL(20, 4) NULL,
            `discount_percent` DECIMAL(5, 2) NULL,
            `custom_field_id` INT UNSIGNED NULL,
            `first_applied_at` DATETIME NULL,
            `omnibus_reference_at` DATETIME NULL,
            `applied_at` DATETIME NOT NULL,
            `last_seen_at` DATETIME NOT NULL,
            `removed_at` DATETIME NULL,
            `removal_reason` VARCHAR(50) NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_store_promotion_open` (`store_hash`, `promotion_id`, `removed_at`),
            INDEX `idx_archive_id` (`archive_id`),
            INDEX `idx_store_product_variant` (`store_hash`, `product_id`, `variant_id`),
            INDEX `idx_store_sku` (`store_hash`, `sku`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

        // Tabela za logovanje sinhronizacije
        "CREATE TABLE IF NOT EXISTS `sync_log` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `store_hash` VARCHAR(255) NOT NULL,
            `promotion_id` INT NULL,
            `sync_type` VARCHAR(50) NOT NULL,
            `products_synced` INT NOT NULL DEFAULT 0,
            `errors` INT NOT NULL DEFAULT 0,
            `duration_seconds` DECIMAL(10, 4) NOT NULL,
            `log_message` TEXT,
            `synced_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_store_hash_type` (`store_hash`, `sync_type`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

        // Tabela za red poslova (Queue)
        "CREATE TABLE IF NOT EXISTS `sync_jobs` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `store_hash` VARCHAR(255) NOT NULL,
            `job_type` VARCHAR(50) NOT NULL,
            `promotion_id` INT NULL,
            `payload` LONGTEXT NULL,
            `status` VARCHAR(50) NOT NULL DEFAULT 'pending',
            `total_items` INT NOT NULL DEFAULT 0,
            `processed_items` INT NOT NULL DEFAULT 0,
            `attempts` INT NOT NULL DEFAULT 0,
            `error_message` TEXT NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NULL,
            `next_run_at` DATETIME NULL,
            INDEX `idx_status_next_run` (`status`, `next_run_at`),
            INDEX `idx_store_job_promotion_status` (`store_hash`, `job_type`, `promotion_id`, `status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

        // Tabela za webhook-ove
        "CREATE TABLE IF NOT EXISTS `webhooks` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `store_hash` VARCHAR(255) NOT NULL,
            `bc_webhook_id` INT UNSIGNED NOT NULL UNIQUE,
            `scope` VARCHAR(255) NOT NULL,
            `destination` VARCHAR(255) NOT NULL,
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `last_checked_at` DATETIME NULL,
            `last_reactivated_at` DATETIME NULL,
            `reactivation_attempts` INT NOT NULL DEFAULT 0,
            `last_error` TEXT NULL,
            `updated_at` DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

        // Tabela za događaje sa webhook-ova
        "CREATE TABLE IF NOT EXISTS `webhook_events` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `store_hash` VARCHAR(255) NOT NULL,
            `scope` VARCHAR(255) NOT NULL,
            `resource_id` VARCHAR(255) NOT NULL,
            `resource_type` VARCHAR(50) NOT NULL,
            `payload` JSON NOT NULL,
            `processed` TINYINT(1) NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `processed_at` DATETIME NULL,
            INDEX `idx_store_hash_processed` (`store_hash`, `processed`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

        // Kratkotrajni markeri za webhook-ove nastale iz API poziva same aplikacije
        "CREATE TABLE IF NOT EXISTS `webhook_suppressions` (
            `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `store_hash` VARCHAR(255) NOT NULL,
            `scope` VARCHAR(255) NOT NULL,
            `product_id` INT UNSIGNED NOT NULL,
            `remaining_events` INT UNSIGNED NOT NULL DEFAULT 1,
            `reason` VARCHAR(100) NOT NULL DEFAULT 'app_update',
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `expires_at` DATETIME NOT NULL,
            UNIQUE KEY `uniq_store_scope_product` (`store_hash`, `scope`, `product_id`),
            INDEX `idx_expires_at` (`expires_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

        // Tabela za istoriju cena (Omnibus)
        "CREATE TABLE IF NOT EXISTS `product_price_history` (
            `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
            `store_hash` VARCHAR(255) NOT NULL,
            `product_id` INT UNSIGNED NOT NULL,
            `variant_id` INT UNSIGNED NULL,
            `price` DECIMAL(20, 4) NOT NULL,
            `currency` VARCHAR(10) NOT NULL,
            `recorded_at` DATETIME NOT NULL,
            `parent_promotion_id` INT NULL,
            `parent_promotion_started_at` DATETIME NULL,
            `ignored_at` DATETIME NULL,
            `ignored_reason` TEXT NULL,
            `ignored_by_correction_id` BIGINT UNSIGNED NULL,
            INDEX `idx_omnibus_lookup` (`store_hash`, `product_id`, `variant_id`, `currency`, `recorded_at`),
            INDEX `idx_omnibus_not_ignored` (`store_hash`, `product_id`, `variant_id`, `currency`, `ignored_at`, `recorded_at`),
            UNIQUE KEY `store_product_variant_currency_time` (`store_hash`, `product_id`, `variant_id`, `currency`, `recorded_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
    ];

    // 4. Izvršavanje SQL komandi
    foreach ($sqlStatements as $sql) {
        preg_match('/`([^`]+)`/', $sql, $matches);
        $tableName = $matches[1] ?? 'unknown';
        
        try {
            $db->query($sql);
            message("  - Table `{$tableName}` created/verified successfully.", 'success');
        } catch (\PDOException $e) {
            message("  - Error creating table `{$tableName}`: " . $e->getMessage(), 'error');
        }
    }

    BigCommerceStoreSchema::ensure($db);
    message("  - Table `bigcommerce_stores` columns verified successfully.", 'success');

    $migrations = (new MigrationRunner($db))->up();
    message("  - Performance migrations applied: " . count($migrations), 'success');

    message("\n--- Database setup complete! ---", 'info');

} catch (\PDOException $e) {
    message("DATABASE CONNECTION FAILED: " . $e->getMessage(), 'error');
    exit(1); // Izlaz sa greškom
} catch (\Exception $e) {
    message("An unexpected error occurred: " . $e->getMessage(), 'error');
    exit(1);
}
