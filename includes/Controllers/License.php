<?php

namespace LicenseManagerForWooCommerce\Controllers;

use Exception;
use LicenseManagerForWooCommerce\AdminMenus;
use LicenseManagerForWooCommerce\AdminNotice;
use LicenseManagerForWooCommerce\Enums\LicenseSource;
use LicenseManagerForWooCommerce\Enums\LicenseStatus as LicenseStatusEnum;
use LicenseManagerForWooCommerce\Models\Resources\License as LicenseResourceModel;
use LicenseManagerForWooCommerce\Repositories\Resources\License as LicenseResourceRepository;
use LicenseManagerForWooCommerce\Repositories\Resources\LicenseMeta as LicenseMetaResourceRepository;

defined('ABSPATH') || exit;

class License
{
    /**
     * License constructor.
     */
    public function __construct()
    {
        // Admin POST requests
        add_action('admin_post_lmfwc_import_license_keys',   array($this, 'importLicenseKeys'),   10);
        add_action('admin_post_lmfwc_add_license_key',       array($this, 'addLicenseKey'),       10);
        add_action('admin_post_lmfwc_update_license_key',    array($this, 'updateLicenseKey'),    10);

        // AJAX calls
        add_action('wp_ajax_lmfwc_show_license_key',      array($this, 'showLicenseKey'),     10);
        add_action('wp_ajax_lmfwc_show_all_license_keys', array($this, 'showAllLicenseKeys'), 10);
    }

    /**
     * Import licenses from a compatible CSV or TXT file into the database.
     */
    public function importLicenseKeys()
    {
        $this->checkCapability();

        // Check the nonce.
        check_admin_referer('lmfwc_import_license_keys');

        $post        = wp_unslash($_POST);
        $orderId     = null;
        $productId   = null;
        $userId      = null;
        $status      = LicenseStatusEnum::ACTIVE;
        $source      = isset($post['source']) ? $post['source'] : '';
        $licenseKeys = array();
        $licenseTags = array();

        if (array_key_exists('order_id', $post) && $post['order_id']) {
            $orderId = absint($post['order_id']);
        }

        if (array_key_exists('product_id', $post) && $post['product_id']) {
            $productId = absint($post['product_id']);
        }

        if (array_key_exists('user_id', $post) && $post['user_id']) {
            $userId = absint($post['user_id']);
        }

        if (array_key_exists('status', $post)
            && $post['status']
            && in_array($post['status'], LicenseStatusEnum::$status)
        ) {
            $status = intval($post['status']);
        }

        if ($source === 'file') {
            $licenseKeys = apply_filters('lmfwc_import_license_keys_file', null);
        }

        elseif ($source === 'clipboard') {
            $licenseKeys = apply_filters(
                'lmfwc_import_license_keys_clipboard',
                isset($post['clipboard']) && is_string($post['clipboard']) ? $post['clipboard'] : ''
            );
        }

        if (!is_array($licenseKeys) || count($licenseKeys) === 0) {
            AdminNotice::error(__('There was a problem importing the license keys.', 'license-manager-for-woocommerce'));
            wp_redirect(sprintf('admin.php?page=%s&action=import', AdminMenus::LICENSES_PAGE));
            exit();
        }

        $licenseTags = $this->parseTags($post);

        // Save the imported keys
        try {
            $result = apply_filters(
                'lmfwc_insert_imported_license_keys',
                $licenseKeys,
                $status,
                $orderId,
                $productId,
                $userId,
                isset($post['valid_for']) ? $post['valid_for'] : null,
                isset($post['times_activated_max']) ? $post['times_activated_max'] : null,
                $licenseTags
            );
        } catch (Exception $e) {
            AdminNotice::error(
                sprintf(
                    // Translators: Error message displayed when an exception is thrown.
                    __('Error: %s', 'license-manager-for-woocommerce'),
                    $e->getMessage()
                )
            );
            wp_redirect(admin_url(sprintf('admin.php?page=%s&action=import', AdminMenus::LICENSES_PAGE)));
            exit();

        }

        // Redirect according to $result.
        if ($result['failed'] == 0 && $result['added'] == 0) {
            AdminNotice::error(__('There was a problem importing the license keys.', 'license-manager-for-woocommerce'));
            wp_redirect(sprintf('admin.php?page=%s&action=import', AdminMenus::LICENSES_PAGE));
            exit();
        }

        if ($result['failed'] == 0 && $result['added'] > 0) {
            // Update the stock
            if ($status === LicenseStatusEnum::ACTIVE) {
                apply_filters('lmfwc_stock_increase', $productId, $result['added']);
            }

            
            AdminNotice::success(
                sprintf(
                    // Translators: Success message displayed when license keys are added successfully.
                    __('%d license key(s) added successfully.', 'license-manager-for-woocommerce'),
                    intval($result['added'])
                )
            );

            wp_redirect(sprintf('admin.php?page=%s&action=import', AdminMenus::LICENSES_PAGE));
            exit();
        }

        if ($result['failed'] > 0 && $result['added'] == 0) {
            AdminNotice::error(__('There was a problem importing the license keys.', 'license-manager-for-woocommerce'));
            wp_redirect(sprintf('admin.php?page=%s&action=import', AdminMenus::LICENSES_PAGE));
            exit();
        }

        if ($result['failed'] > 0 && $result['added'] > 0) {
            // Update the stock
            if ($status === LicenseStatusEnum::ACTIVE) {
                apply_filters('lmfwc_stock_increase', $productId, $result['added']);
            }

            AdminNotice::warning(
                sprintf(
                    // Translators: Warning message displayed when importing license keys, indicating the number of keys imported successfully and failed.
                    __('%1$d key(s) have been imported successfully, while %2$d key(s) failed to import.', 'license-manager-for-woocommerce'),
                    intval($result['added']),
                    intval($result['failed'])
                )
            );

            wp_redirect(sprintf('admin.php?page=%s&action=import', AdminMenus::LICENSES_PAGE));
            exit();
        }
    }

