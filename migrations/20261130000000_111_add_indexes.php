<?php

defined('ABSPATH') || exit;

/**
 * @var string $migrationMode
 */

use LicenseManagerForWooCommerce\Setup;
use LicenseManagerForWooCommerce\Migration;

$lmfwcIndexes = array(
    $wpdb->prefix . Setup::LICENSES_TABLE_NAME => array(
        'hash'           => '`hash`(64)',
        'order_id'       => '`order_id`',
        'user_id'        => '`user_id`',
        'product_status' => '`product_id`, `status`'
    ),
    $wpdb->prefix . Setup::LICENSE_META_TABLE_NAME => array(
        'license_id' => '`license_id`',
        'meta_key'   => '`meta_key`(191)'
    ),
    $wpdb->prefix . Setup::ACTIVATIONS_TABLE_NAME => array(
        'license_id' => '`license_id`',
        'token'      => '`token`(64)'
    )
);

foreach ($lmfwcIndexes as $lmfwcTable => $lmfwcTableIndexes) {
    if ($wpdb->get_var("SHOW TABLES LIKE '{$lmfwcTable}'") != $lmfwcTable) {
        continue;
    }

    $lmfwcExisting = $wpdb->get_col("SHOW INDEX FROM {$lmfwcTable}", 2);
    $lmfwcChanges  = array();

    foreach ($lmfwcTableIndexes as $lmfwcName => $lmfwcColumns) {
        /**
         * Upgrade
         */
        if ($migrationMode === Migration::MODE_UP && !in_array($lmfwcName, $lmfwcExisting)) {
            $lmfwcChanges[] = "ADD INDEX `{$lmfwcName}` ({$lmfwcColumns})";
        }

        /**
         * Downgrade
         */
        if ($migrationMode === Migration::MODE_DOWN && in_array($lmfwcName, $lmfwcExisting)) {
            $lmfwcChanges[] = "DROP INDEX `{$lmfwcName}`";
        }
    }

    // One statement per table, so the table is rebuilt only once.
    if ($lmfwcChanges) {
        $wpdb->query("ALTER TABLE {$lmfwcTable} " . implode(', ', $lmfwcChanges) . ';');
    }
}
