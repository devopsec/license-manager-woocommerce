<?php

namespace LicenseManagerForWooCommerce\Integrations\WooCommerce;

use DateInterval;
use DateTime;
use DateTimeZone;
use Exception;
use LicenseManagerForWooCommerce\Abstracts\IntegrationController as AbstractIntegrationController;
use LicenseManagerForWooCommerce\Enums\LicenseSource;
use LicenseManagerForWooCommerce\Enums\LicenseStatus;
use LicenseManagerForWooCommerce\Interfaces\IntegrationController as IntegrationControllerInterface;
use LicenseManagerForWooCommerce\Models\Resources\Generator as GeneratorResourceModel;
use LicenseManagerForWooCommerce\Models\Resources\License as LicenseResourceModel;
use LicenseManagerForWooCommerce\Repositories\Resources\License as LicenseResourceRepository;
use LicenseManagerForWooCommerce\Repositories\Resources\LicenseMeta as LicenseMetaResourceRepository;
use LicenseManagerForWooCommerce\Integrations\WooCommerce\Stock;
use LicenseManagerForWooCommerce\Settings;
use LicenseManagerForWooCommerce\Setup;
use LicenseManagerForWooCommerce\Repositories\Resources\LicenseActivations as ActivationResourceRepository;
use LicenseManagerForWooCommerce\Repositories\Resources\Generator as GeneratorResourceRepository;
use stdClass;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WC_Product_Simple;
use WC_Product_Variation;
use WP_User;
use WP_User_Query;

defined('ABSPATH') || exit;

class Controller extends AbstractIntegrationController implements IntegrationControllerInterface {
	/**
	 * Controller constructor.
	 */
	public function __construct() {
		$this->bootstrap();

		add_filter('lmfwc_get_customer_license_keys', array($this, 'getCustomerLicenseKeys'), 10, 1);
		add_filter('lmfwc_get_all_customer_license_keys', array($this, 'getAllCustomerLicenseKeys'), 10, 1);
		add_filter('lmfwc_get_license_activations', array($this, 'getLicenseActivations'), 10, 1);
		add_filter('lmfwc_insert_generated_license_keys', array($this, 'insertGeneratedLicenseKeys'), 10, 5);
		add_filter('lmfwc_insert_imported_license_keys', array($this, 'insertImportedLicenseKeys'), 10, 8);
		add_action('lmfwc_sell_imported_license_keys', array($this, 'sellImportedLicenseKeys'), 10, 3);
		add_action('wp_ajax_lmfwc_dropdown_search', array($this, 'dropdownDataSearch'), 10);
	}

	/**
	 * Initializes the integration component
	 */
	private function bootstrap() {
		new Stock();
		new Subscriptions();
		new Order();
		new Email();
		new ProductData();

		if (Settings::get('lmfwc_enable_my_account_endpoint', Settings::SECTION_WOOCOMMERCE)) {
			new MyAccount();
		}
	}


	/**
	 * Retrieves ordered license keys.
	 *
	 * @param WC_Order $order WooCommerce Order
	 *
	 * @return array
	 */
	public function getCustomerLicenseKeys($order) {
		$data = array();

		/** @var WC_Order_Item_Product $item_data */
		foreach ($order->get_items() as $item_data) {

			/** @var WC_Product_Simple|WC_Product_Variation $product */
			$product = $item_data->get_product();

			// Check if the product still exists and has been activated for selling.
			if (!$product instanceof WC_Product || !$product->get_meta('lmfwc_licensed_product', true)) {
				continue;
			}

			/** @var LicenseResourceModel[] $licenses */
			$licenses = LicenseResourceRepository::instance()->findAllBy(
					array(
							'order_id' => $order->get_id(),
							'product_id' => $product->get_id()
					)
			);

			// A renewal order lists the license keys it renewed in place.
			$licenses = array_merge(
					$licenses ? $licenses : array(),
					Subscriptions::getRenewedLicenses($order, $product->get_id())
			);

			$data[$product->get_id()]['name'] = $product->get_name();
			$data[$product->get_id()]['keys'] = $licenses;
		}

		return $data;
	}