    /**
     * Add a single license key to the database.
     */
    public function addLicenseKey()
    {
        $this->checkCapability();

        // Check the nonce
        check_admin_referer('lmfwc_add_license_key');

        $post              = wp_unslash($_POST);
        $licenseKey        = isset($post['license_key']) && is_string($post['license_key']) ? $post['license_key'] : '';
        $status            = isset($post['status']) ? absint($post['status']) : 0;
        $orderId           = null;
        $productId         = null;
        $userId            = null;
        $validFor          = null;
        $expiresAt         = null;
        $timesActivatedMax = null;

        if (array_key_exists('order_id', $post) && $post['order_id']) {
            $orderId = absint($post['order_id']);
        }

        if (array_key_exists('product_id', $post) && $post['product_id']) {
            $productId = absint($post['product_id']);
        }

        if (array_key_exists('user_id', $post) && $post['user_id']) {
            $userId = absint($post['user_id']);
        }

        if (array_key_exists('valid_for', $post) && $post['valid_for']) {
            $validFor  = absint($post['valid_for']);
            $expiresAt = null;
        }

        if (array_key_exists('expires_at', $post) && $post['expires_at']) {
            $validFor  = null;
            $expiresAt = sanitize_text_field($post['expires_at']);
        }

        if (array_key_exists('times_activated_max', $post) && $post['times_activated_max']) {
            $timesActivatedMax = absint($post['times_activated_max']);
        }

        // A sold license with a validity period starts running now.
        if ($validFor
            && $expiresAt === null
            && in_array($status, array(LicenseStatusEnum::SOLD, LicenseStatusEnum::DELIVERED), true)
        ) {
            $expiresAt = gmdate('Y-m-d H:i:s', time() + $validFor * DAY_IN_SECONDS);
        }

        if ($licenseKey === '') {
            AdminNotice::error(__('There was a problem adding the license key.', 'license-manager-for-woocommerce'));
            wp_redirect(sprintf('admin.php?page=%s&action=add', AdminMenus::LICENSES_PAGE));
            exit;
        }

        if (apply_filters('lmfwc_duplicate', $licenseKey)) {
            AdminNotice::error(__('The license key already exists.', 'license-manager-for-woocommerce'));
            wp_redirect(sprintf('admin.php?page=%s&action=add', AdminMenus::LICENSES_PAGE));
            exit;
        }

        /** @var LicenseResourceModel $license */
        $license = LicenseResourceRepository::instance()->insert(
            array(
                'order_id'            => $orderId,
                'product_id'          => $productId,
                'user_id'             => $userId,
                'license_key'         => apply_filters('lmfwc_encrypt', $licenseKey),
                'hash'                => apply_filters('lmfwc_hash', $licenseKey),
                'expires_at'          => $expiresAt,
                'valid_for'           => $validFor,
                'source'              => LicenseSource::IMPORT,
                'status'              => $status,
                'times_activated_max' => $timesActivatedMax
            )
        );

        // Redirect with message
        if ($license) {
            $licenseId = $license->getId();
            $errorCreatingMeta = false;

            foreach ($this->parseTags($post) as $value) {
                $licenseMeta = LicenseMetaResourceRepository::instance()->insert(
                    array(
                        'license_id' => $licenseId,
                        'meta_key'   => 'license_tag',
                        'meta_value' => $value
                    )
                );

                if (!$licenseMeta) {
                    $errorCreatingMeta = true;
                    break;
                }
            }

            if ($errorCreatingMeta === true) {
                // rollback changes
                LicenseResourceRepository::instance()->deleteBy(
                    array(
                        'id' => $licenseId
                    )
                );
                LicenseMetaResourceRepository::instance()->deleteBy(
                    array(
                        'license_id' => $licenseId
                    )
                );

                AdminNotice::error(__('There was a problem adding the license tags. License key was not created.',
                    'license-manager-for-woocommerce'));
            }
            else {
                AdminNotice::success(__('1 license key(s) added successfully.', 'license-manager-for-woocommerce'));

                // Update the stock
                if ($license->getStatus() == LicenseStatusEnum::ACTIVE) {
                    apply_filters('lmfwc_stock_increase', $productId);
                }
            }
        }
        else {
            AdminNotice::error(__('There was a problem adding the license key.', 'license-manager-for-woocommerce'));
        }

        wp_redirect(sprintf('admin.php?page=%s&action=add', AdminMenus::LICENSES_PAGE));
        exit();
    }

