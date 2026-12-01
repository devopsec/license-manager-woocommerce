<?php

namespace LicenseManagerForWooCommerce;

use Defuse\Crypto\Exception\EnvironmentIsBrokenException;
use Defuse\Crypto\Key as DefuseCryptoKey;
use Exception;
use function dbDelta;

defined('ABSPATH') || exit;

class Setup
{
    /**
     * @var string
     */
    const LICENSES_TABLE_NAME = 'lmfwc_licenses';

    /**
     * @var string
     */
    const GENERATORS_TABLE_NAME = 'lmfwc_generators';

     /**
     * @var string
     */
    const ACTIVATIONS_TABLE_NAME = 'lmfwc_activations';

    /**
     * @var string
     */
    const API_KEYS_TABLE_NAME = 'lmfwc_api_keys';

    /**
     * @var string
     */
    const LICENSE_META_TABLE_NAME = 'lmfwc_licenses_meta';

    /**
     * @var int
     */
    const DB_VERSION = 111;

    /**
     * Installation script.
     *
     * @throws EnvironmentIsBrokenException
     * @throws Exception
     */
    public static function install()
    {
        flush_rewrite_rules();
        self::checkRequirements();
        self::createTables();
        self::backwardSupport();
        self::setDefaultFilesAndFolders();
        self::setDefaultSettings();
    }

    /**
     * Deactivation script.
     */
    public static function deactivate()
    {
        flush_rewrite_rules();
        // Nothing for now...
    }
    public static function backwardSupport() {
        global $wpdb;
        $lmfwc_table_check = get_option('lmfwc_table_check');
        if ( !$lmfwc_table_check ) {
            $table1  = $wpdb->prefix . self::LICENSES_TABLE_NAME;
            $table2  = $wpdb->prefix . self::GENERATORS_TABLE_NAME;
            $table3  = $wpdb->prefix . self::API_KEYS_TABLE_NAME;

            // Only tables created by old versions still have these columns.
            foreach (array($table1, $table2) as $table) {
                if ($wpdb->get_var("SHOW COLUMNS FROM `{$table}` LIKE 'activations_limit'")) {
                    $wpdb->query("ALTER TABLE `{$table}` RENAME COLUMN `activations_limit` TO `times_activated_max`;");
                }
            }

            if ($wpdb->get_var("SHOW COLUMNS FROM `{$table3}` LIKE 'endpoints'")) {
                $wpdb->query("ALTER TABLE `{$table3}` DROP COLUMN `endpoints`;");
            }

            update_option('lmfwc_table_check', true);
        }
    }

    /**
     * Moves the references WordPress keeps to the plugin from a former main file to the current one.
     *
     * @param string $oldBasename
     * @param string $newBasename
     */
    public static function migratePluginBasename($oldBasename, $newBasename)
    {
        if (!$oldBasename || !$newBasename || $oldBasename === $newBasename) {
            return;
        }

        $active = get_option('active_plugins', array());

        if (is_array($active) && in_array($oldBasename, $active, true)) {
            $active   = array_diff($active, array($oldBasename, $newBasename));
            $active[] = $newBasename;
            sort($active);
            update_option('active_plugins', array_values($active));
        }

        if (is_multisite()) {
            $network = get_site_option('active_sitewide_plugins', array());

            if (is_array($network) && isset($network[$oldBasename])) {
                $network[$newBasename] = $network[$oldBasename];
                unset($network[$oldBasename]);
                update_site_option('active_sitewide_plugins', $network);
            }
        }

        $autoUpdates = get_site_option('auto_update_plugins', array());

        if (is_array($autoUpdates) && in_array($oldBasename, $autoUpdates, true)) {
            $autoUpdates   = array_diff($autoUpdates, array($oldBasename, $newBasename));
            $autoUpdates[] = $newBasename;
            update_site_option('auto_update_plugins', array_values($autoUpdates));
        }

        $uninstallable = get_option('uninstall_plugins', array());

        if (is_array($uninstallable) && isset($uninstallable[$oldBasename])) {
            unset($uninstallable[$oldBasename]);
            update_option('uninstall_plugins', $uninstallable);
        }
    }

