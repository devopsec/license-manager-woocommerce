<?php
/**
 * Loader for installations which activated the plugin under its former main file name.
 *
 * This file deliberately has no plugin header, so that WordPress lists the plugin only once.
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/license-manager-woocommerce.php';

\LicenseManagerForWooCommerce\Setup::migratePluginBasename(plugin_basename(__FILE__), LMFWC_PLUGIN_BASENAME);