    /**
     * Updates an existing license keys.
     *
     * @throws Exception
     */
    public function updateLicenseKey()
    {
        $this->checkCapability();

        // Check the nonce
        check_admin_referer('lmfwc_update_license_key');

        $post              = wp_unslash($_POST);
        $licenseId         = isset($post['license_id']) ? absint($post['license_id']) : 0;
        $licenseKey        = isset($post['license_key']) && is_string($post['license_key']) ? $post['license_key'] : '';
        $status            = isset($post['status']) ? absint($post['status']) : 0;
        $orderId           = null;
        $productId         = null;
        $userId            = null;
        $validFor          = null;
        $expiresAt         = null;
        $timesActivatedMax = null;
        $deleteMetaVals    = array();
        $addMetaVals       = array();

        /** @var LicenseResourceModel $oldLicense */
        $oldLicense = LicenseResourceRepository::instance()->find($licenseId);

        if (!$oldLicense || $licenseKey === '') {
            AdminNotice::error(__('There was a problem updating the license key.', 'license-manager-for-woocommerce'));
            wp_redirect(sprintf('admin.php?page=%s&action=edit&id=%d', AdminMenus::LICENSES_PAGE, $licenseId));
            exit;
        }

        if (array_key_exists('order_id', $post) && $post['order_id']) {
            $orderId = absint($post['order_id']);
        }

        if (array_key_exists('product_id', $post) && $post['product_id']) {
            $productId = absint($post['product_id']);
        }

        if (array_key_exists('user_id', $post) && $post['user_id']) {
            $userId = absint($post['user_id']);
        }

        if (array_key_exists('valid_for', $post) && $post['valid_for']) {
            $validFor  = absint($post['valid_for']);
            $expiresAt = null;
        }

        if (array_key_exists('expires_at', $post) && $post['expires_at']) {
            $validFor  = null;
            $expiresAt = sanitize_text_field($post['expires_at']);

            // Keep the stored time of day when the date was not changed.
            if ($oldLicense->getExpiresAt()) {
                try {
                    $oldExpiresAt = new \DateTime($oldLicense->getExpiresAt());

                    if ($oldExpiresAt->format('Y-m-d') === $expiresAt) {
                        $expiresAt = $oldLicense->getExpiresAt();
                    }
                } catch (Exception $e) {
                    $expiresAt = sanitize_text_field($post['expires_at']);
                }
            }
        }

        if (array_key_exists('times_activated_max', $post) && $post['times_activated_max']) {
            $timesActivatedMax = absint($post['times_activated_max']);
        }

        // Check for duplicates
        if (apply_filters('lmfwc_duplicate', $licenseKey, $licenseId)) {
            AdminNotice::error(__('The license key already exists.', 'license-manager-for-woocommerce'));
            wp_redirect(sprintf('admin.php?page=%s&action=edit&id=%d', AdminMenus::LICENSES_PAGE, $licenseId));
            exit;
        }

        // Update the stock
        if ($oldLicense->getProductId() !== null && $oldLicense->getStatus() === LicenseStatusEnum::ACTIVE) {
            apply_filters('lmfwc_stock_decrease', $oldLicense->getProductId());
        }

        /** @var LicenseResourceModel $license */
        $license = LicenseResourceRepository::instance()->update(
            $licenseId,
            array(
                'order_id'            => $orderId,
                'product_id'          => $productId,
                'user_id'             => $userId,
                'license_key'         => apply_filters('lmfwc_encrypt', $licenseKey),
                'hash'                => apply_filters('lmfwc_hash', $licenseKey),
                'expires_at'          => $expiresAt,
                'valid_for'           => $validFor,
                'source'              => isset($post['source']) ? absint($post['source']) : $oldLicense->getSource(),
                'status'              => $status,
                'times_activated_max' => $timesActivatedMax
            )
        );

        if ($license) {
            $licenseId = $license->getId();
            $errorUpdatingMeta = false;
            $oldMetaVals = array();

            foreach (LicenseMetaResourceRepository::instance()->findAllBy(
                array(
                    'license_id' => $licenseId,
                    'meta_key' => 'license_tag'
                )
            ) as $metaRow) {
                $oldMetaVals[] = $metaRow->getMetaValue();
            }

            $newMetaVals    = $this->parseTags($post);
            $deleteMetaVals = array_diff($oldMetaVals, $newMetaVals);
            $addMetaVals    = array_diff($newMetaVals, $oldMetaVals);

            foreach ($deleteMetaVals as $value) {
                $deleteResult = LicenseMetaResourceRepository::instance()->deleteBy(
                    array(
                        'license_id' => $licenseId,
                        'meta_key' => 'license_tag',
                        'meta_value' => $value
                    )
                );
                if (!$deleteResult) {
                    $errorUpdatingMeta = true;
                    break;
                }
            }
            if ($errorUpdatingMeta === false) {
                foreach ($addMetaVals as $value) {
                    $licenseMeta = LicenseMetaResourceRepository::instance()->insert(
                        array(
                            'license_id' => $licenseId,
                            'meta_key' => 'license_tag',
                            'meta_value' => $value
                        )
                    );
                    if (!$licenseMeta) {
                        $errorUpdatingMeta = true;
                        break;
                    }
                }
            }

            if ($errorUpdatingMeta === true) {
                // rollback changes
                foreach ($addMetaVals as $value) {
                    LicenseMetaResourceRepository::instance()->deleteBy(
                        array(
                            'license_id' => $licenseId,
                            'meta_key' => 'license_tag',
                            'meta_value' => $value
                        )
                    );
                }
                foreach ($deleteMetaVals as $value) {
                    LicenseMetaResourceRepository::instance()->insert(
                        array(
                            'license_id' => $licenseId,
                            'meta_key' => 'license_tag',
                            'meta_value' => $value
                        )
                    );
                }

                AdminNotice::error(__('There was a problem updating the license tags.',
                    'license-manager-for-woocommerce'));
            }
            else {
                // Update the stock
                if ($license->getProductId() !== null && $license->getStatus() === LicenseStatusEnum::ACTIVE) {
                    apply_filters('lmfwc_stock_increase', $license->getProductId());
                }

                // Display a success message
                AdminNotice::success(__('Your license key has been updated successfully.', 'license-manager-for-woocommerce'));
            }
        }
        else {
            //Display an error message
            AdminNotice::error(__('There was a problem updating the license key.', 'license-manager-for-woocommerce'));
        }

        wp_redirect(sprintf('admin.php?page=%s&action=edit&id=%d', AdminMenus::LICENSES_PAGE, $licenseId));
        exit();
    }

