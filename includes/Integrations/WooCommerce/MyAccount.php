<?php

namespace LicenseManagerForWooCommerce\Integrations\WooCommerce;

use Dompdf\Dompdf;
use Exception;
use LicenseManagerForWooCommerce\Settings;
use LicenseManagerForWooCommerce\Models\Resources\License;
use LicenseManagerForWooCommerce\Models\Resources\LicenseActivation;
use LicenseManagerForWooCommerce\Repositories\Resources\License as LicenseResourceRepository;
use LicenseManagerForWooCommerce\Repositories\Resources\LicenseActivations as ActivationResourceRepository;
use LicenseManagerForWooCommerce\Enums\ActivationProcessor;

defined('ABSPATH') || exit;

class MyAccount
{
    /**
     * MyAccount constructor.
     */
    public function __construct()
    {
        add_rewrite_endpoint('view-license-keys', EP_ROOT | EP_PAGES);

        add_filter( 'woocommerce_account_menu_items',                 array( $this, 'accountMenuItems'), 10, 1);
        add_action( 'woocommerce_account_view-license-keys_endpoint', array( $this, 'viewLicenseKeys'));
        add_action( 'lmfwc_myaccount_licenses_single_page_end',       array( $this, 'addSingleLicenseActivationsTable' ), 10, 5 );
        add_action( 'wp_loaded',                                      array( $this, 'handleCustomActions'));
    }

    /**
     * Handles the license and activation forms of the "My account" pages.
     *
     * @return void
     */
    public function handleCustomActions() {
        $action = $this->getPostedString('action');
        $nonce  = $this->getPostedString('_wpnonce');

        if ($action === '' || $nonce === '' || !is_user_logged_in()) {
            return;
        }

        switch ($action) {
            case 'activate':
                if (Settings::get('lmfwc_allow_users_to_activate', Settings::SECTION_WOOCOMMERCE)
                    && wp_verify_nonce($nonce, 'lmfwc_myaccount_activate_license')
                ) {
                    $this->activateLicense($this->getPostedString('license'));
                }
                break;
            case 'deactivate':
                if (Settings::get('lmfwc_allow_users_to_deactivate', Settings::SECTION_WOOCOMMERCE)
                    && wp_verify_nonce($nonce, 'lmfwc_myaccount_deactivate_license')
                ) {
                    $this->deactivateActivation($this->getPostedString('token'));
                }
                break;
            case 'reactivate':
                if (Settings::get('lmfwc_allow_users_to_activate', Settings::SECTION_WOOCOMMERCE)
                    && wp_verify_nonce($nonce, 'lmfwc_myaccount_reactivate_license')
                ) {
                    $this->reactivateActivation($this->getPostedString('token'));
                }
                break;
            case 'delete':
                if (wp_verify_nonce($nonce, 'lmfwc_myaccount_delete_license')) {
                    $this->deleteActivation($this->getPostedId('activation_id'), $this->getPostedId('license_id'));
                }
                break;
            case 'lmfwc_download_license_pdf':
                if (Settings::get('lmfwc_download_certificates', Settings::SECTION_WOOCOMMERCE)
                    && wp_verify_nonce($nonce, 'lmfwc_myaccount_download_certificates')
                ) {
                    $this->lmfwcGeneratePDFCertificate($this->getPostedString('license'));
                }
                break;
        }
    }

    /**
     * Adds an activation to a license of the current user.
     *
     * @param string $licenseKey
     *
     * @return void
     */
    private function activateLicense($licenseKey) {
        $license = $this->findLicenseByKey($licenseKey);

        if (!$this->isLicenseOwner($license)) {
            $this->addPermissionDeniedNotice();
            return;
        }

        $result = lmfwc_activate_license($licenseKey, array('source' => ActivationProcessor::WEB));

        if (is_wp_error($result)) {
            wc_add_notice($result->get_error_message(), 'error');
        }
    }

    /**
     * Deactivates an activation of a license of the current user.
     *
     * @param string $token
     *
     * @return void
     */
    private function deactivateActivation($token) {
        $activation = $this->findOwnedActivation('token', $token);

        if (!$activation) {
            $this->addPermissionDeniedNotice();
            return;
        }

        $result = lmfwc_deactivate_license('', array('token' => $activation->getToken()));

        if (is_wp_error($result)) {
            wc_add_notice($result->get_error_message(), 'error');
        }
    }