	public function getLicenseActivations($license_id) {

		$activations = ActivationResourceRepository::instance()->findAllBy(
				array(
						'license_id' => $license_id
				)
		);
		return $activations;
	}

	public function handle_custom_query_var($query, $query_vars) {
		if (!empty($query_vars['lmfwc_order_complete'])) {
			$query['meta_query'][] = array(
					'key' => 'lmfwc_order_complete',
					'value' => 1,
			);
		}

		return $query;
	}

	/**
	 * Retrieves all license keys assigned to a user or bought by them, grouped by product.
	 *
	 * @param int $userId
	 *
	 * @return array
	 */
	public function getAllCustomerLicenseKeys($userId) {
		$result = array();
		$userId = absint($userId);

		if (!$userId) {
			return $result;
		}

		$licenses = array();
		$assigned = LicenseResourceRepository::instance()->findAllBy(
				array(
						'user_id' => $userId
				)
		);

		/** @var LicenseResourceModel $license */
		foreach ($assigned ?: array() as $license) {
			$licenses[$license->getId()] = $license;
		}

		// Licenses bought by the customer, which are not assigned to them (e.g. keys added to an order by hand).
		$orderIds = wc_get_orders(
				array(
						'customer_id' => $userId,
						'type'        => 'shop_order',
						'limit'       => -1,
						'return'      => 'ids'
				)
		);

		foreach (array_chunk($orderIds, 500) as $orderIdChunk) {
			$bought = LicenseResourceRepository::instance()->findAllBy(
					array(
							'order_id' => $orderIdChunk
					)
			);

			foreach ($bought ?: array() as $license) {
				$licenses[$license->getId()] = $license;
			}
		}

		ksort($licenses);

		/** @var LicenseResourceModel $license */
		foreach ($licenses as $license) {
			$product_id = $license->getProductId();
			if ($product_id === null) {
				$product_id = 0;
				$name = "Licenses Without a Product";
			}
			else {
				$product = wc_get_product($product_id);
				$name = $product
						? $product->get_formatted_name()
						/* translators: %d: product ID */
						: sprintf(__('Product #%d', 'license-manager-for-woocommerce'), $product_id);
			}

			$result[$product_id]['name'] = $name;
			$result[$product_id]['licenses'][] = $license;
		}

		return $result;
	}

