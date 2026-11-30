<?php

namespace LicenseManagerForWooCommerce\Integrations\WooCommerce;

use DateInterval;
use DateTime;
use DateTimeZone;
use Exception;
use LicenseManagerForWooCommerce\Enums\LicenseStatus;
use LicenseManagerForWooCommerce\Models\Resources\License as LicenseResourceModel;
use LicenseManagerForWooCommerce\Repositories\Resources\License as LicenseResourceRepository;
use LicenseManagerForWooCommerce\Settings;
use WC_Order;
use WC_Order_Item_Product;
use WC_Subscription;

defined('ABSPATH') || exit;

/**
 * Renews the license keys of a WooCommerce Subscriptions subscription in place,
 * instead of issuing new license keys for every renewal order.
 */
class Subscriptions
{
    /**
     * Order meta key holding the IDs of the license keys renewed by a renewal order, grouped by order item ID.
     *
     * @var string
     */
    const RENEWED_LICENSES_META_KEY = 'lmfwc_renewed_licenses';

    /**
     * Subscriptions constructor.
     */
    public function __construct()
    {
        add_filter('lmfwc_renew_order_item_licenses', array($this, 'renewOrderItemLicenses'), 10, 4);
    }

    /**
     * Checks whether the in-place renewal of license keys is turned on.
     *
     * @return bool
     */
    public static function isEnabled()
    {
        return (bool)Settings::get('lmfwc_renew_licenses_in_place', Settings::SECTION_WOOCOMMERCE);
    }

    /**
     * Retrieves the subscriptions renewed by the given order.
     *
     * @param WC_Order $order
     *
     * @return WC_Subscription[]
     */
    public static function getRenewedSubscriptions($order)
    {
        if (!function_exists('wcs_order_contains_renewal')
            || !function_exists('wcs_get_subscriptions_for_renewal_order')
            || !wcs_order_contains_renewal($order)
        ) {
            return array();
        }

        $subscriptions = wcs_get_subscriptions_for_renewal_order($order);

        return is_array($subscriptions) ? $subscriptions : array();
    }

    /**
     * Retrieves the IDs of the license keys renewed by the given order, grouped by order item ID.
     *
     * @param WC_Order $order
     *
     * @return array
     */
    public static function getRenewedLicenseIdsByItem($order)
    {
        $result = array();

        if (!$order instanceof WC_Order) {
            return $result;
        }

        $renewed = $order->get_meta(self::RENEWED_LICENSES_META_KEY);

        if (!is_array($renewed)) {
            return $result;
        }

        foreach ($renewed as $itemId => $licenseIds) {
            $licenseIds = array_values(array_unique(array_filter(array_map('absint', (array)$licenseIds))));

            if ($licenseIds) {
                $result[absint($itemId)] = $licenseIds;
            }
        }

        return $result;
    }

    /**
     * Retrieves the IDs of the license keys renewed by the given order.
     *
     * @param WC_Order $order
     *
     * @return int[]
     */
    public static function getRenewedLicenseIds($order)
    {
        $result = array();

        foreach (self::getRenewedLicenseIdsByItem($order) as $licenseIds) {
            $result = array_merge($result, $licenseIds);
        }

        return array_values(array_unique($result));
    }

    /**
     * Retrieves the license keys renewed by the given order.
     *
     * @param WC_Order $order
     * @param int|null $productId Limits the result to the license keys of a product
     *
     * @return LicenseResourceModel[]
     */
    public static function getRenewedLicenses($order, $productId = null)
    {
        $licenseIds = self::getRenewedLicenseIds($order);

        if (!$licenseIds) {
            return array();
        }

        $query = array('id' => $licenseIds);

        if ($productId) {
            $query['product_id'] = absint($productId);
        }

        $licenses = LicenseResourceRepository::instance()->findAllBy($query);

        return $licenses ? $licenses : array();
    }

    /**
     * Renews the license keys of a renewal order item in place.
     *
     * @param int                   $renewedAmount Number of license keys renewed so far
     * @param WC_Order              $order
     * @param WC_Order_Item_Product $orderItem
     * @param int                   $neededAmount  Number of license keys the order item is entitled to
     *
     * @return int Number of license keys which do not have to be issued for the order item
     */
    public function renewOrderItemLicenses($renewedAmount, $order, $orderItem, $neededAmount)
    {
        $renewedAmount = max(0, (int)$renewedAmount);

        if (!$order instanceof WC_Order || !$orderItem instanceof WC_Order_Item_Product) {
            return $renewedAmount;
        }

        if (!apply_filters('lmfwc_renew_licenses_in_place', self::isEnabled(), $order, $orderItem)) {
            return $renewedAmount;
        }

        $subscriptions = self::getRenewedSubscriptions($order);
        $product       = $orderItem->get_product();

        if (!$subscriptions || !$product) {
            return $renewedAmount;
        }

        $renewedByItem      = self::getRenewedLicenseIdsByItem($order);
        $itemLicenseIds     = isset($renewedByItem[$orderItem->get_id()]) ? $renewedByItem[$orderItem->get_id()] : array();
        $previousLicenseIds = self::getRenewedLicenseIds($order);
        $renewedLicenseIds  = array();

        // License keys renewed by an earlier, interrupted run still count for this order item.
        $renewedAmount += count($itemLicenseIds);
        $missingAmount  = absint($neededAmount) - $renewedAmount;

        if ($missingAmount <= 0) {
            return $renewedAmount;
        }

        foreach ($subscriptions as $subscription) {
            foreach ($this->findSubscriptionLicenses($subscription, $order, $product->get_id()) as $license) {
                if (count($renewedLicenseIds) >= $missingAmount) {
                    break 2;
                }

                // A license key is renewed once per order, even if several order items share a product.
                if (in_array($license->getId(), $previousLicenseIds)) {
                    continue;
                }

                if ($this->renewLicense($license, $subscription, $order)) {
                    $renewedLicenseIds[] = absint($license->getId());
                }
            }
        }

        if (!$renewedLicenseIds) {
            return $renewedAmount;
        }

        $renewedByItem[$orderItem->get_id()] = array_merge($itemLicenseIds, $renewedLicenseIds);

        $order->update_meta_data(self::RENEWED_LICENSES_META_KEY, $renewedByItem);
        $order->save();

        $order->add_order_note(
            sprintf(
                /* translators: %s: comma separated list of license key IDs */
                __('Renewed the existing license key(s) %s instead of issuing new license keys.', 'license-manager-for-woocommerce'),
                '#' . implode(', #', $renewedLicenseIds)
            )
        );

        /**
         * Fires after the license keys of a renewal order item have been renewed in place.
         *
         * @param int[]                 $renewedLicenseIds
         * @param WC_Order              $order
         * @param WC_Order_Item_Product $orderItem
         */
        do_action('lmfwc_licenses_renewed', $renewedLicenseIds, $order, $orderItem);

        return $renewedAmount + count($renewedLicenseIds);
    }