    /**
     * Reactivates a deactivated activation of a license of the current user.
     *
     * @param string $token
     *
     * @return void
     */
    private function reactivateActivation($token) {
        $activation = $this->findOwnedActivation('token', $token);

        if (!$activation) {
            $this->addPermissionDeniedNotice();
            return;
        }

        $result = lmfwc_reactivate_license($activation->getToken());

        if (is_wp_error($result)) {
            wc_add_notice($result->get_error_message(), 'error');
        }
    }

    /**
     * Deletes an activation of a license of the current user. Deleting a live activation counts as deactivating it.
     *
     * @param int $activationId
     * @param int $licenseId
     *
     * @return void
     */
    private function deleteActivation($activationId, $licenseId) {
        $activation = $this->findOwnedActivation('id', $activationId);

        if (!$activation
            || ($licenseId && $licenseId !== intval($activation->getLicenseId()))
            || (!$activation->getDeactivatedAt()
                && !Settings::get('lmfwc_allow_users_to_deactivate', Settings::SECTION_WOOCOMMERCE))
        ) {
            $this->addPermissionDeniedNotice();
            return;
        }

        if (!lmfwc_delete_activation($activation->getId(), $activation->getLicenseId())) {
            wc_add_notice(__('The activation could not be deleted.', 'license-manager-for-woocommerce'), 'error');
        }
    }

    /**
     * Returns a scalar POST field as a sanitized string, or an empty string.
     *
     * @param string $key
     *
     * @return string
     */
    private function getPostedString($key) {
        if (!isset($_POST[$key]) || !is_scalar($_POST[$key])) {
            return '';
        }

        return sanitize_text_field(wp_unslash($_POST[$key]));
    }

    /**
     * Returns a scalar POST field as a positive integer, or 0.
     *
     * @param string $key
     *
     * @return int
     */
    private function getPostedId($key) {
        if (!isset($_POST[$key]) || !is_scalar($_POST[$key])) {
            return 0;
        }

        return absint($_POST[$key]);
    }

    /**
     * Finds a license by its plain license key.
     *
     * @param string $licenseKey
     *
     * @return bool|License
     */
    private function findLicenseByKey($licenseKey) {
        if (!is_string($licenseKey) || $licenseKey === '') {
            return false;
        }

        return LicenseResourceRepository::instance()->findBy(
            array(
                'hash' => apply_filters('lmfwc_hash', $licenseKey)
            )
        );
    }

    /**
     * Finds an activation whose license belongs to the current user.
     *
     * @param string     $column "id" or "token"
     * @param int|string $value
     *
     * @return bool|LicenseActivation
     */
    private function findOwnedActivation($column, $value) {
        if (empty($value)) {
            return false;
        }

        /** @var LicenseActivation $activation */
        $activation = ActivationResourceRepository::instance()->findBy(
            array(
                $column => $value
            )
        );

        if (!$activation || !$this->isLicenseOwner($activation->getLicense())) {
            return false;
        }

        return $activation;
    }

    /**
     * Checks that the license is assigned to the user, or was bought by the user.
     *
     * @param bool|License $license
     * @param int|null     $userId Defaults to the current user.
     *
     * @return bool
     */
    private function isLicenseOwner($license, $userId = null) {
        if ($userId === null) {
            $userId = get_current_user_id();
        }

        if (!$license || !$userId) {
            return false;
        }

        if (intval($license->getUserId()) === intval($userId)) {
            return true;
        }

        $order = $license->getOrderId() ? wc_get_order($license->getOrderId()) : false;

        return $order && intval($order->get_customer_id()) === intval($userId);
    }

    /**
     * Shows the generic "Permission denied." notice.
     *
     * @return void
     */
    private function addPermissionDeniedNotice() {
        wc_add_notice(__('Permission denied.', 'license-manager-for-woocommerce'), 'error');
    }