	/**
	 * Save the license keys for a given product to the database.
	 *
	 * @param int $orderId WooCommerce Order ID
	 * @param int $productId WooCommerce Product ID
	 * @param string[] $licenseKeys License keys to be stored
	 * @param int $status License key status
	 * @param GeneratorResourceModel $generator Generator used
	 *
	 * @throws Exception
	 */
	public function insertGeneratedLicenseKeys($orderId, $productId, $licenseKeys, $status, $generator) {
		$cleanLicenseKeys = array();
		$cleanOrderId = $orderId ? absint($orderId) : null;
		$cleanProductId = $productId ? absint($productId) : null;
		$cleanStatus = $status ? absint($status) : null;
		$userId = null;

		if (!$cleanStatus || !in_array($cleanStatus, LicenseStatus::$status)) {
			throw new Exception('License Status is invalid.');
		}

		if (!is_array($licenseKeys)) {
			throw new Exception('License Keys must be provided as array');
		}

		foreach ($licenseKeys as $licenseKey) {
			array_push($cleanLicenseKeys, sanitize_text_field($licenseKey));
		}

		if (count($cleanLicenseKeys) === 0) {
			throw new Exception('No License Keys were provided');
		}

		/** @var WC_Order $order */
		if ($order = wc_get_order($cleanOrderId)) {
			$userId = $order->get_user_id();
		}

		$gmtDate = new DateTime('now', new DateTimeZone('GMT'));
		$invalidKeysAmount = 0;
		$expiresAt = null;

		if ($generator->getExpiresIn() && $status == LicenseStatus::SOLD) {
			$dateInterval = 'P' . $generator->getExpiresIn() . 'D';
			$dateExpiresAt = new DateInterval($dateInterval);
			$expiresAt = $gmtDate->add($dateExpiresAt)->format('Y-m-d H:i:s');
		}

		// Add the keys to the database table.
		foreach ($cleanLicenseKeys as $licenseKey) {
			// Key exists, up the invalid keys count.
			if (apply_filters('lmfwc_duplicate', $licenseKey)) {
				$invalidKeysAmount++;
				continue;
			}

			// Key doesn't exist, add it to the database table.
			$encryptedLicenseKey = apply_filters('lmfwc_encrypt', $licenseKey);
			$hashedLicenseKey = apply_filters('lmfwc_hash', $licenseKey);

			// Save to database.
			$license = LicenseResourceRepository::instance()->insert(
					array(
							'order_id' => $cleanOrderId,
							'product_id' => $cleanProductId,
							'user_id' => $userId,
							'license_key' => $encryptedLicenseKey,
							'hash' => $hashedLicenseKey,
							'expires_at' => $expiresAt,
							'valid_for' => $generator->getExpiresIn(),
							'source' => LicenseSource::GENERATOR,
							'status' => $cleanStatus,
							'times_activated_max' => $generator->getTimesActivatedMax()
					)
			);

			if ($license) {
				$licenseId = $license->getId();

				// no good way to rollback changes here if we fail now
				// continue attempting tag creation so the rest of the license keys can be inserted
				foreach ($generator->getLicenseTags() as $value) {
					LicenseMetaResourceRepository::instance()->insert(
							array(
									'license_id' => $licenseId,
									'meta_key' => 'license_tag',
									'meta_value' => $value
							)
					);
				}
			}
		}

		// There have been duplicate keys, regenerate and add them.
		if ($invalidKeysAmount > 0) {
			$newKeys = apply_filters('lmfwc_generate_license_keys', $invalidKeysAmount, $generator);

			$this->insertGeneratedLicenseKeys(
					$cleanOrderId,
					$cleanProductId,
					$newKeys,
					$cleanStatus,
					$generator
			);
		}
		else {
			if ($cleanOrderId) {
				$order = wc_get_order($cleanOrderId);
				$order->update_meta_data('lmfwc_order_complete', 1);
				$order->save();
			}
		}
	}

