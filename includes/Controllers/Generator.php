<?php

namespace LicenseManagerForWooCommerce\Controllers;

use LicenseManagerForWooCommerce\AdminMenus;
use LicenseManagerForWooCommerce\AdminNotice;
use LicenseManagerForWooCommerce\Models\Resources\Generator as GeneratorResourceModel;
use LicenseManagerForWooCommerce\Repositories\Resources\Generator as GeneratorResourceRepository;

defined('ABSPATH') || exit;

class Generator
{
    /**
     * Generator constructor.
     */
    public function __construct()
    {
        // Admin POST requests
        add_action('admin_post_lmfwc_save_generator',        array($this, 'saveGenerator'),       10);
        add_action('admin_post_lmfwc_update_generator',      array($this, 'updateGenerator'),     10);
        add_action('admin_post_lmfwc_generate_license_keys', array($this, 'generateLicenseKeys'), 10);
    }

    /**
     * Save the generator to the database.
     */
    public function saveGenerator()
    {
        $this->checkCapability();

        // Verify the nonce.
        check_admin_referer('lmfwc_save_generator');

        $post = wp_unslash($_POST);

        // Validate request.
        if ($post['name'] == '' || !is_string($post['name'])) {
            AdminNotice::error(__('Generator name is missing.', 'license-manager-for-woocommerce'));
            wp_redirect(admin_url(sprintf('admin.php?page=%s&action=add', AdminMenus::GENERATORS_PAGE)));
            exit();
        }

        if ($post['charset'] == '' || !is_string($post['charset'])) {
            AdminNotice::error(__('The charset is invalid.', 'license-manager-for-woocommerce'));
            wp_redirect(admin_url(sprintf('admin.php?page=%s&action=add', AdminMenus::GENERATORS_PAGE)));
            exit();
        }

        if ($post['chunks'] == '' || !is_numeric($post['chunks'])) {
            AdminNotice::error(__('Only integer values allowed for chunks.', 'license-manager-for-woocommerce'));
            wp_redirect(admin_url(sprintf('admin.php?page=%s&action=add', AdminMenus::GENERATORS_PAGE)));
            exit();
        }

        if ($post['chunk_length'] == '' || !is_numeric($post['chunk_length'])) {
            AdminNotice::error(__('Only integer values allowed for chunk length.', 'license-manager-for-woocommerce'));
            wp_redirect(admin_url(sprintf('admin.php?page=%s&action=add', AdminMenus::GENERATORS_PAGE)));
            exit();
        }

        $licenseTags = array();
        if (array_key_exists('license_tags', $post) && $post['license_tags'] !== '') {
            $licenseTags = explode(',', $post['license_tags']);

            for ($i=0; $i<count($licenseTags); $i++) {
                $licenseTags[$i] = trim($licenseTags[$i]);
            }
        }

        // Save the generator.
        $generator = GeneratorResourceRepository::instance()->insert(
            array(
                'name'                => $post['name'],
                'charset'             => $post['charset'],
                'chunks'              => $post['chunks'],
                'chunk_length'        => $post['chunk_length'],
                'times_activated_max' => $post['times_activated_max'],
                'separator'           => $post['separator'],
                'prefix'              => $post['prefix'],
                'suffix'              => $post['suffix'],
                'expires_in'          => $post['expires_in'],
                'license_tags'        => $licenseTags
            )
        );

        if ($generator) {
            AdminNotice::success(__('The generator was added successfully.', 'license-manager-for-woocommerce'));
        }

        else {
            AdminNotice::error(__('There was a problem adding the generator.', 'license-manager-for-woocommerce'));
        }

        wp_redirect(admin_url(sprintf('admin.php?page=%s', AdminMenus::GENERATORS_PAGE)));
        exit();
    }

