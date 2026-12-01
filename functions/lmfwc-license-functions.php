<?php
/**
 * LicenseManager for WooCommerce - License functions
 *
 * Functions for license key manipulation.
 */

use LicenseManagerForWooCommerce\Enums\LicenseSource;
use LicenseManagerForWooCommerce\Enums\LicenseStatus as LicenseStatusEnum;
use LicenseManagerForWooCommerce\Models\Resources\License as LicenseResourceModel;
use LicenseManagerForWooCommerce\Models\Resources\LicenseActivation as LicenseActivationResourceModel;
use LicenseManagerForWooCommerce\Repositories\Resources\License as LicenseResourceRepository;
use LicenseManagerForWooCommerce\Repositories\Resources\LicenseActivations as ActivationResourceRepository;
use LicenseManagerForWooCommerce\Repositories\Resources\LicenseMeta as LicenseMetaResourceRepository;
use LicenseManagerForWooCommerce\Enums\ActivationProcessor;

defined('ABSPATH') || exit;

/**
 * Adds a new license to the database.
 *
 * @param string $licenseKey  The license key being added
 * @param array  $licenseData Key/value pairs with the license table column names as keys
 *
 * @return bool|LicenseResourceModel
 * @throws Exception
 */
function lmfwc_add_license($licenseKey, $licenseData = array())
{
    $status            = LicenseStatusEnum::INACTIVE;
    $orderId           = null;
    $productId         = null;
    $userId            = null;
    $expiresAt         = null;
    $validFor          = null;
    $timesActivatedMax = null;

    if (array_key_exists('status', $licenseData)) {
        $status = $licenseData['status'];
    }

    if (array_key_exists('order_id', $licenseData)) {
        $orderId = $licenseData['order_id'];
    }

    if (array_key_exists('product_id', $licenseData)) {
        $productId = $licenseData['product_id'];
    }

    if (array_key_exists('user_id', $licenseData)) {
        $userId = $licenseData['user_id'];
    }

    if (array_key_exists('expires_at', $licenseData)) {
        $expiresAt = $licenseData['expires_at'];
    }

    if (array_key_exists('valid_for', $licenseData)) {
        $validFor = $licenseData['valid_for'];
    }

    if (array_key_exists('times_activated_max', $licenseData)) {
        $timesActivatedMax = $licenseData['times_activated_max'];
    }

    if (!in_array($status, LicenseStatusEnum::$status)) {
        throw new Exception('\'status\' array key not valid. Possible values are: 1 for SOLD, 2 for DELIVERED,
            3 for ACTIVE, and 4 for INACTIVE.');
    }

    if (apply_filters('lmfwc_duplicate', $licenseKey)) {
        throw new Exception(esc_html("The license key '{$licenseKey}' already exists."));
    }

    if ($expiresAt !== null) {
        new DateTime($expiresAt);
    }

    // Sold or delivered licenses with a validity period start counting now.
    if (empty($expiresAt)
        && intval($validFor) > 0
        && in_array(intval($status), array(LicenseStatusEnum::SOLD, LicenseStatusEnum::DELIVERED), true)
    ) {
        $expiresAt = gmdate('Y-m-d H:i:s', time() + intval($validFor) * DAY_IN_SECONDS);
    }

    $encryptedLicenseKey = apply_filters('lmfwc_encrypt', $licenseKey);
    $hashedLicenseKey    = apply_filters('lmfwc_hash', $licenseKey);

    $queryData = array(
        'order_id'            => $orderId,
        'product_id'          => $productId,
        'user_id'             => $userId,
        'license_key'         => $encryptedLicenseKey,
        'hash'                => $hashedLicenseKey,
        'expires_at'          => $expiresAt,
        'valid_for'           => $validFor,
        'source'              => LicenseSource::IMPORT,
        'status'              => $status,
        'times_activated_max' => $timesActivatedMax
    );

    /** @var LicenseResourceModel $license */
    $license = LicenseResourceRepository::instance()->insert($queryData);

    if (!$license) {
        return false;
    }

    if (array_key_exists('tags', $licenseData)) {
        $licenseId = $license->getId();
        $errorCreatingMeta = false;

        foreach(explode(',', $licenseData['tags']) as $value) {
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
                    'license_id' => $license->getId()
                )
            );
            return false;
        }
    }

    // Update the stock
    if ($license->getProductId() !== null && $license->getStatus() === LicenseStatusEnum::ACTIVE) {
        apply_filters('lmfwc_stock_increase', $license->getProductId());
    }

    return $license;
}