	/**
	 * Imports an array of un-encrypted license keys.
	 *
	 * @param array $licenseKeys License keys to be stored
	 * @param int $status License key status
	 * @param int $orderId WooCommerce Order ID
	 * @param int $productId WooCommerce Product ID
	 * @param int $userId WordPress User ID
	 * @param int $validFor Validity period (in days)
	 * @param int $timesActivatedMax Maximum activation count
	 *
	 * @return array
	 * @throws Exception
	 */
	public function insertImportedLicenseKeys(
			$licenseKeys,
			$status,
			$orderId,
			$productId,
			$userId,
			$validFor,
			$timesActivatedMax,
			$licenseTags
	) {
		$result = array();
		$cleanLicenseKeys = array();
		$cleanStatus = $status ? absint($status) : null;
		$cleanOrderId = $orderId ? absint($orderId) : null;
		$cleanProductId = $productId ? absint($productId) : null;
		$cleanUserId = $userId ? absint($userId) : null;
		$cleanValidFor = $validFor ? absint($validFor) : null;
		$cleanTimesActivatedMax = $timesActivatedMax ? absint($timesActivatedMax) : null;

		if (!is_array($licenseKeys)) {
			throw new Exception('License Keys must be an array');
		}

		if (!$cleanStatus) {
			throw new Exception('Status enumerator is missing');
		}

		if (!in_array($cleanStatus, LicenseStatus::$status)) {
			throw new Exception('Status enumerator is invalid');
		}

		foreach ($licenseKeys as $licenseKey) {
			array_push($cleanLicenseKeys, trim(sanitize_text_field($licenseKey)));
		}

		$result['added'] = 0;
		$result['failed'] = 0;
		$expiresAt = null;

		// A key imported as sold starts its validity period right away.
		if ($cleanValidFor && in_array($cleanStatus, array(LicenseStatus::SOLD, LicenseStatus::DELIVERED))) {
			$gmtDate = new DateTime('now', new DateTimeZone('GMT'));
			$expiresAt = $gmtDate->add(new DateInterval('P' . $cleanValidFor . 'D'))->format('Y-m-d H:i:s');
		}

		// Add the keys to the database table.
		foreach ($cleanLicenseKeys as $licenseKey) {
			// Empty and already existing keys are not imported.
			if ($licenseKey === '' || apply_filters('lmfwc_duplicate', $licenseKey)) {
				$result['failed']++;
				continue;
			}

			$license = LicenseResourceRepository::instance()->insert(
					array(
							'order_id' => $cleanOrderId,
							'product_id' => $cleanProductId,
							'user_id' => $cleanUserId,
							'license_key' => apply_filters('lmfwc_encrypt', $licenseKey),
							'hash' => apply_filters('lmfwc_hash', $licenseKey),
							'expires_at' => $expiresAt,
							'valid_for' => $cleanValidFor,
							'source' => LicenseSource::IMPORT,
							'status' => $cleanStatus,
							'times_activated_max' => $cleanTimesActivatedMax,
					)
			);

			if ($license) {
				$result['added']++;
				$licenseId = $license->getId();

				// no good way to rollback changes here if we fail now
				// continue attempting tag creation so the rest of the license keys can be inserted
				foreach ($licenseTags as $value) {
					LicenseMetaResourceRepository::instance()->insert(
							array(
									'license_id' => $licenseId,
									'meta_key' => 'license_tag',
									'meta_value' => $value
							)
					);
				}
			}
			else {
				$result['failed']++;
			}
		}

		return $result;
	}

	/**
	 * Mark the imported license keys as sold.
	 *
	 * @param LicenseResourceModel[] $licenses License key resource models
	 * @param int $orderId WooCommerce Order ID
	 * @param int $amount Amount to be marked as sold
	 *
	 * @throws Exception
	 */
	public function sellImportedLicenseKeys($licenses, $orderId, $amount) {
		global $wpdb;

		$cleanOrderId = $orderId ? absint($orderId) : null;
		$cleanAmount = $amount ? absint($amount) : 0;
		$userId = null;
		$soldAmount = 0;

		if (!is_array($licenses)) {
			throw new Exception('License Keys are invalid.');
		}

		if (!$cleanOrderId) {
			throw new Exception('Order ID is invalid.');
		}

		/** @var WC_Order $order */
		if ($order = wc_get_order($cleanOrderId)) {
			$userId = $order->get_user_id();
		}

		$table = LicenseResourceRepository::instance()->getTable();
		$gmt = new DateTimeZone('GMT');

		/** @var LicenseResourceModel $license */
		foreach ($licenses as $license) {
			if ($soldAmount >= $cleanAmount) {
				break;
			}

			$validFor = intval($license->getValidFor());
			$expiresAt = $license->getExpiresAt();

			if ($validFor) {
				$date = new DateTime('now', $gmt);
				$dateInterval = new DateInterval('P' . $validFor . 'D');
				$expiresAt = $date->add($dateInterval)->format('Y-m-d H:i:s');
			}

			$set = $wpdb->prepare(
					'order_id = %d, status = %d, updated_at = %s, updated_by = %d',
					$cleanOrderId,
					LicenseStatus::SOLD,
					gmdate('Y-m-d H:i:s'),
					get_current_user_id()
			);
			$set .= $userId === null ? ', user_id = NULL' : $wpdb->prepare(', user_id = %d', $userId);
			$set .= $expiresAt === null ? ', expires_at = NULL' : $wpdb->prepare(', expires_at = %s', $expiresAt);

			// The status condition keeps a key from being sold to two orders at the same time.
			$updated = $wpdb->query(
					"UPDATE {$table} SET {$set} " . $wpdb->prepare('WHERE id = %d AND status = %d', $license->getId(), LicenseStatus::ACTIVE)
			);

			if ($updated === 1) {
				$soldAmount++;
			}
		}
	}

