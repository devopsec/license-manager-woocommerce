<?php
/**
 * The template which adds the license keys to the "order complete" email (plain text).
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/plain/lmfwc-email-order-license-keys.php.
 *
 * HOWEVER, on occasion I will need to update template files and you
 * (the developer) will need to copy the new files to your theme to
 * maintain compatibility. I try to do this as little as possible, but it does
 * happen. When this occurs the version of the template file will be bumped and
 * the readme will list any important changes.
 *
 * @version 2.0.0
 */

use LicenseManagerForWooCommerce\Models\Resources\License;

defined('ABSPATH') || exit;

echo "\n" . esc_html(wc_strtoupper(wp_strip_all_tags($heading))) . "\n\n";

foreach ($data as $row) {
    echo esc_html(wp_strip_all_tags($row['name'])) . "\n";

    /** @var License $license */
    foreach ($row['keys'] as $license) {
        echo '- ' . esc_html($license->getDecryptedLicenseKey());

        if ($license->getExpiresAt()) {
            $date = wp_date(lmfwc_expiration_format(), strtotime($license->getExpiresAt()));

            echo ' (' . esc_html(wp_strip_all_tags($valid_until)) . ' ' . esc_html($date) . ')';
        }

        echo "\n";
    }

    echo "\n";
}

echo "----------------------------------------\n\n";