    /**
     * Update an existing generator.
     */
    public function updateGenerator()
    {
        $this->checkCapability();

        // Verify the nonce.
        check_admin_referer('lmfwc_update_generator');

        $post = wp_unslash($_POST);

        $generatorId = absint($post['id']);

        // Validate request.
        if ($post['name'] == '' || !is_string($post['name'])) {
            AdminNotice::error(__('The Generator name is invalid.', 'license-manager-for-woocommerce'));
            wp_redirect(
                admin_url(
                    sprintf(
                        'admin.php?page=%s&action=edit&id=%d',
                        AdminMenus::GENERATORS_PAGE,
                        $generatorId
                    )
                )
            );
            exit();
        }

        if ($post['charset'] == '' || !is_string($post['charset'])) {
            AdminNotice::error(__('The Generator charset is invalid.', 'license-manager-for-woocommerce'));
            wp_redirect(
                admin_url(
                    sprintf(
                        'admin.php?page=%s&action=edit&id=%d',
                        AdminMenus::GENERATORS_PAGE,
                        $generatorId
                    )
                )
            );
            exit();
        }

        if ($post['chunks'] == '' || !is_numeric($post['chunks'])) {
            AdminNotice::error(__('The Generator chunks are invalid.', 'license-manager-for-woocommerce'));
            wp_redirect(
                admin_url(
                    sprintf(
                        'admin.php?page=%s&action=edit&id=%d',
                        AdminMenus::GENERATORS_PAGE,
                        $generatorId
                    )
                )
            );
            exit();
        }

        if ($post['chunk_length'] == '' || !is_numeric($post['chunk_length'])) {
            AdminNotice::error(__('The Generator chunk length is invalid.', 'license-manager-for-woocommerce'));
            wp_redirect(
                admin_url(
                    sprintf(
                        'admin.php?page=%s&action=edit&id=%d',
                        AdminMenus::GENERATORS_PAGE,
                        $generatorId
                    )
                )
            );
            exit();
        }

        $licenseTags = array();
        if (array_key_exists('license_tags', $post) && $post['license_tags'] !== '') {
            $licenseTags = explode(',', $post['license_tags']);

            for ($i=0; $i<count($licenseTags); $i++) {
                $licenseTags[$i] = trim($licenseTags[$i]);
            }
        }

        // Update the generator.
        $generator = GeneratorResourceRepository::instance()->update(
            $generatorId,
            array(
                'name'                => $post['name'],
                'charset'             => $post['charset'],
                'chunks'              => $post['chunks'],
                'chunk_length'        => $post['chunk_length'],
                'times_activated_max' => $post['times_activated_max'],
                'separator'           => $post['separator'],
                'prefix'              => $post['prefix'],
                'suffix'              => $post['suffix'],
                'expires_in'          => $post['expires_in'],
                'license_tags'        => $licenseTags
            )
        );

        // Redirect according to $result.
        if (!$generator) {
            AdminNotice::error(__('There was a problem updating the generator.', 'license-manager-for-woocommerce'));
        }

        else {
            AdminNotice::success(__('The Generator was updated successfully.', 'license-manager-for-woocommerce'));
        }

        wp_redirect(admin_url(sprintf('admin.php?page=%s', AdminMenus::GENERATORS_PAGE)));
        exit();
    }

    /**
     * Generates a chosen amount of license keys using the selected generator.
     */
    public function generateLicenseKeys()
    {
        $this->checkCapability();

        // Verify the nonce.
        check_admin_referer('lmfwc_generate_license_keys');

        $post = wp_unslash($_POST);

        $generatorId = absint($post['generator_id']);
        $amount      = absint($post['amount']);
        $status      = absint($post['status']);
        $orderId     = null;
        $productId   = null;

        /** @var GeneratorResourceModel $generator */
        $generator = GeneratorResourceRepository::instance()->find($generatorId);

        if (array_key_exists('order_id', $post) && $post['order_id']) {
            $orderId = absint($post['order_id']);
        }

        if (array_key_exists('product_id', $post) && $post['product_id']) {
            $productId = absint($post['product_id']);
        }

        // Validate request.
        if (!$generator) {
            AdminNotice::error(__('The chosen generator does not exist.', 'license-manager-for-woocommerce'));

            wp_redirect(
                admin_url(
                    sprintf(
                        'admin.php?page=%s&action=edit&id=%d',
                        AdminMenus::GENERATORS_PAGE,
                        $generatorId
                    )
                )
            );
            exit();
        }

        if ($orderId && !wc_get_order($orderId)) {
            AdminNotice::error(__('The chosen order does not exist.', 'license-manager-for-woocommerce'));
            wp_redirect(
                admin_url(
                    sprintf(
                        'admin.php?page=%s&action=edit&id=%d',
                        AdminMenus::GENERATORS_PAGE,
                        $generatorId
                    )
                )
            );
            exit();
        }

        if ($productId && !wc_get_product($productId)) {
            AdminNotice::error(__('The chosen product does not exist.', 'license-manager-for-woocommerce'));
            wp_redirect(
                admin_url(
                    sprintf(
                        'admin.php?page=%s&action=edit&id=%d',
                        AdminMenus::GENERATORS_PAGE,
                        $generatorId
                    )
                )
            );
            exit();
        }

        $licenses = apply_filters('lmfwc_generate_license_keys', $amount, $generator);

        // Save the license keys.
        apply_filters(
            'lmfwc_insert_generated_license_keys',
            $orderId,
            $productId,
            $licenses,
            $status,
            $generator
        );

        // Translators: Placeholder 1 is replaced with the number of license keys generated.
        AdminNotice::success(sprintf(__('Successfully generated %d license key(s).', 'license-manager-for-woocommerce'), $amount));

        // Redirect to the generators page after generating license keys.
        wp_redirect(admin_url(sprintf('admin.php?page=%s&action=generate', AdminMenus::GENERATORS_PAGE)));
        exit();
    }

    /**
     * Stops the request unless the current user may manage the plugin.
     */
    private function checkCapability()
    {
        if (!current_user_can('manage_options')) {
            wp_die(
                esc_html__('Insufficient permission', 'license-manager-for-woocommerce'),
                '',
                array('response' => 403)
            );
        }
    }
}
