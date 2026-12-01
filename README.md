# License Manager for WooCommerce (fork) #

## Description ##
The License Manager for WooCommerce allows you to easily sell and manage Digital License Keys. With features like the bulk importer, automatic delivery, automatic stock management, and database encryption, your business will now run easier than ever.

This repository is a fork of [wpexpertsio/license-manager-woocommerce](https://github.com/wpexpertsio/license-manager-woocommerce). It includes the upstream releases up to 3.0.9 and differs from them in the following ways:

* The Freemius SDK integration, the donate link, the rating request and the promotion of the Pro edition are removed.
* The plugin has its own slug (`license-manager-woocommerce`) and is updated from the releases of this repository, not from the WordPress plugin directory (see [Updates](#updates)).
* The admin pages load select2 and the jQuery UI theme from `assets/vendor/` instead of third-party CDNs.
* Licenses and generators support tags (see [License tags](#license-tags)).
* The *My Account* license list shows every license owned by the customer: the licenses assigned to them and the licenses of their orders, including licenses without an order or a product.
* Subscription renewals can renew the existing license keys instead of issuing new ones (see [Subscription renewals](#subscription-renewals)).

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
* Renew the license keys of a WooCommerce Subscriptions subscription in place

## Requirements ##
* WordPress 4.7 or newer
* WooCommerce 5.0 or newer
* PHP 7.0 or newer with the `openssl` and `json` extensions
* MySQL 5.7.8 / MariaDB 10.2.7 or newer (the generators table uses a `JSON` column)

## Installation ##
1. Copy or clone this repository to `wp-content/plugins/license-manager-woocommerce`.
1. Activate the plugin through the *Plugins* page in WordPress.
1. Configure the plugin on the *WooCommerce* → *Settings* → *License Manager* tab.

The Composer dependencies are committed in `vendor/`, so no build step is needed. License keys, generators and activations are managed from the *License Keys*, *Generators* and *Activations* pages in the *WooCommerce* menu.

### Upgrading from 3.1.0 or older ###
Up to version 3.1.0 the main plugin file was `license-manager-for-woocommerce.php`, the same as upstream. It is now `license-manager-woocommerce.php`. Replace the plugin files in place: a loader with the old file name stays in the repository, and on the first page load it switches the activation, the network activation and the auto-update setting of the site to the new file. The plugin does not have to be deactivated, and the name of its directory does not matter. Renaming the directory to `license-manager-woocommerce` is optional; WordPress deactivates a plugin whose directory is renamed, so activate it again afterwards (settings and data are kept).

## Updates ##
The `Update URI` header of the plugin points to this repository, so WordPress (5.8 or newer) never offers a release of the upstream plugin as an update. Instead the plugin answers the regular update check of WordPress with the latest [release](https://github.com/devopsec/license-manager-woocommerce/releases) of this repository. Updates then show up, install and auto-update like those of any other plugin.

To publish an update, create a GitHub release whose tag is the new version (`v3.2.1` or `3.2.1`) and whose plugin header carries the same version. The update package is the release asset named `license-manager-woocommerce.zip` if there is one, otherwise the source archive of the release; either way the plugin stays in the directory it is installed in.

The latest release is requested from `api.github.com` at most every 12 hours, without sending the address of the site. The request can be changed with the `lmfwc_update_request_args` filter, for example to add an `Authorization` header for a private repository.

## License tags ##
A license key can carry any number of free-text tags. Tags are stored in the license meta table under the `license_tag` meta key.

* Tags are entered as a comma separated list when adding, editing or importing license keys.
* A generator can define tags, which are applied to every license key it creates.
* The license key list shows the tags of each license key and can be filtered by tag.
* The REST API returns the tags of a license key in the `tags` field.

## Subscription renewals ##
With [WooCommerce Subscriptions](https://woocommerce.com/products/woocommerce-subscriptions/), every renewal payment creates a renewal order. By default a renewal order is handled like any other order and receives new license keys.

Turn on *WooCommerce* → *Settings* → *License Manager* → *WooCommerce* → *Subscription renewals* to renew the existing license keys instead. When a renewal order reaches an order status that delivers license keys, the plugin then:

* looks up the sold or delivered license keys that the earlier orders of the subscription (parent, renewal and switch orders) received for the product of the order item, newest first, up to the quantity of the order item multiplied by the delivered quantity of the product;
* extends the expiry date of each of these license keys:
    * a license key with a validity period (*Valid for*, or *Expires in* of its generator) is extended by that number of days, counted from its current expiry date, or from today if it has already expired;
    * a license key without a validity period is extended by one billing period of the subscription;
    * a license key without an expiry date does not expire and is left as it is;
* issues new license keys only for the part of the quantity that has no renewable license key, for example after the quantity of the subscription was increased, or when a license key was deactivated or returned to stock.

The license key, its order, owner, status, activations and tags stay as they are. The renewal order lists the renewed license keys on the order page, in the e-mails and in the admin order screen, stores their IDs in the `lmfwc_renewed_licenses` order meta (grouped by order item ID) and receives an order note. The `lmfwc_event_post_order_license_keys` action of a renewal order only contains newly issued license keys; use `lmfwc_licenses_renewed` for the renewed ones.

The validity period should be at least as long as the billing period of the subscription, otherwise a license key expires before the renewal payment is due. License keys are matched to a subscription through its orders and the product, so two subscriptions that share a parent order and a product also share their license keys for renewals. Refunding or cancelling a renewal order does not shorten the license keys it renewed.

| Hook | Type | Purpose |
| --- | --- | --- |
| `lmfwc_renew_licenses_in_place` | filter | Turn the in-place renewal on or off for an order item (`$enabled, $order, $orderItem`). |
| `lmfwc_renewed_license_expires_at` | filter | Change the new expiry date: a GMT `Y-m-d H:i:s` string, `null` for no expiry, or `false` to issue a new license key instead (`$expiresAt, $license, $subscription, $order`). |
| `lmfwc_renewable_license_statuses` | filter | License key statuses that are renewed, sold and delivered by default (`$statuses, $subscription, $order`). |
| `lmfwc_renew_order_item_licenses` | filter | Number of license keys of an order item that do not have to be issued (`$renewedAmount, $order, $orderItem, $neededAmount`). |
| `lmfwc_licenses_renewed` | action | Runs after license keys were renewed (`$renewedLicenseIds, $order, $orderItem`). |

## Database ##
The plugin creates the tables `lmfwc_licenses`, `lmfwc_generators`, `lmfwc_api_keys`, `lmfwc_licenses_meta` and `lmfwc_activations` (prefixed with the WordPress table prefix). The schema version is stored in the `lmfwc_db_version` option; the scripts in `migrations/` are applied automatically when the stored version is lower than the version of the installed plugin.

The schema version of this fork is 111, two ahead of upstream 3.0.9 (109): migration 110 adds the `license_tags` column to the generators table, migration 111 adds indexes for the lookups by license key hash, order, user, product, activation token and license meta. A site that switches from the upstream plugin to this fork keeps its stored version, and the missing migrations run on the next page load.

Activating the plugin keeps existing settings. Deleting the plugin keeps the tables and settings, unless `define('LMFWC_REMOVE_ALL_DATA', true);` is set in `wp-config.php`.

## API Documentation ##
The plugin also offers additional endpoints for manipulating licenses and generator resources. These routes are authorized via API keys (generated through the plugin settings) and accessed via the WordPress API. The upstream [API documentation](https://www.licensemanager.at/docs/rest-api/getting-started/api-keys) applies to this fork as well.

### Differences from the upstream API ###
* Every route requires an authenticated API key (or a logged-in administrator); requests without permission get `401`/`403` with the code `lmfwc_rest_forbidden`.
* `activate` and `deactivate` are still `GET` routes but need an API key with write permission, and return an error status instead of `success: true` when they fail. Inactive license keys cannot be activated.
* `validate` returns `404` for an unknown license key, only matches a `token` of that license key, always returns `activationData` as an array and adds `expiresAt` and `isExpired`.
* `GET /licenses` accepts `page` and `per_page` (1-100) and then sends the `X-WP-Total` and `X-WP-TotalPages` headers.
* Creating a license key without `status` creates an inactive one; creating a generator accepts `license_tags`.
* Activation meta data is sent, stored and returned as `meta_data`.
* License keys carry their tags in the `tags` field.

## Developer hooks ##
In addition to the hooks of the upstream plugin and those listed under [Subscription renewals](#subscription-renewals):

| Hook | Type | Purpose |
| --- | --- | --- |
| `lmfwc_activatable_license_statuses` | filter | Statuses in which a license key can be activated: sold, delivered and active by default (`$statuses, $license`). |
| `lmfwc_client_ip` | filter | IP address stored with an activation, `REMOTE_ADDR` by default. |
| `lmfwc_order_lock_timeout` | filter | Seconds a request waits for another request that issues the license keys of the same order, 10 by default (`$timeout, $orderId`). |
| `lmfwc_update_request_args` | filter | Arguments of the request for the latest release (see [Updates](#updates)). |

## Important Notice ##
The plugin will create two files inside the wp-content/uploads/lmfwc-files folder. These files (defuse.txt and secret.txt) contain cryptographic secrets which are automatically generated if they don’t exist. These cryptographic secrets are used to encrypt, decrypt and hash your license keys. Once they are generated please back them up somewhere safe. In case you lose these two files your encrypted license keys inside the database will remain forever lost!

* The files are only generated while the plugin holds no license keys. If they are missing on a site with license keys, the plugin shows an admin notice and does not replace them, because new secrets cannot read the existing license keys.
* The files are readable by their owner only (`0600`, directory `0700`). The directory contains an `.htaccess` file which denies access on Apache. Other web servers need their own rule, for example `location ^~ /wp-content/uploads/lmfwc-files/ { deny all; }` on nginx.
* Alternatively define both secrets in `wp-config.php` as `LMFWC_PLUGIN_DEFUSE` and `LMFWC_PLUGIN_SECRET` (the contents of the two files) and remove the files from the web root.

## Changelog ##
See [CHANGELOG.md](CHANGELOG.md).

## Contribute ##
* Report bugs and propose changes through the issues and pull requests of this repository.
* Changes that are not specific to this fork are best contributed to the upstream project.