    /**
     * Uninstall script.
     */
    public static function uninstall()
    {
        global $wpdb;

        // License keys cannot be restored, so they are only removed on request.
        if (!defined('LMFWC_REMOVE_ALL_DATA') || true !== LMFWC_REMOVE_ALL_DATA) {
            return;
        }

        $tables = array(
            $wpdb->prefix . self::LICENSES_TABLE_NAME,
            $wpdb->prefix . self::GENERATORS_TABLE_NAME,
            $wpdb->prefix . self::API_KEYS_TABLE_NAME,
            $wpdb->prefix . self::LICENSE_META_TABLE_NAME,
            $wpdb->prefix . self::ACTIVATIONS_TABLE_NAME
        );

        foreach ($tables as $table) {
            $wpdb->query("DROP TABLE IF EXISTS {$table}");
        }

        delete_option('lmfwc_settings_general');
        delete_option('lmfwc_settings_woocommerce');
        delete_option('lmfwc_settings_tools');
        delete_option('lmfwc_db_version');
        delete_option('lmfwc_table_check');
    }

    /**
     * Migration script.
     */
    public static function migrate()
    {
        $currentDatabaseVersion = get_option('lmfwc_db_version');

        if ($currentDatabaseVersion != self::DB_VERSION) {
            if ($currentDatabaseVersion < self::DB_VERSION) {
                Migration::up($currentDatabaseVersion);
            }

            if ($currentDatabaseVersion > self::DB_VERSION) {
                Migration::down($currentDatabaseVersion);
            }
        }
    }

    /**
     * Checks if all required plugin components are present.
     *
     * @throws Exception
     */
    public static function checkRequirements()
    {
        if (version_compare(phpversion(), '5.3.29', '<=')) {
            throw new Exception('PHP 5.3 or lower detected. License Manager for WooCommerce requires PHP 5.6 or greater.');
        }
    }

