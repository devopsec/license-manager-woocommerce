<?php

namespace LicenseManagerForWooCommerce;

defined('ABSPATH') || exit;

class Import
{
    /**
     * Import constructor.
     */
    public function __construct()
    {
        add_filter('lmfwc_import_license_keys_file',      array($this, 'importLicenseKeysFile'),      10);
        add_filter('lmfwc_import_license_keys_clipboard', array($this, 'importLicenseKeysClipboard'), 10, 1);
    }

    /**
     * Extracts the license keys from the uploaded CSV/TXT file.
     *
     * @return array|false|null
     *
     * @throws \Exception
     */
    public function importLicenseKeysFile()
    {
        $duplicateLicenseKeys = array();
        $upload               = isset($_FILES['file']) && is_array($_FILES['file']) ? $_FILES['file'] : array();
        $fileName             = isset($upload['name']) && is_string($upload['name']) ? $upload['name'] : '';
        $fileType             = isset($upload['type']) && is_string($upload['type']) ? $upload['type'] : '';
        $filePath             = isset($upload['tmp_name']) && is_string($upload['tmp_name']) ? $upload['tmp_name'] : '';
        $ext                  = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $mimes                = array('application/vnd.ms-excel', 'text/plain', 'text/csv', 'text/tsv');

        // Validate the file extension
        if (!in_array($ext, array('txt', 'csv')) || !in_array($fileType, $mimes)) {
            AdminNotice::error(__('Invalid file type, only TXT and CSV allowed.', 'license-manager-for-woocommerce'));

            wp_redirect(
                sprintf(
                    'admin.php?page=%s&action=import',
                    AdminMenus::LICENSES_PAGE
                )
            );

            exit();
        }

        // Only read files that PHP received through this request's upload.
        if ($filePath === '' || !is_uploaded_file($filePath)) {
            return null;
        }

        $licenseKeys = $this->parseLicenseKeysFile($filePath, $ext);

        // Check for invalid file contents.
        if (!is_array($licenseKeys)) {
            AdminNotice::error(__('Invalid file content.', 'license-manager-for-woocommerce'));

            wp_redirect(
                sprintf(
                    'admin.php?page=%s&action=import',
                    AdminMenus::LICENSES_PAGE
                )
            );
            exit();
        }

        // Check for duplicates
        foreach ($licenseKeys as $i => $licenseKey) {
            if (apply_filters('lmfwc_duplicate', $licenseKey)) {
                unset($licenseKeys[$i]);
                $duplicateLicenseKeys[] = $licenseKey;
                continue;
            }
        }

        if (count($duplicateLicenseKeys) > 0) {
            AdminNotice::warning(
                sprintf(
                    // Translators: Warning message displayed when license keys are skipped because they already exist.
                    __('%d license key(s) skipped because they already exist.', 'license-manager-for-woocommerce'),
                    count($duplicateLicenseKeys)
                )
            );            

            if (count($licenseKeys) === 0) {
                wp_redirect(
                    sprintf(
                        'admin.php?page=%s&action=import',
                        AdminMenus::LICENSES_PAGE
                    )
                );
                exit();
            }
        }

        return array_values($licenseKeys);
    }

    /**
     * Reads the trimmed, non-empty license keys from a TXT or CSV file.
     *
     * @param string $path
     * @param string $ext
     *
     * @return array|false
     */
    public function parseLicenseKeysFile($path, $ext)
    {
        $licenseKeys = array();

        if ($ext === 'txt') {
            $lines = file($path, FILE_IGNORE_NEW_LINES);

            if (!is_array($lines)) {
                return false;
            }

            return $this->cleanLicenseKeys($lines);
        }

        $handle = fopen($path, 'r');

        if ($handle === false) {
            return false;
        }

        while (($data = fgetcsv($handle, 1000, ',')) !== false) {
            if ($data && is_array($data) && count($data) > 0) {
                $licenseKeys[] = $data[0];
            }
        }

        fclose($handle);

        return $this->cleanLicenseKeys($licenseKeys);
    }

    /**
     * Extracts license keys from a string.
     *
     * @param string $clipboard
     * @param string $delimiter
     *
     * @return array
     */
    public function importLicenseKeysClipboard($clipboard)
    {
        return $this->cleanLicenseKeys(explode("\n", $clipboard));
    }

    /**
     * Trims the license keys and drops the empty ones.
     *
     * @param array $licenseKeys
     *
     * @return array
     */
    private function cleanLicenseKeys($licenseKeys)
    {
        $clean = array();

        foreach ($licenseKeys as $licenseKey) {
            $licenseKey = trim((string)$licenseKey);

            if ($licenseKey !== '') {
                $clean[] = $licenseKey;
            }
        }

        return $clean;
    }
}