	/**
	 * Performs a paginated data search for orders, products, or users to be used inside a select2 dropdown
	 */
	public function dropdownDataSearch() {

		check_ajax_referer('lmfwc_dropdown_search', 'security');

		if (!current_user_can('manage_woocommerce')) {
			wp_die(-1, 403);
		}

		$type = isset($_POST['type']) ? (string)wc_clean(wp_unslash($_POST['type'])) : '';
		$page = 1;
		$limit = 10;
		$results = array();
		$term = isset($_POST['term']) ? (string)wc_clean(wp_unslash($_POST['term'])) : '';
		$more = true;
		$offset = 0;
		$ids = array();

		if (!$term) {
			wp_die();
		}

		if (array_key_exists('page', $_POST)) {
			$page = intval($_POST['page']);
		}

		if ($page > 1) {
			$offset = ($page - 1) * $limit;
		}

		if (is_numeric($term)) {
			// Search for a specific order
			if ($type === 'shop_order') {
				/** @var WC_Order $order */
				$order = wc_get_order(intval($term));

				// Order exists.
				if ($order && $order instanceof WC_Order) {
					$text = sprintf(
					/* translators: $1: order id, $2: customer name, $3: customer email */
							'#%1$s %2$s <%3$s>',
							$order->get_order_number(),
							$order->get_formatted_billing_full_name(),
							$order->get_billing_email()
					);

					$results[] = array(
							'id' => $order->get_id(),
							'text' => $text
					);
				}
			}

			// Search for a specific product
			elseif ($type === 'product') {
				/** @var WC_Product $product */
				$product = wc_get_product(intval($term));

				// Product exists.
				if ($product) {
					$text = sprintf(
					/* translators: $1: order id, $2 customer name */
							'(#%1$s) %2$s',
							$product->get_id(),
							$product->get_formatted_name()
					);

					$results[] = array(
							'id' => $product->get_id(),
							'text' => $text
					);
				}
			}


			// Search for a specific license
			elseif ($type === 'license') {
				$license = LicenseResourceRepository::instance()->find(intval($term));

				if ($license) {
					$results[] = array(
							'id' => $license->getId(),
							'text' => sprintf('#%d', $license->getId())
					);
				}
			}

			// Search for a specific user
			elseif ($type === 'user') {
				$users = new WP_User_Query(
						array(
								'search' => '*' . esc_attr($term) . '*',
								'search_columns' => array(
										'user_id'
								),
						)
				);

				/** @var WP_User $user */
				foreach ($users->get_results() as $user) {
					$results[] = array(
							'id' => $user->ID,
							'text' => sprintf(
							/* translators: $1: user nicename, $2: user id, $3: user email */
									'%1$s (#%2$d - %3$s)',
									$user->user_nicename,
									$user->ID,
									$user->user_email
							)
					);
				}
			}
		}

		if (empty($ids)) {
			$args = array(
					'type' => $type,
					'limit' => $limit,
					'offset' => $offset,
					'customer' => $term,
			);

			// Search for orders
			if ($type === 'shop_order') {
				/** @var WC_Order[] $orders */
				$orders = wc_get_orders($args);

				if (count($orders) < $limit) {
					$more = false;
				}

				/** @var WC_Order $order */
				foreach ($orders as $order) {
					$text = sprintf(
					/* translators: $1: order id, $2 customer name, $3 customer email */
							'#%1$s %2$s <%3$s>',
							$order->get_order_number(),
							$order->get_formatted_billing_full_name(),
							$order->get_billing_email()
					);

					$results[] = array(
							'id' => $order->get_id(),
							'text' => $text
					);
				}
			}
			// Search for a license by its key
			elseif ($type === 'license') {
				$more = false;
				$license = LicenseResourceRepository::instance()->findBy(
						array('hash' => apply_filters('lmfwc_hash', $term))
				);

				if ($license) {
					$results[] = array(
							'id' => $license->getId(),
							'text' => sprintf('#%d', $license->getId())
					);
				}
			}
			elseif ('generator' === $type) {
				$generators = $this->searchGenerators($term, $limit, $offset);
				if (count($generators) < $limit) {
					$more = false;
				}

				foreach ($generators as $generator) {
					$text = sprintf(
							'#%d - %s',
							$generator['id'],
							$generator['name']
					);
					$results[] = array(
							'id' => $generator['id'],
							'text' => $text
					);
				}
			} // Search for users

			// Search for products
			elseif ($type === 'product') {
				$products = $this->searchProducts($term, $limit, $offset);

				if (count($products) < $limit) {
					$more = false;
				}

				foreach ($products as $productId) {
					/** @var WC_Product $product */
					$product = wc_get_product($productId);

					if (!$product) {
						continue;
					}

					$text = sprintf(
					/* translators: $1: product id, $2 product name */
							'(#%1$s) %2$s',
							$product->get_id(),
							$product->get_name()
					);

					$results[] = array(
							'id' => $product->get_id(),
							'text' => $text
					);
				}
			}

			// Search for users
			elseif ($type === 'user') {
				$users = new WP_User_Query(
						array(
								'search' => '*' . esc_attr($term) . '*',
								'search_columns' => array(
										'user_login',
										'user_nicename',
										'user_email',
										'user_url',
								),
						)
				);

				/** @var WP_User $user */
				foreach ($users->get_results() as $user) {
					$results[] = array(
							'id' => $user->ID,
							'text' => sprintf('%s (#%d - %s)', $user->user_nicename, $user->ID, $user->user_email)
					);
				}
			}
		}

		wp_send_json(
				array(
						'page' => $page,
						'results' => $results,
						'pagination' => array(
								'more' => $more
						)
				)
		);
	}