    /**
     * Create the necessary database tables.
     * 
     * Some of the code written, maintained by Darko Gjorgjijoski
     */
    public static function createTables()
    {
        global $wpdb;

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');

        $table1 = $wpdb->prefix . self::LICENSES_TABLE_NAME;
        $table2 = $wpdb->prefix . self::GENERATORS_TABLE_NAME;
        $table3 = $wpdb->prefix . self::API_KEYS_TABLE_NAME;
        $table4 = $wpdb->prefix . self::LICENSE_META_TABLE_NAME;
        $table5 = $wpdb->prefix . self::ACTIVATIONS_TABLE_NAME;

        dbDelta("
            CREATE TABLE IF NOT EXISTS $table1 (
                `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                `order_id` BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                `product_id` BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                `user_id` BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                `license_key` LONGTEXT NOT NULL,
                `hash` LONGTEXT NOT NULL,
                `expires_at` DATETIME NULL DEFAULT NULL,
                `valid_for` INT(32) UNSIGNED NULL DEFAULT NULL,
                `source` VARCHAR(255) NOT NULL,
                `status` TINYINT(1) UNSIGNED NOT NULL,
                `times_activated` INT(10) UNSIGNED NULL DEFAULT NULL,
                `times_activated_max` INT(10) UNSIGNED NULL DEFAULT NULL,
                `created_at` DATETIME NULL,
                `created_by` BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                `updated_at` DATETIME NULL DEFAULT NULL,
                `updated_by` BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `hash` (`hash`(64)),
                KEY `order_id` (`order_id`),
                KEY `user_id` (`user_id`),
                KEY `product_status` (`product_id`, `status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");

        dbDelta("
            CREATE TABLE IF NOT EXISTS $table2 (
                `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                `name` VARCHAR(255) NOT NULL,
                `charset` VARCHAR(255) NOT NULL,
                `chunks` INT(10) UNSIGNED NOT NULL,
                `chunk_length` INT(10) UNSIGNED NOT NULL,
                `times_activated_max` INT(10) UNSIGNED NULL DEFAULT NULL,
                `separator` VARCHAR(255) NULL DEFAULT NULL,
                `prefix` VARCHAR(255) NULL DEFAULT NULL,
                `suffix` VARCHAR(255) NULL DEFAULT NULL,
                `expires_in` INT(10) UNSIGNED NULL DEFAULT NULL,
                `license_tags` JSON NOT NULL,
                `created_at` DATETIME NULL,
                `created_by` BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                `updated_at` DATETIME NULL DEFAULT NULL,
                `updated_by` BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");

        dbDelta("
            CREATE TABLE IF NOT EXISTS $table3 (
                `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` BIGINT(20) UNSIGNED NOT NULL,
                `description` VARCHAR(200) NULL DEFAULT NULL,
                `permissions` VARCHAR(10) NOT NULL,
                `consumer_key` CHAR(64) NOT NULL,
                `consumer_secret` CHAR(43) NOT NULL,
                `nonces` LONGTEXT NULL,
                `truncated_key` CHAR(7) NOT NULL,
                `last_access` DATETIME NULL DEFAULT NULL,
                `created_at` DATETIME NULL,
                `created_by` BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                `updated_at` DATETIME NULL DEFAULT NULL,
                `updated_by` BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                INDEX `consumer_key` (`consumer_key`),
                INDEX `consumer_secret` (`consumer_secret`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
        ");

        dbDelta("
            CREATE TABLE IF NOT EXISTS $table4 (
                `meta_id` BIGINT(20) UNSIGNED AUTO_INCREMENT,
                `license_id` BIGINT(20) UNSIGNED DEFAULT 0 NOT NULL,
                `meta_key` VARCHAR(255) NULL,
                `meta_value` LONGTEXT NULL,
                `created_at` DATETIME NULL,
                `created_by` BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                `updated_at` DATETIME NULL DEFAULT NULL,
                `updated_by` BIGINT(20) UNSIGNED NULL DEFAULT NULL,
                PRIMARY KEY (`meta_id`),
                KEY `license_id` (`license_id`),
                KEY `meta_key` (`meta_key`(191))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8
        ");

         dbDelta( "
            CREATE TABLE IF NOT EXISTS $table5 (
                `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                `token` LONGTEXT NOT NULL COMMENT 'Public identifier',
                `license_id` BIGINT(20) UNSIGNED NOT NULL,
                `label` VARCHAR(255) NULL DEFAULT NULL,
                `source` VARCHAR(255) NOT NULL,
                `ip_address` VARCHAR(255) NULL DEFAULT NULL,
                `user_agent` TEXT NULL DEFAULT NULL,
                `meta_data` LONGTEXT NULL DEFAULT NULL,
                `created_at` DATETIME NULL DEFAULT NULL,
                `updated_at` DATETIME NULL DEFAULT NULL,
                `deactivated_at` DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `license_id` (`license_id`),
                KEY `token` (`token`(64))
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
            " );
    }

    /**
     * Sets up the default folder structure and creates the default files,
     * if needed.
     *
     * @throws EnvironmentIsBrokenException
     * @throws Exception
     */
    public static function setDefaultFilesAndFolders()
    {
        /**
         * When the cryptographic secrets are loaded into these constants,
         * no other files are needed.
         *
         * @see https://www.licensemanager.at/docs/handbook/setup/security/
         */
        if (defined('LMFWC_PLUGIN_SECRET') && defined('LMFWC_PLUGIN_DEFUSE')) {
            return;
        }

        $dirLmfwc     = self::getSecretsDirectory();
        $fileHtaccess = $dirLmfwc . '/.htaccess';
        $fileIndex    = $dirLmfwc . '/index.php';
        $fileDefuse   = $dirLmfwc . '/defuse.txt';
        $fileSecret   = $dirLmfwc . '/secret.txt';
        $denyAccess   = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n";

        // wp-contents/lmfwc-files/
        if (!file_exists($dirLmfwc) && !wp_mkdir_p($dirLmfwc)) {
            throw new Exception(sprintf('License Manager for WooCommerce could not create the directory %s.', $dirLmfwc));
        }

        @chmod($dirLmfwc, 0700);

        // wp-contents/lmfwc-files/.htaccess
        if (!file_exists($fileHtaccess) || trim((string)@file_get_contents($fileHtaccess)) === 'deny from all') {
            @file_put_contents($fileHtaccess, $denyAccess);
        }

        @chmod($fileHtaccess, 0644);

        // wp-contents/lmfwc-files/index.php
        if (!file_exists($fileIndex)) {
            @file_put_contents($fileIndex, "<?php\n// Silence is golden.\n");
        }

        // New secrets would make the existing license keys unreadable.
        $createSecrets = !self::hasLicenses();

        // wp-contents/lmfwc-files/defuse.txt
        if (!file_exists($fileDefuse) && $createSecrets) {
            self::writeSecretFile($fileDefuse, DefuseCryptoKey::createNewRandomKey()->saveToAsciiSafeString());
        }

        // wp-contents/lmfwc-files/secret.txt
        if (!file_exists($fileSecret) && $createSecrets) {
            self::writeSecretFile($fileSecret, bin2hex(random_bytes(32)));
        }

        foreach (array($fileDefuse, $fileSecret) as $file) {
            if (file_exists($file)) {
                @chmod($file, 0600);
            }
        }
    }

    /**
     * Retrieves the directory which holds the cryptographic secrets.
     *
     * @return string
     */
    public static function getSecretsDirectory()
    {
        $uploads = wp_upload_dir(null, false);

        return $uploads['basedir'] . '/lmfwc-files';
    }

    /**
     * Checks whether a cryptographic secret is neither defined as a constant nor present as a file.
     *
     * @return bool
     */
    public static function secretsAreMissing()
    {
        $dirLmfwc = self::getSecretsDirectory();

        return (!defined('LMFWC_PLUGIN_DEFUSE') && !file_exists($dirLmfwc . '/defuse.txt'))
            || (!defined('LMFWC_PLUGIN_SECRET') && !file_exists($dirLmfwc . '/secret.txt'));
    }

    /**
     * Checks whether the licenses table holds at least one license key.
     *
     * @return bool
     */
    private static function hasLicenses()
    {
        global $wpdb;

        $table = $wpdb->prefix . self::LICENSES_TABLE_NAME;

        if ($wpdb->get_var("SHOW TABLES LIKE '{$table}'") !== $table) {
            return false;
        }

        return (bool)$wpdb->get_var("SELECT 1 FROM {$table} LIMIT 1");
    }

    /**
     * Writes a cryptographic secret to a file only its owner can read.
     *
     * @param string $file
     * @param string $secret
     *
     * @throws Exception
     */
    private static function writeSecretFile($file, $secret)
    {
        if (@file_put_contents($file, $secret, LOCK_EX) === false) {
            throw new Exception(sprintf('License Manager for WooCommerce could not write the file %s.', $file));
        }

        @chmod($file, 0600);
    }

    /**
     * Set the default plugin options.
     */
    public static function setDefaultSettings()
    {
        $defaultSettingsGeneral = array(
            'lmfwc_expire_format' => '{{DATE_FORMAT}} {{TIME_FORMAT}} T',
            'lmfwc_hide_license_keys' => 0,
            'lmfwc_disable_api_ssl' => 0,
            'lmfwc_enabled_api_routes' => array(
                '000' => '1',
                '001' => '1',
                '002' => '1',
                '003' => '1',
                '004' => '1',
                '005' => '1',
                '006' => '1',
                '007' => '1',
                '008' => '1',
                '009' => '1',
                '010' => '1',
                '011' => '1',
                '012' => '1',
                '013' => '1',
                '014' => '1',
                '015' => '1',
                '016' => '1',
                '017' => '1',
                '018' => '1',
                '019' => '1',
                '020' => '1',
                '021' => '1',
                '022' => '1'

            )
        );
        $defaultSettingsWooCommerce = array(
            'lmfwc_license_key_delivery_options' => array(
                'wc-completed' => array(
                    'send' => '1'
                )
            ),
            'lmfwc_auto_delivery' => 1,
            'lmfwc_enable_my_account_endpoint' => 1
            
        );
        $defaultSettingsTools = array(
            'lmfwc_csv_export_columns' => array(
                'id'                  => '1',
                'order_id'            => '1',
                'product_id'          => '1',
                'user_id'             => '1',
                'license_key'         => '1',
                'expires_at'          => '1',
                'valid_for'           => '1',
                'status'              => '1',
                'times_activated'     => '1',
                'times_activated_max' => '1',
                'created_at'          => '1',
                'created_by'          => '1',
                'updated_at'          => '1',
                'updated_by'          => '1',
            )
        );

        // The defaults for the Setting API. Existing settings are kept.
        add_option('lmfwc_settings_general', $defaultSettingsGeneral);
        add_option('lmfwc_settings_woocommerce', $defaultSettingsWooCommerce);
        add_option('lmfwc_settings_tools', $defaultSettingsTools);

        // Only a fresh installation is stamped with the current version. An existing
        // installation keeps its version, so that pending migrations still run.
        if (get_option('lmfwc_db_version') === false) {
            update_option('lmfwc_db_version', self::DB_VERSION);
        }
    }
}