    /**
     * Show a single license key.
     */
    public function showLicenseKey()
    {
        // Shop managers reveal license keys on the order screen.
        $this->checkCapability('manage_woocommerce');

        // Validate request.
        check_ajax_referer('lmfwc_show_license_key', 'show');

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            wp_die(esc_html__('Invalid request.', 'license-manager-for-woocommerce'));
        }

        /** @var LicenseResourceModel $license */
        $license = LicenseResourceRepository::instance()->find(isset($_POST['id']) ? absint($_POST['id']) : 0);

        if (!$license) {
            wp_send_json_error(__('Invalid license key ID', 'license-manager-for-woocommerce'), 404);
        }

        wp_send_json($license->getDecryptedLicenseKey());

        wp_die();
    }

    /**
     * Shows all visible license keys.
     */
    public function showAllLicenseKeys()
    {
        // Shop managers reveal license keys on the order screen.
        $this->checkCapability('manage_woocommerce');

        // Validate request.
        check_ajax_referer('lmfwc_show_all_license_keys', 'show_all');

        if ($_SERVER['REQUEST_METHOD'] != 'POST') {
            wp_die(esc_html__('Invalid request.', 'license-manager-for-woocommerce'));
        }

        $licenseKeysIds = array();
        $requestedIds   = json_decode(isset($_POST['ids']) ? wp_unslash($_POST['ids']) : '');

        if (!is_array($requestedIds)) {
            $requestedIds = array();
        }

        foreach ($requestedIds as $licenseKeyId) {
            $licenseKeyId = absint($licenseKeyId);

            /** @var LicenseResourceModel $license */
            $license = LicenseResourceRepository::instance()->find($licenseKeyId);

            if (!$license) {
                continue;
            }

            $licenseKeysIds[$licenseKeyId] = $license->getDecryptedLicenseKey();
        }

        wp_send_json($licenseKeysIds);
    }

    /**
     * Stops the request unless the current user has the given capability.
     *
     * @param string $capability
     */
    private function checkCapability($capability = 'manage_options')
    {
        if (!current_user_can($capability)) {
            wp_die(
                esc_html__('Insufficient permission', 'license-manager-for-woocommerce'),
                '',
                array('response' => 403)
            );
        }
    }

    /**
     * Returns the unique, non-empty tags of the comma separated "tags" field.
     *
     * @param array $post Unslashed request data.
     *
     * @return array
     */
    private function parseTags($post)
    {
        $tags = array();

        if (!isset($post['tags']) || !is_string($post['tags'])) {
            return $tags;
        }

        foreach (explode(',', $post['tags']) as $value) {
            $value = trim($value);

            if ($value !== '') {
                $tags[] = $value;
            }
        }

        return array_values(array_unique($tags));
    }
}