	/**
	 * Searches the database for posts that match the given term.
	 *
	 * @param string $term The search term
	 * @param int $limit Maximum number of search results
	 * @param int $offset Search offset
	 *
	 * @return array
	 */
	private function searchProducts($term, $limit, $offset) {
		global $wpdb;

		$sql = $wpdb->prepare(
				"SELECT DISTINCT (posts.ID)
            FROM $wpdb->posts as posts
            WHERE posts.post_title LIKE %s
                AND (posts.post_type = 'product' OR posts.post_type = 'product_variation')
            ORDER BY posts.ID DESC
            LIMIT %d OFFSET %d",
				'%' . $wpdb->esc_like($term) . '%',
				$limit,
				$offset
		);

		return $wpdb->get_col($sql);
	}

	private function searchGenerators($term, $limit, $offset) {
		global $wpdb;
		$tableGenerators = $wpdb->prefix . Setup::GENERATORS_TABLE_NAME;

		$query = $wpdb->prepare(
				"SELECT generators.id, generators.name
        FROM $tableGenerators AS generators
        WHERE 1=1 AND (generators.name LIKE %s OR generators.id=%d)
        ORDER BY generators.id DESC
        LIMIT %d OFFSET %d",
				"%" . $wpdb->esc_like($term) . "%",
				intval($term),
				$limit,
				$offset
		);

		return $wpdb->get_results($query, ARRAY_A);
	}

	/**
	 * Return license url
	 *
	 * @param $license
	 *
	 * @return string|null
	 */
	public static function getAccountLicenseUrl($license_id) {
		return esc_url(wc_get_account_endpoint_url('view-license-keys/' . $license_id));
	}
}