        /**
     * Prints out the licenses activation table
     *
     * @param License $license
     * @param $order
     * @param $product
     * @param $dateFormat
     * @param $licenseKey
     *
     * @return string
     */
        public static function addSingleLicenseActivationsTable ( $license, $order = null, $product = null, $dateFormat = null, $licenseKey = null ) {


            if ( is_null( $order ) ) {
                $order = wc_get_order( $license->getOrderId() );
            }

            if ( is_null( $product ) ) {
                $product = wc_get_order( $license->getProductId() );
            }

            if ( is_null( $dateFormat ) ) {
                $dateFormat = get_option( 'date_format' );
            }

            if ( is_null( $licenseKey ) ) {
                $licenseKey = $license->getDecryptedLicenseKey();
            }
            $activations = apply_filters('lmfwc_get_license_activations', $license->getId());

            echo wp_kses(
                wc_get_template_html(
                    'myaccount/single-table-activations.php',
                    array(
                        'license'                    => $license,
                        'license_key'                => $licenseKey,
                        'product'                    => $product,
                        'order'                      => $order,
                        'date_format'                => $dateFormat,
                        'activations'                => $activations,
                        'nonce'                      => wp_create_nonce( 'lmfwc_nonce' ),
                    ),
                    '',
                    LMFWC_TEMPLATES_DIR
                ),
                lmfwc_shapeSpace_allowed_html()
            );
        }

    /**
     * Adds the plugin pages to the "My account" section.
     *
     * @param array $items
     *
     * @return array
     */
    public function accountMenuItems($items)
    {
        $customItems = array();
        $customItems['view-license-keys'] = __('License keys', 'license-manager-for-woocommerce');
        $customItems = array_slice( $items, 0, 2, true ) + $customItems + array_slice( $items, 2, count( $items ), true );
        return $customItems;
    }

    /**
     * Creates an overview of all purchased license keys.
    //  */
    public function viewLicenseKeys() {
        global $wp_query;
        wp_enqueue_style('lmfwc_admin_css', LMFWC_CSS_URL . 'main.css');
        $user_id = get_current_user_id();
        $licenseID = null;
        $page = 1;
        
        if ($wp_query->query['view-license-keys']) {

            $page = intval($wp_query->query['view-license-keys']);
            if ( ! empty( $page ) ) {
                $parts = explode( '/', $page );
                if ( count( $parts ) === 2 && $parts[0] === 'page' ) {
                    $paged = (int) $parts[1];
                } else {
                    $licenseID = sanitize_text_field( $parts[0] );
                }
            }

        }

        

        if(  !$licenseID ) {
            $licenseKeys = apply_filters('lmfwc_get_all_customer_license_keys', $user_id);
            echo wp_kses(
                wc_get_template_html(
                    'myaccount/lmfwc-view-license-keys.php',
                    array(
                        'dateFormat'  => get_option('date_format'),
                        'licenseKeys' => $licenseKeys,
                        'page'        => $page
                    ),
                    '',
                    LMFWC_TEMPLATES_DIR
                ),
                lmfwc_shapeSpace_allowed_html()
            );
        } 
        
        else {

         $license = LicenseResourceRepository::instance()->findBy(
            array(
                'id' => absint( $licenseID )
            )
        );

         if ( ! $this->isLicenseOwner( $license, $user_id ) ) {
            echo sprintf( '<h3>%s</h3>', esc_html__( 'Not found', 'license-manager-for-woocommerce' ) );
            echo sprintf( '<p>%s</p>', esc_html__( 'The license you are looking for is not found.', 'license-manager-for-woocommerce' ) );

            return;

        }

        $decrypted = $license->getDecryptedLicenseKey();
        if (is_wp_error($decrypted)) {
            echo sprintf('<p>%s</p>', esc_html($decrypted->get_error_message()));
        
            return;
        }
        echo wp_kses(
            wc_get_template_html(
                'myaccount/single.php',
                array(
                    'license'     => $license,
                    'license_key' => $license->getDecryptedLicenseKey(),
                    'product'     => ! empty( $license->getProductId() ) ? wc_get_product( $license->getProductId() ) : null,
                    'order'       => ! empty( $license->getOrderId() ) ? wc_get_order( $license->getOrderId() ) : null,
                    'date_format' => get_option( 'date_format' ),
                ),
                '',
                LMFWC_TEMPLATES_DIR
            ),
            lmfwc_shapeSpace_allowed_html()
        );

    }

}

