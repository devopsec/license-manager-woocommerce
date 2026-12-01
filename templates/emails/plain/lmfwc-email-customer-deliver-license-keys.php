<?php
/**
 * Deliver Order license key(s) to Customer (plain text).
 */
defined('ABSPATH') || exit;

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html(wp_strip_all_tags($email_heading));
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

/**
 * @hooked \LicenseManagerForWooCommerce\Emails\Main Adds the ordered license keys table.
 */
do_action('lmfwc_email_order_license_keys', $order, $sent_to_admin, $plain_text, $email);

/**
 * @hooked \LicenseManagerForWooCommerce\Emails\Main Adds basic order details.
 */
do_action('lmfwc_email_order_details', $order, $sent_to_admin, $plain_text, $email);

/**
 * @hooked WC_Emails::customer_details() Shows customer details
 * @hooked WC_Emails::email_address() Shows email address
 */
do_action('woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email);

echo "\n\n----------------------------------------\n\n";

echo wp_kses_post(apply_filters('woocommerce_email_footer_text', get_option('woocommerce_email_footer_text')));
