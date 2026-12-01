<?php
/**
 * The template for the ordered license keys inside the delivery email (plain text).
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/plain/lmfwc-email-order-details.php.
 *
 * HOWEVER, on occasion I will need to update template files and you
 * (the developer) will need to copy the new files to your theme to
 * maintain compatibility. I try to do this as little as possible, but it does
 * happen. When this occurs the version of the template file will be bumped and
 * the readme will list any important changes.
 *
 * @version 2.0.0
 */

defined('ABSPATH') || exit;

echo esc_html(
    wp_strip_all_tags(
        sprintf(
            /* translators: %1$s: Order ID, %2$s: Date created in ISO 8601 format, %3$s: Date created formatted for display */
            __(
                '(Order #%1$s) (<time datetime="%2$s">%3$s</time>)',
                'license-manager-for-woocommerce'
            ),
            $order->get_order_number(),
            $order->get_date_created()->format('c'),
            wc_format_datetime($order->get_date_created())
        )
    )
) . "\n";

echo "\n" . wc_get_email_order_items( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    $order,
    array(
        'show_sku'      => false,
        'show_image'    => false,
        'image_size'    => array(32, 32),
        'plain_text'    => true,
        'sent_to_admin' => false,
    )
);

echo "==========\n\n";

$totals = $order->get_order_item_totals();

if ($totals) {
    foreach ($totals as $total) {
        echo wp_kses_post($total['label'] . "\t " . $total['value']) . "\n";
    }
}

if ($order->get_customer_note()) {
    echo esc_html__('Note', 'license-manager-for-woocommerce') . "\t " . wp_kses_post(wptexturize($order->get_customer_note())) . "\n";
}

echo "\n----------------------------------------\n\n";