    /**
     * Generate license certificate in PDF
     * @param $license
     *
     * @return void
     */
    public function lmfwcGeneratePDFCertificate( $licenseKey ) {

        $license = $this->findLicenseByKey( $licenseKey );

        /**
         *  Validate customer
         */
        if ( ! $this->isLicenseOwner( $license ) ) {
            wp_die( esc_html__( 'Permission denied.', 'license-manager-for-woocommerce' ) );
        }

        /**
         * Render the template
         */
        $html = wc_get_template_html(
            'myaccount/single-certificate.php',
            $this->lmfwcGetCertificateData( $license ),
            '',
            LMFWC_TEMPLATES_DIR
        );

        /**
         * Output the template
         */

        $pdf = new DOMPDF();
        $pdf->set_option('enable_html5_parser', true);
        $pdf->set_option('isRemoteEnabled', true);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', 'landscape');
        $pdf->render();
        $pdf->stream(date('Y-m-d') . '_license_certificate.pdf', array('attachment'=>true));
        exit;
    }


    /**
     * Return the license certification data
     *
     * @param License $license
     *
     * @return mixed|void
     */
    private function lmfwcGetCertificateData( $license ) {

        /**
         * The data template
         */
        $data = array(
            'title'                => '',
            'logo'                 => '',
            'license_product_name' => '',
            'license_details'      => array(), // eg. array('title' => 'Product Name', 'value' => 'Counter Strike')
        );

        /**
         * Add option to developers to add their own data and skip our data generation process
         */
        $data = apply_filters( 'lmfwc_license_certification_prefilter_data', $data, $license );
        if ( ! empty( $data['is_final'] ) ) {
            return apply_filters( 'lmfwc_license_certification_data', $data, $license );
        }


        /**
         * Get the logo
         */
        $logo = Settings::get( 'lmfwc_company_logo', Settings::SECTION_WOOCOMMERCE );
        if ( ! is_numeric( $logo ) ) {
            $logo = get_theme_mod( 'lmfwc_company_logo' );
        }

        /**
         * Get basic details
         */
        $product  = $license->getProductId() ? wc_get_product( $license->getProductId() ) : null;
        $order    = $license->getOrderId() ? wc_get_order( $license->getOrderId() ) : null;
        $customer = $order ? $order->get_customer_id() : $license->getUserId();


        /**
         * Setup the license details
         */

        
        $expiry_date = $license->getExpiresAt();
        if ( empty( $expiry_date ) ) {
            $expiry_date = esc_html__( 'Never Expires', 'license-manager-for-woocommerce' );
        } else {
            $expiry_date = wp_date( lmfwc_expiration_format(), strtotime( $expiry_date ) );
        }


        $license_details = array(
            array(
                'title' => esc_html__( 'License ID', 'license-manager-for-woocommerce' ),
                'value' => sprintf( '#%d', $license->getId() ),
            ),
            array(
                'title' => esc_html__( 'License Key', 'license-manager-for-woocommerce' ),
                'value' => $license->getDecryptedLicenseKey(),
            ),
            array(
                'title' => esc_html__( 'Expiry Date', 'license-manager-for-woocommerce' ),
                'value' => $expiry_date,
            )
        );
        $customer = $customer ? get_user_by( 'id', $customer ) : false;
        if ( $customer ) {
            $license_details[] = array(
                'title' => esc_html__( 'Licensee', 'license-manager-for-woocommerce' ),
                'value' => sprintf(
                    '%s (#%d - %s)',
                    $customer->display_name,
                    $customer->ID,
                    $customer->user_email
                )
            );
            if ( $order ) {
                $license_details[] = array(
                    'title' => esc_html__( 'Order ID', 'license-manager-for-woocommerce' ),
                    'value' => sprintf( '#%d', $order->get_id() ),
                );
                $license_details[] = array(
                    'title' => esc_html__( 'Order Date', 'license-manager-for-woocommerce' ),
                    'value' => date_i18n( wc_date_format(), strtotime( $order->get_date_paid() ?? '' ) ),
                );
            }
        }
        if ( $product ) {
            $license_details[] = array(
                'title' => esc_html__( 'Product Name', 'license-manager-for-woocommerce' ),
                'value' => $product->get_formatted_name(),
            );
            $license_details[] = array(
                'title' => esc_html__( 'Product URL', 'license-manager-for-woocommerce' ),
                'value' => $product->get_permalink(),
            );
        }

        /**
         * Setup the data
         */
        $data['title']                = get_bloginfo( 'name' );
        $data['logo']                 = is_numeric( $logo ) ? wp_get_attachment_image_url( $logo, 'full' ) : null;
        $data['license_product_name'] = $product ? $product->get_formatted_name() : null;
        $data['license_details']      = $license_details;

        return apply_filters( 'lmfwc_license_certification_data', $data, $license );
    }






}