<?php

namespace LicenseManagerForWooCommerce;

use WP_Error;
use WP_Upgrader;

defined('ABSPATH') || exit;

/**
 * Offers the releases published in the GitHub repository of the plugin as regular WordPress plugin updates.
 */
class Updater
{
    /**
     * GitHub repository which publishes the releases.
     *
     * @var string
     */
    const REPOSITORY = 'devopsec/license-manager-woocommerce';

    /**
     * Name of the release asset which is preferred over the source archive of the release.
     *
     * @var string
     */
    const PACKAGE_NAME = 'license-manager-woocommerce.zip';

    /**
     * Site transient which caches the latest release.
     *
     * @var string
     */
    const TRANSIENT = 'lmfwc_latest_release';

    /**
     * Updater constructor.
     */
    public function __construct()
    {
        add_filter('update_plugins_github.com',  array($this, 'checkForUpdate'),    10, 3);
        add_filter('plugins_api',                array($this, 'pluginInformation'), 10, 3);
        add_filter('upgrader_source_selection',  array($this, 'renameSource'),      10, 4);
    }

    /**
     * Answers the update check WordPress runs for plugins with a github.com "Update URI".
     *
     * @param array|false $update
     * @param array       $pluginData
     * @param string      $pluginFile
     *
     * @return array|false
     */
    public function checkForUpdate($update, $pluginData, $pluginFile)
    {
        if ($pluginFile !== LMFWC_PLUGIN_BASENAME) {
            return $update;
        }

        $release = $this->getLatestRelease();

        if (!$release) {
            return $update;
        }

        return array(
            'id'      => $pluginData['UpdateURI'],
            'slug'    => dirname(LMFWC_PLUGIN_BASENAME),
            'version' => $release['version'],
            'url'     => $release['url'],
            'package' => $release['package']
        );
    }

    /**
     * Provides the content of the "View details" dialog of the plugin.
     *
     * @param false|object|array $result
     * @param string             $action
     * @param object             $args
     *
     * @return false|object|array
     */
    public function pluginInformation($result, $action, $args)
    {
        if ($action !== 'plugin_information'
            || empty($args->slug)
            || $args->slug !== dirname(LMFWC_PLUGIN_BASENAME)
        ) {
            return $result;
        }

        $release = $this->getLatestRelease();

        if (!$release) {
            return $result;
        }

        return (object)array(
            'name'          => 'License Manager for WooCommerce',
            'slug'          => dirname(LMFWC_PLUGIN_BASENAME),
            'version'       => $release['version'],
            'homepage'      => 'https://github.com/' . self::REPOSITORY,
            'download_link' => $release['package'],
            'last_updated'  => $release['published'],
            'sections'      => array(
                'changelog' => wpautop(esc_html($release['notes']))
            )
        );
    }

    /**
     * Gives the unpacked update the directory name of the installed plugin.
     *
     * The source archive of a GitHub release unpacks into a directory named after the commit, which would
     * move the plugin and deactivate it.
     *
     * @param string|WP_Error $source
     * @param string          $remoteSource
     * @param WP_Upgrader     $upgrader
     * @param array           $hookExtra
     *
     * @return string|WP_Error
     */
    public function renameSource($source, $remoteSource, $upgrader, $hookExtra = array())
    {
        global $wp_filesystem;

        if (is_wp_error($source)
            || empty($hookExtra['plugin'])
            || $hookExtra['plugin'] !== LMFWC_PLUGIN_BASENAME
        ) {
            return $source;
        }

        if (!$wp_filesystem->exists(trailingslashit($source) . basename(LMFWC_PLUGIN_BASENAME))) {
            return new WP_Error(
                'lmfwc_update_package',
                __('The update package does not contain License Manager for WooCommerce.', 'license-manager-for-woocommerce')
            );
        }

        $target = trailingslashit($remoteSource) . dirname(LMFWC_PLUGIN_BASENAME);

        if (untrailingslashit($source) === $target) {
            return $source;
        }

        if (!$wp_filesystem->move(untrailingslashit($source), $target, true)) {
            return new WP_Error(
                'lmfwc_update_package',
                __('The update package of License Manager for WooCommerce could not be prepared.', 'license-manager-for-woocommerce')
            );
        }

        return trailingslashit($target);
    }

    /**
     * Retrieves the latest release of the repository.
     *
     * @return array|false Version, package URL, release URL, release notes and publication date
     */
    private function getLatestRelease()
    {
        $forceCheck = is_admin() && isset($_GET['force-check']) && current_user_can('update_plugins');
        $release    = $forceCheck ? false : get_site_transient(self::TRANSIENT);

        if (is_array($release)) {
            return empty($release['version']) ? false : $release;
        }

        $release = $this->requestLatestRelease();

        // A failed request is remembered for a shorter time, to stay within the rate limit of the GitHub API.
        set_site_transient(
            self::TRANSIENT,
            $release ? $release : array(),
            $release ? 12 * HOUR_IN_SECONDS : HOUR_IN_SECONDS
        );

        return $release;
    }

    /**
     * Requests the latest release from the GitHub API.
     *
     * @return array|false
     */
    private function requestLatestRelease()
    {
        /**
         * Filters the arguments of the request to the GitHub API, for example to add an "Authorization" header.
         *
         * The user agent is set explicitly, because the default one of WordPress contains the URL of the site.
         *
         * @param array $requestArgs
         */
        $requestArgs = apply_filters(
            'lmfwc_update_request_args',
            array(
                'timeout'    => 10,
                'user-agent' => 'license-manager-woocommerce',
                'headers'    => array('Accept' => 'application/vnd.github+json')
            )
        );

        $response = wp_remote_get('https://api.github.com/repos/' . self::REPOSITORY . '/releases/latest', $requestArgs);

        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return false;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);

        if (!is_array($data) || empty($data['tag_name']) || !is_string($data['tag_name'])) {
            return false;
        }

        $version = ltrim($data['tag_name'], 'vV');
        $package = isset($data['zipball_url']) ? $data['zipball_url'] : '';

        if (!empty($data['assets']) && is_array($data['assets'])) {
            foreach ($data['assets'] as $asset) {
                if (isset($asset['name'], $asset['browser_download_url']) && $asset['name'] === self::PACKAGE_NAME) {
                    $package = $asset['browser_download_url'];
                    break;
                }
            }
        }

        if (!preg_match('/^\d+(\.\d+){1,3}$/', $version) || !$this->isGitHubUrl($package)) {
            return false;
        }

        return array(
            'version'   => $version,
            'package'   => $package,
            'url'       => isset($data['html_url']) && $this->isGitHubUrl($data['html_url'])
                ? $data['html_url']
                : 'https://github.com/' . self::REPOSITORY,
            'notes'     => isset($data['body']) && is_string($data['body']) ? $data['body'] : '',
            'published' => isset($data['published_at']) && is_string($data['published_at']) ? $data['published_at'] : ''
        );
    }

    /**
     * Checks whether a URL points to GitHub over HTTPS.
     *
     * @param mixed $url
     *
     * @return bool
     */
    private function isGitHubUrl($url)
    {
        if (!is_string($url) || wp_parse_url($url, PHP_URL_SCHEME) !== 'https') {
            return false;
        }

        return in_array(wp_parse_url($url, PHP_URL_HOST), array('github.com', 'api.github.com'), true);
    }
}