    /**
     * Retrieves the sold license keys issued for a product by the earlier orders of a subscription, newest first.
     *
     * @param WC_Subscription $subscription
     * @param WC_Order        $order     Renewal order being processed
     * @param int             $productId
     *
     * @return LicenseResourceModel[]
     */
    private function findSubscriptionLicenses($subscription, $order, $productId)
    {
        $orderIds   = (array)$subscription->get_related_orders('ids');
        $orderIds[] = $subscription->get_parent_id();
        $orderIds   = array_diff(
            array_unique(array_filter(array_map('absint', $orderIds))),
            array($order->get_id())
        );

        /**
         * Filters the statuses of the license keys which are renewed in place.
         *
         * @param int[]           $statuses
         * @param WC_Subscription $subscription
         * @param WC_Order        $order
         */
        $statuses = array_filter(
            array_map(
                'absint',
                (array)apply_filters(
                    'lmfwc_renewable_license_statuses',
                    array(LicenseStatus::SOLD, LicenseStatus::DELIVERED),
                    $subscription,
                    $order
                )
            )
        );

        if (!$orderIds || !$statuses) {
            return array();
        }

        $licenses = LicenseResourceRepository::instance()->findAllBy(
            array(
                'order_id'   => array_values($orderIds),
                'product_id' => absint($productId),
                'status'     => array_values($statuses)
            ),
            'id',
            'DESC'
        );

        return $licenses ? $licenses : array();
    }

    /**
     * Extends the expiry date of a license key.
     *
     * @param LicenseResourceModel $license
     * @param WC_Subscription      $subscription
     * @param WC_Order             $order
     *
     * @return bool False if the license key could not be renewed, in which case a new license key is issued
     */
    private function renewLicense($license, $subscription, $order)
    {
        $expiresAt = $this->calculateExpiresAt($license, $subscription);

        /**
         * Filters the expiry date of a license key which is renewed in place.
         *
         * @param string|null|false    $expiresAt    GMT date (Y-m-d H:i:s), null for a license key without expiry,
         *                                           false if the license key cannot be renewed
         * @param LicenseResourceModel $license
         * @param WC_Subscription      $subscription
         * @param WC_Order             $order
         */
        $expiresAt = apply_filters('lmfwc_renewed_license_expires_at', $expiresAt, $license, $subscription, $order);

        if ($expiresAt === false) {
            return false;
        }

        // A license key without expiry is kept as it is.
        if ($expiresAt === $license->getExpiresAt()) {
            return true;
        }

        return (bool)LicenseResourceRepository::instance()->update(
            $license->getId(),
            array('expires_at' => $expiresAt)
        );
    }

    /**
     * Calculates the expiry date of a renewed license key.
     *
     * The validity period of the license key is added to its expiry date, or to the current date if the license key
     * has already expired. A license key without a validity period is extended by one billing period of the
     * subscription. A license key without an expiry date does not expire and is left as it is.
     *
     * @param LicenseResourceModel $license
     * @param WC_Subscription      $subscription
     *
     * @return string|null|false GMT date, null for a license key without expiry, false if no later date was found
     */
    private function calculateExpiresAt($license, $subscription)
    {
        $expiresAt = $license->getExpiresAt();
        $validFor  = absint($license->getValidFor());

        if (!$expiresAt) {
            return null;
        }

        try {
            $gmt  = new DateTimeZone('GMT');
            $now  = new DateTime('now', $gmt);
            $date = new DateTime($expiresAt, $gmt);

            if ($date < $now) {
                $date = $now;
            }

            $from = $date->getTimestamp();

            if ($validFor) {
                $date->add(new DateInterval('P' . $validFor . 'D'));
            } elseif (function_exists('wcs_add_time')) {
                $date->setTimestamp(
                    (int)wcs_add_time(
                        $subscription->get_billing_interval(),
                        $subscription->get_billing_period(),
                        $from
                    )
                );
            }
        } catch (Exception $e) {
            return false;
        }

        // The date did not move forward, or left the range of a DATETIME column.
        if ($date->getTimestamp() <= $from || (int)$date->format('Y') > 9999) {
            return false;
        }

        return $date->format('Y-m-d H:i:s');
    }
}
