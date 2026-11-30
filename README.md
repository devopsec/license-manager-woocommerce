# License Manager for WooCommerce (fork) #

## Description ##
The License Manager for WooCommerce allows you to easily sell and manage Digital License Keys. With features like the bulk importer, automatic delivery, automatic stock management, and database encryption, your business will now run easier than ever.

This repository is a fork of [wpexpertsio/license-manager-woocommerce](https://github.com/wpexpertsio/license-manager-woocommerce). It includes the upstream releases up to 3.0.9 and differs from them in the following ways:

* The Freemius SDK integration, the donate link, the rating request and the promotion of the Pro edition are removed.
* The plugin header sets `Update URI: false`, so WordPress does not offer the upstream releases from the WordPress plugin directory as updates of this fork.
* Licenses and generators support tags (see [License tags](#license-tags)).
* The *My Account* license list shows every license owned by the customer, including licenses without an order or a product.

## Features ##
* Automatically sell and deliver license keys through WooCommerce
* Automatically manage the stock for licensed products
* Activate, deactivate, and check your licenses through the REST API
* Manually resend license keys
* Add and import license keys and assign them to WooCommerce products
* Import license keys by file upload
* Export license keys as PDF or CSV
* Manage the status of your license keys
* Create license key generators with custom parameters
* Assign a generator to one (or more!) WooCommerce product(s), these products then automatically create a license key whenever they are sold.
* Tag license keys, and let generators tag the license keys they create
* Let customers view their license keys, activations and license certificates on the *My Account* page

## Requirements ##
* WordPress 4.7 or newer
* WooCommerce 5.0 or newer
* PHP 7.0 or newer with the `openssl` and `json` extensions
* MySQL 5.7.8 / MariaDB 10.2.7 or newer (the generators table uses a `JSON` column)

## Installation ##
1. Copy or clone this repository to `wp-content/plugins/license-manager-for-woocommerce`.
1. Activate the plugin through the *Plugins* page in WordPress.
1. Configure the plugin on the *WooCommerce* → *Settings* → *License Manager* tab.

The Composer dependencies are committed in `vendor/`, so no build step is needed. License keys, generators and activations are managed from the *License Keys*, *Generators* and *Activations* pages in the *WooCommerce* menu.

## License tags ##
A license key can carry any number of free-text tags. Tags are stored in the license meta table under the `license_tag` meta key.

* Tags are entered as a comma separated list when adding, editing or importing license keys.
* A generator can define tags, which are applied to every license key it creates.
* The license key list shows the tags of each license key and can be filtered by tag.
* The REST API returns the tags of a license key in the `tags` field.

## Database ##
The plugin creates the tables `lmfwc_licenses`, `lmfwc_generators`, `lmfwc_api_keys`, `lmfwc_licenses_meta` and `lmfwc_activations` (prefixed with the WordPress table prefix). The schema version is stored in the `lmfwc_db_version` option; the scripts in `migrations/` are applied automatically when the stored version is lower than the version of the installed plugin.

The schema version of this fork is 110, one ahead of upstream 3.0.9 (109): migration 110 adds the `license_tags` column to the generators table. A site that switches from the upstream plugin to this fork keeps its stored version, and the missing migration runs on the next page load.

## API Documentation ##
The plugin also offers additional endpoints for manipulating licenses and generator resources. These routes are authorized via API keys (generated through the plugin settings) and accessed via the WordPress API. The upstream [API documentation](https://www.licensemanager.at/docs/rest-api/getting-started/api-keys) applies to this fork as well.

## Important Notice ##
The plugin will create two files inside the wp-content/uploads/lmfwc-files folder. These files (defuse.txt and secret.txt) contain cryptographic secrets which are automatically generated if they don’t exist. These cryptographic secrets are used to encrypt, decrypt and hash your license keys. Once they are generated please back them up somewhere safe. In case you lose these two files your encrypted license keys inside the database will remain forever lost!

## Changelog ##
See [CHANGELOG.md](CHANGELOG.md).

## Contribute ##
* Report bugs and propose changes through the issues and pull requests of this repository.
* Changes that are not specific to this fork are best contributed to the upstream project.