/**
 * Retrieves a single license from the database.
 *
 * @param string $licenseKey The license key to be deleted.
 *
 * @return bool|LicenseResourceModel
 * @throws Exception
 */
function lmfwc_get_license($licenseKey)
{
    /** @var LicenseResourceModel $license */
    $license = LicenseResourceRepository::instance()->findBy(
        array(
            'hash' => apply_filters('lmfwc_hash', $licenseKey)
        )
    );

    if (!$license) {
        return false;
    }

    return $license;
}

/**
 * Retrieves multiple license keys by a query array.
 *
 * @param array $query Key/value pairs with the license table column names as keys
 *
 * @return bool|LicenseResourceModel[]
 */
function lmfwc_get_licenses($query)
{
    if (array_key_exists('license_key', $query)) {
        $query['hash'] = apply_filters('lmfwc_hash', $query['license_key']);
        unset($query['license_key']);
    }

    return LicenseResourceRepository::instance()->findAllBy($query);
}

/**
 * Updates the specified license.
 *
 * @param string $licenseKey  The license key being updated.
 * @param array  $licenseData Key/value pairs of the updated data.
 *
 * @return bool|LicenseResourceModel
 * @throws Exception
 */
function lmfwc_update_license($licenseKey, $licenseData)
{
    $updateData = array();

    /** @var LicenseResourceModel $oldLicense */
    $oldLicense = LicenseResourceRepository::instance()->findBy(
        array(
            'hash' => apply_filters('lmfwc_hash', $licenseKey)
        )
    );

    if (!$oldLicense) {
        return false;
    }

    // Order ID
    if (array_key_exists('order_id', $licenseData)) {
        if ($licenseData['order_id'] === null) {
            $updateData['order_id'] = null;
        } else {
            $updateData['order_id'] = intval($licenseData['order_id']);
        }
    }

    // Product ID
    if (array_key_exists('product_id', $licenseData)) {
        if ($licenseData['product_id'] === null) {
            $updateData['product_id'] = null;
        } else {
            $updateData['product_id'] = intval($licenseData['product_id']);
        }
    }

    // User ID
    if (array_key_exists('user_id', $licenseData)) {
        if ($licenseData['user_id'] === null) {
            $updateData['user_id'] = null;
        } else {
            $updateData['user_id'] = intval($licenseData['user_id']);
        }
    }

    // License key
    if (array_key_exists('license_key', $licenseData)) {
        // Check for possible duplicates
        if (apply_filters('lmfwc_duplicate', $licenseData['license_key'], $oldLicense->getId())) {
            throw new Exception(esc_html("The license key '{$licenseData['license_key']}' already exists."));
        }

        $updateData['license_key'] = apply_filters('lmfwc_encrypt', $licenseData['license_key']);
        $updateData['hash']        = apply_filters('lmfwc_hash', $licenseData['license_key']);
    }

    // Expires at
    if (array_key_exists('expires_at', $licenseData)) {
        if ($licenseData['expires_at'] !== null) {
            new DateTime($licenseData['expires_at']);
        }

        $updateData['expires_at'] = $licenseData['expires_at'];
    }

    // Valid for
    if (array_key_exists('valid_for', $licenseData)) {
        if ($licenseData['valid_for'] === null) {
            $updateData['valid_for'] = null;
        } else {
            $updateData['valid_for'] = intval($licenseData['valid_for']);
        }
    }

    // Status
    if (array_key_exists('status', $licenseData)) {
        if (!in_array(intval($licenseData['status']), LicenseStatusEnum::$status)) {
            throw new Exception('The \'status\' array key not valid. Possible values are: 1 for SOLD, 2 for
                DELIVERED, 3 for ACTIVE, and 4 for INACTIVE.');
        }

        $updateData['status'] = intval($licenseData['status']);
    }

    // Times activated
    if (array_key_exists('times_activated', $licenseData)) {
        if ($licenseData['times_activated'] === null) {
            $updateData['times_activated'] = null;
        } else {
            $updateData['times_activated'] = intval($licenseData['times_activated']);
        }
    }

    // Times activated max
    if (array_key_exists('times_activated_max', $licenseData)) {
        if ($licenseData['times_activated_max'] === null) {
            $updateData['times_activated_max'] = null;
        } else {
            $updateData['times_activated_max'] = intval($licenseData['times_activated_max']);
        }
    }

    // Update the stock
    if ($oldLicense->getProductId() !== null && $oldLicense->getStatus() === LicenseStatusEnum::ACTIVE) {
        apply_filters('lmfwc_stock_decrease', $oldLicense->getProductId());
    }

    /** @var LicenseResourceModel $license */
    $license = LicenseResourceRepository::instance()->updateBy(
        array(
            'hash' => $oldLicense->getHash()
        ),
        $updateData
    );

    if (!$license) {
        return false;
    }

    $newLicenseHash = apply_filters('lmfwc_hash', $licenseKey);

    if (array_key_exists('hash', $updateData)) {
        $newLicenseHash = $updateData['hash'];
    }

    /** @var LicenseResourceModel $newLicense */
    $newLicense = LicenseResourceRepository::instance()->findBy(
        array(
            'hash' => $newLicenseHash
        )
    );

    if (!$newLicense) {
        return false;
    }

    // Update the stock
    if ($newLicense->getProductId() !== null && $newLicense->getStatus() === LicenseStatusEnum::ACTIVE) {
        apply_filters('lmfwc_stock_increase', $newLicense->getProductId());
    }

    return $newLicense;
}

/**
 * Deletes the specified license.
 *
 * @param string $licenseKey The license key to be deleted.
 *
 * @return bool
 * @throws Exception
 */
function lmfwc_delete_license($licenseKey)
{
    /** @var LicenseResourceModel $oldLicense */
    $oldLicense = LicenseResourceRepository::instance()->findBy(
        array(
            'hash' => apply_filters('lmfwc_hash', $licenseKey)
        )
    );

    if (!$oldLicense) {
        return false;
    }

    $deleted = LicenseResourceRepository::instance()->deleteBy(
        array(
            'id' => $oldLicense->getId()
        )
    );

    if (!$deleted) {
        return false;
    }

    LicenseMetaResourceRepository::instance()->deleteBy(
        array(
            'license_id' => $oldLicense->getId()
        )
    );
    ActivationResourceRepository::instance()->deleteBy(
        array(
            'license_id' => $oldLicense->getId()
        )
    );

    // Update the stock
    if ($oldLicense->getProductId() !== null && $oldLicense->getStatus() === LicenseStatusEnum::ACTIVE) {
        apply_filters('lmfwc_stock_decrease', $oldLicense->getProductId());
    }

    return true;
}

/**
 * Checks whether a license may be (re)activated: its status must allow it and it must not be expired.
 *
 * @param LicenseResourceModel $license The license to check.
 *
 * @return bool|WP_Error
 */
function lmfwc_check_license_activatable($license)
{
    $statuses = apply_filters(
        'lmfwc_activatable_license_statuses',
        array(
            LicenseStatusEnum::SOLD,
            LicenseStatusEnum::DELIVERED,
            LicenseStatusEnum::ACTIVE
        ),
        $license
    );

    if (!in_array(intval($license->getStatus()), array_map('intval', (array)$statuses), true)) {
        return new WP_Error(
            'lmfwc_rest_license_inactive',
            __('The license key is not active and cannot be activated.', 'license-manager-for-woocommerce'),
            array('status' => 403)
        );
    }

    if ($expiresAt = $license->getExpiresAt()) {
        try {
            $dateExpiresAt = new DateTime($expiresAt, new DateTimeZone('UTC'));
            $dateNow       = new DateTime('now', new DateTimeZone('UTC'));
        } catch (Exception $e) {
            return new WP_Error('lmfwc_rest_license_expired', $e->getMessage());
        }

        if ($dateNow > $dateExpiresAt) {
            return new WP_Error(
                'lmfwc_rest_license_expired',
                sprintf(
                    __('The license Key expired on %s (UTC).', 'license-manager-for-woocommerce'),
                    $expiresAt
                ),
                array('status' => 404)
            );
        }
    }

    return true;
}

/**
 * Atomically takes one activation slot of a license, unless "times_activated_max" is reached.
 *
 * The counter is raised to at least the number of live activations before it is compared, so a counter that is
 * too low can never allow more activations than the maximum.
 *
 * @param int $licenseId The license ID.
 *
 * @return bool
 */
function lmfwc_reserve_activation_slot($licenseId)
{
    global $wpdb;

    $licensesTable    = LicenseResourceRepository::instance()->getTable();
    $activationsTable = ActivationResourceRepository::instance()->getTable();
    $liveActivations  = "(SELECT COUNT(*) FROM {$activationsTable} WHERE license_id = %d AND deactivated_at IS NULL)";

    $updated = $wpdb->query(
        $wpdb->prepare(
            "UPDATE {$licensesTable}
            SET
                times_activated = GREATEST(COALESCE(times_activated, 0), {$liveActivations}) + 1,
                updated_at = %s,
                updated_by = %d
            WHERE
                id = %d
                AND (
                    times_activated_max IS NULL
                    OR times_activated_max = 0
                    OR GREATEST(COALESCE(times_activated, 0), {$liveActivations}) < times_activated_max
                );",
            $licenseId,
            gmdate('Y-m-d H:i:s'),
            get_current_user_id(),
            $licenseId,
            $licenseId
        )
    );

    return $updated === 1;
}

/**
 * Gives back activation slots of a license, never going below zero.
 *
 * @param int $licenseId The license ID.
 * @param int $count     Number of slots to give back.
 *
 * @return bool
 */
function lmfwc_release_activation_slots($licenseId, $count = 1)
{
    global $wpdb;

    $licensesTable = LicenseResourceRepository::instance()->getTable();
    $count         = absint($count);

    $updated = $wpdb->query(
        $wpdb->prepare(
            "UPDATE {$licensesTable}
            SET
                times_activated = CASE WHEN COALESCE(times_activated, 0) > %d THEN times_activated - %d ELSE 0 END,
                updated_at = %s,
                updated_by = %d
            WHERE id = %d;",
            $count,
            $count,
            gmdate('Y-m-d H:i:s'),
            get_current_user_id(),
            $licenseId
        )
    );

    return $updated !== false;
}

/**
 * Marks a live activation as deactivated and gives its slot back to the license.
 *
 * @param LicenseActivationResourceModel $activation The activation to deactivate.
 *
 * @return bool False when the activation was not live (anymore).
 */
function lmfwc_deactivate_activation_record($activation)
{
    global $wpdb;

    $activationsTable = ActivationResourceRepository::instance()->getTable();
    $now              = gmdate('Y-m-d H:i:s');

    $updated = $wpdb->query(
        $wpdb->prepare(
            "UPDATE {$activationsTable} SET deactivated_at = %s, updated_at = %s WHERE id = %d AND deactivated_at IS NULL;",
            $now,
            $now,
            $activation->getId()
        )
    );

    if ($updated !== 1) {
        return false;
    }

    lmfwc_release_activation_slots($activation->getLicenseId());

    return true;
}

/**
 * Builds the license array returned by the activation functions.
 *
 * @param LicenseResourceModel                                    $license     The license.
 * @param LicenseActivationResourceModel|LicenseActivationResourceModel[] $activations Activation(s) to include.
 *
 * @return array
 */
function lmfwc_activation_response($license, $activations)
{
    $activationData = array();

    foreach (is_array($activations) ? $activations : array($activations) as $activation) {
        $data = $activation->toArray();

        if (isset($data['meta_data'])) {
            $data['meta_data'] = maybe_unserialize($data['meta_data']);
        }

        $activationData[] = $data;
    }

    $licenseData = $license->toArray();
    $licenseData['activationData'] = is_array($activations) ? $activationData : $activationData[0];
    // Remove the hash and decrypt the license key
    unset($licenseData['hash']);
    $licenseData['licenseKey'] = $license->getDecryptedLicenseKey();

    return $licenseData;
}

/**
 * Activates a license: adds an activation and increments the "times_activated" column, if "times_activated_max"
 * allows it. With a "token" argument, the deactivated activation of this license is reactivated instead.
 *
 * @param string $licenseKey The license key to be activated.
 * @param array  $args       Optional "token", "label", "source" and "meta_data" (array).
 *
 * @return array|WP_Error
 */
function lmfwc_activate_license($licenseKey, $args)
{
    try {
        /** @var LicenseResourceModel $license */
        $license = LicenseResourceRepository::instance()->findBy(
            array(
                'hash' => apply_filters('lmfwc_hash', $licenseKey)
            )
        );
    } catch (Exception $e) {
        return new WP_Error(
            'lmfwc_rest_data_error',
            $e->getMessage(),
            array('status' => 404)
        );
    }

    if (!$license) {
        return new WP_Error(
            'lmfwc_rest_data_error',
            sprintf(
                __('License Key: %s could not be found.', 'license-manager-for-woocommerce'),
                $licenseKey
            ),
            array('status' => 404)
        );
    }

    $activatable = lmfwc_check_license_activatable($license);

    if (is_wp_error($activatable)) {
        return $activatable;
    }

    if (isset($args['token']) && !empty($args['token'])) {
        return lmfwc_reactivate_license($args['token'], $license->getId());
    }

    $newToken = lmfwc_generateToken($licenseKey);

    if (is_null($newToken)) {
        return new WP_Error(
            'data_error',
            sprintf(
                __('Unable to generate activation token hash for license: %s', 'license-manager-for-woocommerce'),
                $licenseKey
            ),
            array('status' => 404)
        );
    }

    if (!lmfwc_reserve_activation_slot($license->getId())) {
        return new WP_Error(
            'lmfwc_rest_data_error',
            sprintf(
                __('License Key: %s reached maximum activation count.', 'license-manager-for-woocommerce'),
                $licenseKey
            ),
            array('status' => 404)
        );
    }

    $activationParams = array(
        'license_id' => $license->getId(),
        'token'      => $newToken,
        'source'     => isset($args['source']) ? $args['source'] : ActivationProcessor::API,
        'ip_address' => lmfwc_clientIp(),
        'user_agent' => lmfwc_userAgent()
    );

    if (isset($args['label']) && !empty($args['label'])) {
        $activationParams['label'] = $args['label'];
    }

    // The repository serializes the array on storage.
    if (isset($args['meta_data']) && is_array($args['meta_data'])) {
        $activationParams['meta_data'] = $args['meta_data'];
    } elseif (isset($args['meta']) && is_array($args['meta'])) {
        $activationParams['meta_data'] = $args['meta'];
    }

    try {
        /** @var LicenseActivationResourceModel $licenseActivation */
        $licenseActivation = ActivationResourceRepository::instance()->insert($activationParams);
    } catch (Exception $e) {
        $licenseActivation = false;
    }

    if (!$licenseActivation) {
        lmfwc_release_activation_slots($license->getId());

        return new WP_Error(
            'server_error',
            __('Unable to activate key', 'license-manager-for-woocommerce'),
            array('status' => 500)
        );
    }

    /** @var LicenseResourceModel $updatedLicense */
    $updatedLicense = LicenseResourceRepository::instance()->find($license->getId());
    $licenseData    = lmfwc_activation_response($updatedLicense, $licenseActivation);

    return apply_filters('lmfwc_activate_license_data', $licenseData);
}

/**
 * Deactivates a single activation (by its "token" argument) or all activations of a license, and decrements the
 * "times_activated" column accordingly.
 *
 * @param string $licenseKey The license key to be deactivated.
 * @param array  $args       Optional "token" of the activation to deactivate.
 *
 * @return array|WP_Error
 */
function lmfwc_deactivate_license($licenseKey, $args)
{
    if (isset($args['token']) && !empty($args['token'])) {
        $token      = is_string($args['token']) ? $args['token'] : '';
        $activation = false;
        $notFound   = new WP_Error(
            'lmfwc_rest_data_error',
            sprintf(
                __('Activation Token: %s could not be found or is deactivated.', 'license-manager-for-woocommerce'),
                $token
            ),
            array('status' => 404)
        );

        $query = array(
            'token'          => $token,
            'deactivated_at' => null
        );

        try {
            // A given license key must own the token.
            if (!empty($licenseKey)) {
                /** @var LicenseResourceModel $license */
                $license = LicenseResourceRepository::instance()->findBy(
                    array(
                        'hash' => apply_filters('lmfwc_hash', $licenseKey)
                    )
                );

                $query['license_id'] = $license ? $license->getId() : 0;
            }

            if ($token !== '') {
                /** @var LicenseActivationResourceModel $activation */
                $activation = ActivationResourceRepository::instance()->findBy($query);
            }
        } catch (Exception $e) {
            return new WP_Error(
                'lmfwc_rest_data_error',
                $e->getMessage(),
                array('status' => 404)
            );
        }

        $license = $activation ? $activation->getLicense() : false;

        if (!$license || !lmfwc_deactivate_activation_record($activation)) {
            return $notFound;
        }

        /** @var LicenseResourceModel $updatedLicense */
        $updatedLicense    = LicenseResourceRepository::instance()->find($license->getId());
        $updatedActivation = ActivationResourceRepository::instance()->find($activation->getId());

        return lmfwc_activation_response($updatedLicense, $updatedActivation);
    }

    if (empty($licenseKey)) {
        return new WP_Error(
            'lmfwc_rest_data_error',
            __('License key is invalid.', 'license-manager-for-woocommerce'),
            array('status' => 404)
        );
    }

    try {
        /** @var LicenseResourceModel $license */
        $license = LicenseResourceRepository::instance()->findBy(
            array(
                'hash' => apply_filters('lmfwc_hash', $licenseKey)
            )
        );
    } catch (Exception $e) {
        return new WP_Error(
            'lmfwc_rest_data_error',
            $e->getMessage(),
            array('status' => 404)
        );
    }

    if (!$license) {
        return new WP_Error(
            'lmfwc_rest_data_error',
            sprintf(
                __('License Key: %s could not be found or is deactivated.', 'license-manager-for-woocommerce'),
                $licenseKey
            ),
            array('status' => 404)
        );
    }

    global $wpdb;

    $activationsTable = ActivationResourceRepository::instance()->getTable();
    $now              = gmdate('Y-m-d H:i:s');

    $deactivated = $wpdb->query(
        $wpdb->prepare(
            "UPDATE {$activationsTable} SET deactivated_at = %s, updated_at = %s WHERE license_id = %d AND deactivated_at IS NULL;",
            $now,
            $now,
            $license->getId()
        )
    );

    if ($deactivated === false) {
        return new WP_Error(
            'lmfwc_rest_data_error',
            $wpdb->last_error,
            array('status' => 404)
        );
    }

    if (!$deactivated && !$license->getTimesActivated()) {
        return new WP_Error(
            'lmfwc_rest_data_error',
            sprintf(
                __('License Key: %s has not been activated yet.', 'license-manager-for-woocommerce'),
                $licenseKey
            ),
            array('status' => 404)
        );
    }

    // Without live activations the whole counter is given back.
    lmfwc_release_activation_slots(
        $license->getId(),
        $deactivated ? $deactivated : $license->getTimesActivated()
    );

    /** @var LicenseResourceModel $updatedLicense */
    $updatedLicense = LicenseResourceRepository::instance()->find($license->getId());
    $activations    = ActivationResourceRepository::instance()->findAllBy(
        array(
            'license_id' => $license->getId()
        )
    );

    return lmfwc_activation_response($updatedLicense, $activations);
}

/**
 * Deletes an activation of a license and gives its slot back if it was live.
 *
 * @param int $activation_id The activation ID.
 * @param int $license_id    The ID of the license owning the activation.
 *
 * @return bool|LicenseResourceModel
 */
function lmfwc_delete_activation($activation_id, $license_id)
{
    if (!is_scalar($activation_id) || !is_scalar($license_id) || !absint($activation_id) || !absint($license_id)) {
        return false;
    }

    /** @var LicenseActivationResourceModel $activation */
    $activation = ActivationResourceRepository::instance()->findBy(
        array(
            'id'         => absint($activation_id),
            'license_id' => absint($license_id)
        )
    );

    if (!$activation) {
        return false;
    }

    lmfwc_deactivate_activation_record($activation);

    if (!ActivationResourceRepository::instance()->delete($activation->getId())) {
        return false;
    }

    return LicenseResourceRepository::instance()->find($activation->getLicenseId());
}

/**
 * Reactivates a deactivated activation and increments the "times_activated" column, if the license status,
 * expiry and "times_activated_max" allow it.
 *
 * @param string   $activation_token The token of the activation to be reactivated.
 * @param int|null $license_id       When given, the activation must belong to this license.
 *
 * @return array|WP_Error
 */
function lmfwc_reactivate_license($activation_token, $license_id = null)
{
    $activation = false;
    $token      = is_string($activation_token) ? $activation_token : '';
    $query      = array(
        'token' => $token
    );

    if ($license_id !== null) {
        $query['license_id'] = absint($license_id);
    }

    try {
        if ($token !== '') {
            /** @var LicenseActivationResourceModel $activation */
            $activation = ActivationResourceRepository::instance()->findBy($query);
        }
    } catch (Exception $e) {
        return new WP_Error(
            'lmfwc_rest_data_error',
            $e->getMessage(),
            array('status' => 404)
        );
    }

    $license = $activation ? $activation->getLicense() : false;

    if (!$license) {
        return new WP_Error(
            'lmfwc_rest_data_error',
            sprintf(
                __('Activation Token: %s could not be found.', 'license-manager-for-woocommerce'),
                $token
            ),
            array('status' => 404)
        );
    }

    $activatable = lmfwc_check_license_activatable($license);

    if (is_wp_error($activatable)) {
        return $activatable;
    }

    $alreadyActive = new WP_Error(
        'lmfwc_rest_data_error',
        sprintf(
            __('Activation Token: %s is already activated.', 'license-manager-for-woocommerce'),
            $token
        ),
        array('status' => 404)
    );

    if (!$activation->getDeactivatedAt()) {
        return $alreadyActive;
    }

    if (!lmfwc_reserve_activation_slot($license->getId())) {
        return new WP_Error(
            'lmfwc_rest_data_error',
            sprintf(
                __('License Key: %s reached maximum activation count.', 'license-manager-for-woocommerce'),
                $license->getDecryptedLicenseKey()
            ),
            array('status' => 404)
        );
    }

    global $wpdb;

    $activationsTable = ActivationResourceRepository::instance()->getTable();

    $reactivated = $wpdb->query(
        $wpdb->prepare(
            "UPDATE {$activationsTable} SET deactivated_at = NULL, updated_at = %s WHERE id = %d AND deactivated_at IS NOT NULL;",
            gmdate('Y-m-d H:i:s'),
            $activation->getId()
        )
    );

    if ($reactivated !== 1) {
        lmfwc_release_activation_slots($license->getId());

        return $alreadyActive;
    }

    /** @var LicenseResourceModel $updatedLicense */
    $updatedLicense    = LicenseResourceRepository::instance()->find($license->getId());
    $updatedActivation = ActivationResourceRepository::instance()->find($activation->getId());

    return lmfwc_activation_response($updatedLicense, $updatedActivation);
}

    /**
     * Generates activation token
     *
     * @param $licenseKey
     *
     * @return string|null
     */
    function lmfwc_generateToken( $licenseKey ) {
        $token    = apply_filters('lmfwc_activation_hash',  $licenseKey );
        $reps     = 0;
        $max_reps = 20;
        while ( true ) {
            if ( (int) ActivationResourceRepository::instance()->countBy( [ 'token' => $token ] ) === 0 ) {
                break;
            } else if ( $reps > $max_reps ) {
                $token = null; // Do not enter in infinite loop.
                break;
            } else {
                $token = apply_filters('lmfwc_activation_hash',  $licenseKey );
            }
            $reps ++;
        }

        return $token;
    }

    /**
     * Returns the client IP address (REMOTE_ADDR). Proxy headers can be spoofed by the client, so sites behind a
     * trusted reverse proxy resolve the real address with the "lmfwc_client_ip" filter.
     *
     * @return string|null
     */
    function lmfwc_clientIp() {
        $addr = null;

        if ( isset( $_SERVER['REMOTE_ADDR'] ) && filter_var( wp_unslash( $_SERVER['REMOTE_ADDR'] ), FILTER_VALIDATE_IP ) ) {
            $addr = wp_unslash( $_SERVER['REMOTE_ADDR'] );
        }

        return apply_filters( 'lmfwc_client_ip', $addr );
    }

    /**
     * Return the client user agent
     */
    function lmfwc_userAgent() {
        return isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field($_SERVER['HTTP_USER_AGENT']) : null;
    }