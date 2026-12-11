<?php
class ControllerExtensionModuleCyberpunksCheckoutFacade extends Controller {
	/** @var string Payment method `code` to restore after `payment_methods` is rebuilt (see hydrateSections). */
	private $cpPreservePaymentMethodCode = '';

	public function review_totals() {
		$this->load->language('checkout/checkout');

		$data = array();
		$data['coupon_code'] = isset($this->session->data['coupon']) ? (string)$this->session->data['coupon'] : '';
		$data['coupon_combine_notice'] = '';
		$data['coupon_discount_label'] = '';

		// Compute totals (same style as checkout/confirm).
		$this->load->model('setting/extension');

		$cp_total_label_overrides = $this->config->get('module_cyberpunks_language_overrides_total_labels');
		if (!is_array($cp_total_label_overrides)) {
			$cp_total_label_overrides = array();
		}

		$totals = array();
		$taxes = $this->cart->getTaxes();
		$total = 0;

		$total_data = array(
			'totals' => &$totals,
			'taxes'  => &$taxes,
			'total'  => &$total
		);

		$sort_order = array();
		$results = $this->model_setting_extension->getExtensions('total');

		foreach ($results as $key => $value) {
			$sort_order[$key] = (int)$this->config->get('total_' . $value['code'] . '_sort_order');
		}

		array_multisort($sort_order, SORT_ASC, $results);

		foreach ($results as $result) {
			if ($this->config->get('total_' . $result['code'] . '_status')) {
				$this->load->model('extension/total/' . $result['code']);
				$this->{'model_extension_total_' . $result['code']}->getTotal($total_data);
			}
		}

		$sort_order = array();
		foreach ($totals as $key => $value) {
			$sort_order[$key] = $value['sort_order'];
		}
		array_multisort($sort_order, SORT_ASC, $totals);

		$data['totals'] = array();
		foreach ($totals as $total_row) {
			$cp_total_code = isset($total_row['code']) ? (string)$total_row['code'] : '';
			$cp_total_title = $total_row['title'];
			if ($cp_total_code !== '' && !empty($cp_total_label_overrides[$cp_total_code])) {
				$cp_total_title = $cp_total_label_overrides[$cp_total_code];
			}

			$data['totals'][] = array(
				'code'  => isset($total_row['code']) ? $total_row['code'] : '',
				'title' => $cp_total_title,
				'text'  => $this->currency->format($total_row['value'], $this->session->data['currency'])
			);
		}

		if (is_file(DIR_SYSTEM . 'library/cyberpunks_coupon_combine.php')) {
			require_once(DIR_SYSTEM . 'library/cyberpunks_coupon_combine.php');
			if (class_exists('CyberpunksCouponCombine')) {
				$data['coupon_combine_notice'] = CyberpunksCouponCombine::noticeCode($this->session);
				$data['coupon_discount_label'] = CyberpunksCouponCombine::discountLabel($this);
			}
		}

		$this->response->setOutput($this->load->view('checkout/review_totals', $data));
	}

	public function section() {
		$this->load->language('checkout/checkout');

		$section = isset($this->request->get['section']) ? $this->request->get['section'] : '';
		$allowed = array('guest', 'payment_address', 'shipping_method', 'payment_method', 'confirm');

		if (!in_array($section, $allowed, true)) {
			$this->response->setOutput('');
			return;
		}

		$redirect = $this->getCheckoutRedirect();

		if ($redirect && $section !== 'guest') {
			$this->response->setOutput('');
			return;
		}

		if ($section === 'guest') {
			$output = $this->renderControllerOutput('checkout/guest');
		} elseif ($section === 'payment_address') {
			$output = $this->renderControllerOutput('checkout/payment_address');
		} elseif ($section === 'shipping_method') {
			$output = $this->cart->hasShipping() ? $this->renderControllerOutput('checkout/shipping_method') : '';
		} elseif ($section === 'payment_method') {
			$output = $this->renderPaymentMethodSection();
		} else {
			$output = $this->renderControllerOutput('checkout/confirm');
		}

		$this->response->setOutput($output);
	}

	public function save_guest() {
		$this->load->language('checkout/checkout');

		$json = array();

		if ($this->customer->isLogged()) {
			$json['redirect'] = $this->url->link('checkout/checkout', '', true);
		}

		if ((!$this->cart->hasProducts() && empty($this->session->data['vouchers'])) || (!$this->cart->hasStock() && !$this->config->get('config_stock_checkout'))) {
			$json['redirect'] = $this->url->link('checkout/cart');
		}

		if (!$this->config->get('config_checkout_guest') || $this->config->get('config_customer_price') || $this->cart->hasDownload()) {
			$json['redirect'] = $this->url->link('checkout/checkout', '', true);
		}

		if (!$json) {
			$json = $this->validateGuestPayload();
		}

		if (!$json) {
			$this->persistGuestPayload();
			$this->hydrateSections($json);
		}

		$this->json($json);
	}

	// Lightweight address update for instant shipping quote recalculation.
	// Used when user changes country/zone before completing full guest form.
	public function save_address_meta() {
		$this->load->language('checkout/checkout');

		$json = array();

		if ((!$this->cart->hasProducts() && empty($this->session->data['vouchers'])) || (!$this->cart->hasStock() && !$this->config->get('config_stock_checkout'))) {
			$json['redirect'] = $this->url->link('checkout/cart');
			$this->json($json);
			return;
		}

		$country_id = isset($this->request->post['country_id']) ? (int)$this->request->post['country_id'] : 0;
		$zone_id = isset($this->request->post['zone_id']) ? (int)$this->request->post['zone_id'] : 0;

		if (!$country_id) {
			$this->json($json);
			return;
		}

		if (!isset($this->session->data['payment_address']) || !is_array($this->session->data['payment_address'])) {
			$this->session->data['payment_address'] = array();
		}

		$this->session->data['payment_address']['country_id'] = $country_id;
		$this->session->data['payment_address']['zone_id'] = $zone_id;

		$this->load->model('localisation/country');
		$country_info = $this->model_localisation_country->getCountry($country_id);
		if ($country_info) {
			$this->session->data['payment_address']['country'] = $country_info['name'];
			$this->session->data['payment_address']['iso_code_2'] = $country_info['iso_code_2'];
			$this->session->data['payment_address']['iso_code_3'] = $country_info['iso_code_3'];
			$this->session->data['payment_address']['address_format'] = $country_info['address_format'];
		}

		$this->load->model('localisation/zone');
		$zone_info = $zone_id ? $this->model_localisation_zone->getZone($zone_id) : null;
		if ($zone_info) {
			$this->session->data['payment_address']['zone'] = $zone_info['name'];
			$this->session->data['payment_address']['zone_code'] = $zone_info['code'];
		} else {
			$this->session->data['payment_address']['zone'] = '';
			$this->session->data['payment_address']['zone_code'] = '';
		}

		$this->tax->setPaymentAddress($country_id, $zone_id);

		if ($this->cart->hasShipping()) {
			$preserve_shipping_code = '';
			if (isset($this->session->data['shipping_method']['code']) && is_string($this->session->data['shipping_method']['code'])) {
				$preserve_shipping_code = $this->session->data['shipping_method']['code'];
			}

			if (!isset($this->session->data['shipping_address']) || !is_array($this->session->data['shipping_address'])) {
				$this->session->data['shipping_address'] = array();
			}

			$this->session->data['shipping_address']['country_id'] = $country_id;
			$this->session->data['shipping_address']['zone_id'] = $zone_id;

			if ($country_info) {
				$this->session->data['shipping_address']['country'] = $country_info['name'];
				$this->session->data['shipping_address']['iso_code_2'] = $country_info['iso_code_2'];
				$this->session->data['shipping_address']['iso_code_3'] = $country_info['iso_code_3'];
				$this->session->data['shipping_address']['address_format'] = $country_info['address_format'];
			}

			if ($zone_info) {
				$this->session->data['shipping_address']['zone'] = $zone_info['name'];
				$this->session->data['shipping_address']['zone_code'] = $zone_info['code'];
			} else {
				$this->session->data['shipping_address']['zone'] = '';
				$this->session->data['shipping_address']['zone_code'] = '';
			}

			$this->tax->setShippingAddress($country_id, $zone_id);

			unset($this->session->data['shipping_method']);
			unset($this->session->data['shipping_methods']);

			$this->rebuildShippingMethodsSession();
			$this->tryRestoreShippingMethod($preserve_shipping_code);
		}

		$this->cpPreservePaymentMethodCode = $this->getCurrentPaymentMethodCode();

		unset($this->session->data['payment_method']);
		unset($this->session->data['payment_methods']);

		$this->hydrateSections($json);
		$this->json($json);
	}

	public function save_shipping() {
		$this->load->language('checkout/checkout');

		$json = array();

		if (!$this->cart->hasShipping()) {
			$json['redirect'] = $this->url->link('checkout/checkout', '', true);
		}

		if (!isset($this->session->data['shipping_address'])) {
			$json['redirect'] = $this->url->link('checkout/checkout', '', true);
		}

		if ((!$this->cart->hasProducts() && empty($this->session->data['vouchers'])) || (!$this->cart->hasStock() && !$this->config->get('config_stock_checkout'))) {
			$json['redirect'] = $this->url->link('checkout/cart');
		}

		if ($this->hasMinimumQuantityViolation()) {
			$json['redirect'] = $this->url->link('checkout/cart');
		}

		if (!isset($this->request->post['shipping_method'])) {
			$json['error']['warning'] = $this->language->get('error_shipping');
		} else {
			$shipping = explode('.', $this->request->post['shipping_method']);

			if (!isset($shipping[0]) || !isset($shipping[1]) || !isset($this->session->data['shipping_methods'][$shipping[0]]['quote'][$shipping[1]])) {
				$json['error']['warning'] = $this->language->get('error_shipping');
			}
		}

		if (!$json) {
			$this->session->data['shipping_method'] = $this->session->data['shipping_methods'][$shipping[0]]['quote'][$shipping[1]];
			$this->session->data['comment'] = strip_tags(isset($this->request->post['comment']) ? $this->request->post['comment'] : '');
			$this->hydrateSections($json);
		}

		$this->json($json);
	}

	public function save_card_holder() {
		$this->load->language('checkout/checkout');

		$json = array();

		$name = isset($this->request->post['card_holder']) ? trim((string)$this->request->post['card_holder']) : '';
		$this->session->data['cyberpunks_card_holder'] = $name;

		if ($name !== '' && isset($this->session->data['order_id']) && (int)$this->session->data['order_id'] > 0) {
			$order_id = (int)$this->session->data['order_id'];

			$q = $this->db->query("SELECT comment FROM `" . DB_PREFIX . "order` WHERE order_id = '" . (int)$order_id . "'");
			$current = ($q && $q->num_rows) ? (string)$q->row['comment'] : '';

			$line = 'Card holder: ' . $name;

			// Replace previous card-holder line if present.
			$updated = preg_replace('/(^|\R)Card holder:\s*[^\R]*/m', '$1' . $line, $current);
			if ($updated === null) {
				$updated = $current;
			}

			if ($updated === $current) {
				$updated = rtrim($current);
				if ($updated !== '') {
					$updated .= "\n";
				}
				$updated .= $line;
			}

			$this->db->query("UPDATE `" . DB_PREFIX . "order` SET comment = '" . $this->db->escape($updated) . "', date_modified = NOW() WHERE order_id = '" . (int)$order_id . "'");
		}

		$this->json($json);
	}

	public function save_payment() {
		$this->load->language('checkout/checkout');

		$json = array();

		if (!isset($this->session->data['payment_address'])) {
			$json['redirect'] = $this->url->link('checkout/checkout', '', true);
		}

		if ((!$this->cart->hasProducts() && empty($this->session->data['vouchers'])) || (!$this->cart->hasStock() && !$this->config->get('config_stock_checkout'))) {
			$json['redirect'] = $this->url->link('checkout/cart');
		}

		if ($this->hasMinimumQuantityViolation()) {
			$json['redirect'] = $this->url->link('checkout/cart');
		}

		if (!isset($this->request->post['payment_method'])) {
			$json['error']['warning'] = $this->language->get('error_payment');
		} elseif (!isset($this->session->data['payment_methods'][$this->request->post['payment_method']])) {
			$json['error']['warning'] = $this->language->get('error_payment');
		}

		if ($this->config->get('config_checkout_id')) {
			$this->load->model('catalog/information');

			$information_info = $this->model_catalog_information->getInformation($this->config->get('config_checkout_id'));

			if ($information_info && !isset($this->request->post['agree'])) {
				$json['error']['warning'] = sprintf($this->language->get('error_agree'), $information_info['title']);
			}
		}

		if (!$json) {
			$this->session->data['payment_method'] = $this->session->data['payment_methods'][$this->request->post['payment_method']];
			$this->session->data['comment'] = strip_tags(isset($this->request->post['comment']) ? $this->request->post['comment'] : '');

			// Start payment with a fresh Revolut session state to avoid redirecting to stale completed orders.
			unset($this->session->data['revolut_order_id']);

			$this->hydrateSections($json);
			// Return SEO-rewritten URL (if SEO module supports this route).
			$json['payment_url'] = $this->url->link('extension/cyberpunks_checkout_facade/payment', '', true);
		}

		$this->json($json);
	}

	public function confirm() {
		$this->load->language('checkout/checkout');

		$json = array();
		$redirect = $this->getCheckoutRedirect();

		if ($redirect) {
			$json['redirect'] = $redirect;
		} else {
			$this->healExpressSessionAddresses();
			$json['confirm_html'] = $this->renderControllerOutput('checkout/confirm');
		}

		$this->json($json);
	}

	public function payment() {
		$this->load->language('checkout/checkout');

		$redirect = $this->getCheckoutRedirect();
		if ($redirect) {
			$this->response->redirect($redirect);
			return;
		}

		$data = array();
		$data['heading_title'] = $this->language->get('heading_title');
		$data['header'] = $this->load->controller('common/header');
		$data['footer'] = $this->load->controller('common/footer');

		// Ensure payment methods are available and selected in session.
		// checkout/confirm requires $this->session->data['payment_method'] to create an order.
		$this->renderPaymentMethodSection();

		// Express quote seeding may leave shipping_address as country-only while payment_address
		// has the full guest form — mirror before checkout/confirm writes the OC order.
		$this->healExpressSessionAddresses();

		// Session may still point at an order paid in a previous attempt (e.g. sandbox webhook).
		if (!empty($this->session->data['order_id'])) {
			$existing_order_id = (int)$this->session->data['order_id'];
			$this->load->model('checkout/order');
			$existing_order = $this->model_checkout_order->getOrder($existing_order_id);

			if ($existing_order && (int)$existing_order['order_status_id'] > 0) {
				$this->response->redirect($this->url->link('checkout/success', 'orderId=' . $existing_order_id, true));
				return;
			}
		}

		// /payment should always create a fresh Revolut order for the current checkout session.
		unset($this->session->data['revolut_order_id']);

		// Run checkout/confirm to ensure an OpenCart order is created and stored in session.
		// Do NOT render its HTML on /payment (it contains default table layout).
		$this->renderControllerOutput('checkout/confirm');

		if (!empty($this->session->data['order_id'])) {
			$oc_order_id = (int)$this->session->data['order_id'];
			$this->load->model('checkout/order');
			$order_info = $this->model_checkout_order->getOrder($oc_order_id);

			if ($order_info && (int)$order_info['order_status_id'] > 0) {
				$this->response->redirect($this->url->link('checkout/success', 'orderId=' . $oc_order_id, true));
				return;
			}

			$data['order_id'] = $oc_order_id;
		}

		// Render just the payment widget/form for the selected payment method.
		$code = 'revolut_card';
		if (isset($this->session->data['payment_method']['code']) && is_string($this->session->data['payment_method']['code']) && $this->session->data['payment_method']['code'] !== '') {
			$code = $this->session->data['payment_method']['code'];
		}
		$data['payment_code'] = $code;
		$data['cp_payment_show_pay_total'] = (strncmp($code, 'revolut', 7) === 0);
		$data['payment_html'] = $this->renderControllerOutput('extension/payment/' . $code);

		// Review order (right column): expose cart products and totals to the payment template
		// using the same logic as checkout.php review-data patch in cyberpunks_shop_checkout.
		$this->loadPaymentReviewData($data);

		$this->response->setOutput($this->load->view('checkout/payment_review', $data));
	}

	public function express_params() {
		$json = array('enabled' => false);

		try {
			if ($this->getCheckoutRedirect()) {
				$json['reason'] = 'cart';
				$this->json($json);
				return;
			}

			$public_key = (string)$this->config->get('payment_revolut_api_public_key');
			$card_enabled = (int)$this->config->get('payment_revolut_card_status');
			$gateway_enabled = (int)$this->config->get('payment_revolut_status');

			if ($public_key === '' || ($card_enabled !== 1 && $gateway_enabled !== 1)) {
				$json['reason'] = 'revolut_disabled';
				$this->json($json);
				return;
			}

			$country_iso = isset($this->request->get['country_iso']) ? (string)$this->request->get['country_iso'] : '';
			$shipping_options = array();

			if ($this->cart->hasShipping()) {
				$shipping_options = $this->getExpressShippingOptionsForCountryIso($country_iso);

				// Ensure payable total includes a shipping method (same as createOrder will use).
				if ($shipping_options && empty($this->session->data['shipping_method'])) {
					$this->setExpressShippingMethodById($shipping_options[0]['id']);
				}
			}

			$total_minor = $this->getOrderTotalMinor();

			$express_token = bin2hex(function_exists('random_bytes') ? random_bytes(16) : openssl_random_pseudo_bytes(16));
			$this->session->data['cp_express_token'] = $express_token;

			if (isset($this->cache)) {
				$this->cache->set('cp_express_' . $express_token, array(
					'currency' => (string)$this->session->data['currency'],
					'created'  => time(),
				));
			}

			// Revolut Pay Fast checkout needs a registered synchronous webhook or address never arrives.
			$webhook = $this->ensureFastCheckoutWebhook();

			$json = array(
				'enabled'              => true,
				'facade_version'       => '1.0.36',
				'public_token'         => $public_key,
				'mode'                 => $this->config->get('payment_revolut_test') ? 'sandbox' : 'prod',
				'embed_domain'         => $this->config->get('payment_revolut_test') ? 'sandbox-merchant' : 'merchant',
				'shipping_required'    => (bool)$this->cart->hasShipping(),
				'has_shipping_address' => $this->hasUsableExpressShippingAddress(),
				'shipping_options'     => $shipping_options,
				'currency'             => (string)$this->session->data['currency'],
				'cart_amount'          => $total_minor,
				'total'                => array('amount' => $total_minor),
				'express_token'        => $express_token,
				'checkout_url'         => $this->url->link('checkout/checkout', '', true),
				'mobile_redirect_url'  => $this->url->link('extension/payment/revolut/appRedirection', '', true),
				'customer_email'       => $this->hasRealExpressGuestEmail() ? trim((string)$this->session->data['guest']['email']) : '',
				'customer_name'        => $this->getExpressGuestDisplayName(),
				'customer_phone'       => $this->getExpressGuestPhone(),
				'fast_checkout_webhook'=> !empty($webhook['ok']),
			);
		} catch (Throwable $e) {
			$json = array(
				'enabled' => false,
				'reason'  => 'server_error',
				'error'   => $e->getMessage(),
			);
		}

		$this->json($json);
	}

	/**
	 * @deprecated Not called from express_params — Apple Pay domain registration
	 * must be done in admin (Revolut PRB → Save) to avoid blocking checkout.
	 */
	private function ensureApplePayDomain() {
		$result = array(
			'ok'     => false,
			'reason' => 'unknown',
			'domain' => '',
		);

		if ($this->config->get('payment_revolut_test')) {
			$result['reason'] = 'sandbox';
			return $result;
		}

		$host = '';
		if (defined('HTTPS_SERVER') && HTTPS_SERVER) {
			$host = (string)parse_url(HTTPS_SERVER, PHP_URL_HOST);
		}
		if ($host === '' && defined('HTTP_SERVER') && HTTP_SERVER) {
			$host = (string)parse_url(HTTP_SERVER, PHP_URL_HOST);
		}
		$result['domain'] = $host;

		if ($host === '' || $host === 'localhost' || strpos($host, '.local') !== false) {
			$result['reason'] = 'local_host';
			return $result;
		}

		if ((string)$this->config->get('cp_apple_pay_domain') === 'OK'
			|| (string)$this->config->get('payment_revolut_prb_apple_pay_domain') === 'OK') {
			$result['ok'] = true;
			$result['reason'] = 'cached';
			return $result;
		}

		if (isset($this->cache)) {
			$cached = $this->cache->get('cp_apple_pay_domain_status');
			if (is_array($cached) && !empty($cached['ok'])) {
				$result['ok'] = true;
				$result['reason'] = 'cache_file';
				return $result;
			}
			// Avoid hammering Revolut if the last attempt failed recently.
			if (is_array($cached) && isset($cached['tried_at']) && (time() - (int)$cached['tried_at']) < 3600) {
				$result['reason'] = isset($cached['reason']) ? (string)$cached['reason'] : 'recent_fail';
				$result['http_code'] = isset($cached['http_code']) ? $cached['http_code'] : null;
				return $result;
			}
		}

		$api_key = (string)$this->config->get('payment_revolut_api_key');
		if ($api_key === '') {
			$result['reason'] = 'no_api_key';
			return $result;
		}

		$api_file = DIR_SYSTEM . 'library/vendor/revolut/api_request.php';
		if (!is_file($api_file)) {
			$result['reason'] = 'no_api_client';
			return $result;
		}

		// Keep association file permanently (Apple may re-check).
		$root = str_replace('catalog/', '', DIR_CATALOG);
		$well_known = $root . '.well-known';
		$association = $well_known . '/apple-developer-merchantid-domain-association';

		if (!is_file($association)) {
			if (!is_dir($well_known) && !@mkdir($well_known, 0755, true)) {
				$result['reason'] = 'mkdir_failed';
				return $result;
			}

			$remote = 'https://assets.revolut.com/api-docs/merchant-api/files/apple-developer-merchantid-domain-association';
			$contents = @file_get_contents($remote);
			if ($contents === false || $contents === '') {
				$result['reason'] = 'download_failed';
				return $result;
			}
			if (@file_put_contents($association, $contents) === false) {
				$result['reason'] = 'write_failed';
				return $result;
			}
		}

		require_once($api_file);

		try {
			$api_client = new ApiRequest($api_key, false, 'api/');
			$api_result = $api_client->post('apple-pay/domains/register', array('domain' => $host));
		} catch (Exception $e) {
			$result['reason'] = 'api_exception';
			$result['error'] = $e->getMessage();
			$this->storeApplePayDomainCache(false, $result['reason'], null);
			return $result;
		}

		$http_code = isset($api_result['http_code']) ? (int)$api_result['http_code'] : 0;
		$result['http_code'] = $http_code;

		// 200/204 = registered; 409 = already registered (treat as success).
		if ($http_code === 200 || $http_code === 204 || $http_code === 409) {
			$result['ok'] = true;
			$result['reason'] = ($http_code === 409) ? 'already_registered' : 'registered';

			$this->persistApplePayDomainOk($host);
			$this->storeApplePayDomainCache(true, $result['reason'], $http_code);

			return $result;
		}

		$result['reason'] = 'register_failed';
		$result['response'] = isset($api_result['response']) ? $api_result['response'] : null;
		$this->storeApplePayDomainCache(false, $result['reason'], $http_code);

		return $result;
	}

	private function storeApplePayDomainCache($ok, $reason, $http_code) {
		if (!isset($this->cache)) {
			return;
		}

		$this->cache->set('cp_apple_pay_domain_status', array(
			'ok'        => (bool)$ok,
			'reason'    => (string)$reason,
			'http_code' => $http_code,
			'tried_at'  => time(),
		));
	}

	private function persistApplePayDomainOk($host) {
		// Catalog setting model cannot editSetting — write rows directly.
		$this->db->query("DELETE FROM `" . DB_PREFIX . "setting` WHERE store_id = '0' AND `code` = 'module_cyberpunks_checkout_facade' AND `key` IN ('cp_apple_pay_domain', 'cp_apple_pay_domain_host')");
		$this->db->query("INSERT INTO `" . DB_PREFIX . "setting` SET store_id = '0', `code` = 'module_cyberpunks_checkout_facade', `key` = 'cp_apple_pay_domain', `value` = 'OK', serialized = '0'");
		$this->db->query("INSERT INTO `" . DB_PREFIX . "setting` SET store_id = '0', `code` = 'module_cyberpunks_checkout_facade', `key` = 'cp_apple_pay_domain_host', `value` = '" . $this->db->escape((string)$host) . "', serialized = '0'");

		$prb = $this->db->query("SELECT setting_id FROM `" . DB_PREFIX . "setting` WHERE store_id = '0' AND `key` = 'payment_revolut_prb_apple_pay_domain' LIMIT 1");
		if ($prb->num_rows) {
			$this->db->query("UPDATE `" . DB_PREFIX . "setting` SET `value` = 'OK', serialized = '0' WHERE setting_id = '" . (int)$prb->row['setting_id'] . "'");
		}
	}

	/**
	 * Revolut Pay Fast checkout synchronous webhook.
	 * event_type=fast_checkout.validate_address
	 */
	public function express_validate_address() {
		try {
			$input = $this->getJsonInput();
			$raw = $this->extractValidateAddressPayload($input);
			$address = array(
				'countryCode' => $this->pickAddressField($raw, array('country_code', 'countryCode', 'country')),
				'region'      => $this->pickAddressField($raw, array('region', 'administrativeArea', 'state')),
				'city'        => $this->pickAddressField($raw, array('city', 'locality')),
				'postcode'    => $this->pickAddressField($raw, array('postcode', 'postalCode', 'zip')),
				'streetLine1' => $this->pickAddressField($raw, array('street_line_1', 'streetLine1', 'line_1', 'address_line_1', 'street')),
				'streetLine2' => $this->pickAddressField($raw, array('street_line_2', 'streetLine2', 'line_2', 'address_line_2')),
			);

			// Revolut Pay may send recipient name on the address or a sibling contact object.
			$recipient = $this->pickAddressField($raw, array('name', 'full_name', 'recipient_name', 'recipientName'));
			if ($recipient === '' && isset($input['contact']) && is_array($input['contact'])) {
				$recipient = $this->pickAddressField($input['contact'], array('name', 'full_name'));
			}
			if ($recipient === '' && isset($input['shipping_contact']) && is_array($input['shipping_contact'])) {
				$recipient = $this->pickAddressField($input['shipping_contact'], array('name', 'full_name'));
			}
			if ($recipient !== '') {
				$address['name'] = $recipient;
			}

			$order_ref = !empty($input['order_id']) ? (string)$input['order_id'] : '';

			if (empty($this->session->data['currency'])) {
				$this->session->data['currency'] = $this->config->get('config_currency');
			}

			$this->logValidateAddress('incoming', array(
				'order_id' => $order_ref !== '' ? $order_ref : null,
				'address'  => $address,
				'raw'      => $raw,
			));

			// Webhook has no shopper session — rebuild cart from the OC draft so zone/weight quotes work.
			if ($order_ref !== '') {
				$this->hydrateCartFromRevolutOrderRef($order_ref);
			}

			if (!$this->seedExpressQuoteFromWalletAddress(array('address' => $address))) {
				$this->logValidateAddress('reject_country', $address);
				$this->json(array('valid' => false, 'delivery_methods' => array()));
				return;
			}

			$this->rebuildShippingMethodsSession();
			$options = $this->buildExpressShippingOptions();

			if (!$options) {
				$this->logValidateAddress('reject_no_methods', array(
					'country_id' => isset($this->session->data['shipping_address']['country_id']) ? $this->session->data['shipping_address']['country_id'] : null,
				));
				$this->json(array('valid' => false, 'delivery_methods' => array()));
				return;
			}

			// Only store the Revolut address when we actually ship there.
			if ($order_ref !== '' && $this->isUsableWalletStreetAddress($address)) {
				$this->saveRevolutShipCache($order_ref, $address);
				$ok = $this->persistFastCheckoutAddressToOrder($order_ref, $address);
				$this->logValidateAddress('persist', array(
					'order_id' => $order_ref,
					'ok'       => $ok ? 'yes' : 'no',
					'street'   => $address['streetLine1'],
				));
			}

			$delivery_methods = array();
			foreach ($options as $index => $option) {
				$ref = 'ship_' . (int)$index;
				if (!empty($option['id'])) {
					$ref = substr(preg_replace('/[^a-zA-Z0-9_]+/', '_', (string)$option['id']), 0, 100);
				}
				$delivery_methods[] = array(
					'ref'         => $ref,
					'amount'      => (int)$option['amount'],
					'label'       => substr((string)$option['label'], 0, 100),
					'description' => isset($option['description']) ? substr((string)$option['description'], 0, 1024) : '',
				);
			}

			$this->json(array('valid' => true, 'delivery_methods' => $delivery_methods));
		} catch (Throwable $e) {
			$this->logValidateAddress('exception', array('error' => $e->getMessage()));
			$this->json(array('valid' => false, 'delivery_methods' => array()));
		}
	}

	private function extractValidateAddressPayload($input) {
		if (isset($input['shipping_address']) && is_array($input['shipping_address'])) {
			return $input['shipping_address'];
		}

		if (isset($input['shippingAddress']) && is_array($input['shippingAddress'])) {
			return $input['shippingAddress'];
		}

		if (isset($input['address']) && is_array($input['address'])) {
			return $input['address'];
		}

		return array();
	}

	private function pickAddressField($address, $keys) {
		if (!is_array($address)) {
			return '';
		}

		foreach ($keys as $key) {
			if (!array_key_exists($key, $address)) {
				continue;
			}

			$value = $address[$key];

			if ($value === null) {
				continue;
			}

			$value = $this->sanitizeExpressValue($value);

			if ($value !== '') {
				return $value;
			}
		}

		return '';
	}

	private function sanitizeExpressValue($value) {
		$value = trim((string)$value);

		if ($value === '' || strcasecmp($value, 'undefined') === 0 || strcasecmp($value, 'null') === 0) {
			return '';
		}

		return $value;
	}

	private function isJunkExpressAddress($address) {
		if (!is_array($address) || !$address) {
			return true;
		}

		$address_1 = $this->sanitizeExpressValue(isset($address['address_1']) ? $address['address_1'] : '');
		$city = $this->sanitizeExpressValue(isset($address['city']) ? $address['city'] : '');

		if ($address_1 === '' || strcasecmp($address_1, 'Express checkout') === 0) {
			return true;
		}

		if ($city === '' || strcasecmp($city, 'City') === 0) {
			return true;
		}

		return false;
	}

	/**
	 * Strip literal "undefined"/"null" from address string fields before session/SQL write.
	 */
	private function sanitizeExpressAddressFields(array $address) {
		foreach (array('firstname', 'lastname', 'company', 'address_1', 'address_2', 'city', 'postcode', 'zone', 'zone_code', 'country') as $key) {
			if (isset($address[$key])) {
				$address[$key] = $this->sanitizeExpressValue($address[$key]);
			}
		}

		return $address;
	}

	/**
	 * Revolut Pay Fast-checkout cache has address only — merge guest contact so wallet apply can succeed.
	 */
	private function mergeGuestContactIntoWalletInput(array $input) {
		if (!$this->hasRealExpressGuestEmail()) {
			return $input;
		}

		$guest = $this->session->data['guest'];

		if (empty($input['email']) || !filter_var(trim((string)$input['email']), FILTER_VALIDATE_EMAIL)) {
			$input['email'] = trim((string)$guest['email']);
		}

		if (empty($input['name'])) {
			$first = $this->sanitizeExpressValue(isset($guest['firstname']) ? $guest['firstname'] : '');
			$last = $this->sanitizeExpressValue(isset($guest['lastname']) ? $guest['lastname'] : '');
			$name = trim($first . ' ' . $last);
			if ($name !== '' && strcasecmp($name, 'Guest Customer') !== 0 && strcasecmp($first, 'Guest') !== 0) {
				$input['name'] = $name;
			}
		}

		if (empty($input['phone']) && !empty($guest['telephone'])) {
			$phone = $this->sanitizeExpressValue($guest['telephone']);
			if ($phone !== '' && $phone !== '0000000') {
				$input['phone'] = $phone;
			}
		}

		return $input;
	}

	/**
	 * Single-address checkout: always keep shipping_address identical to a usable payment_address.
	 * Express quote seeding previously left shipping as country-only while payment stayed full.
	 */
	private function healExpressSessionAddresses() {
		if (!$this->cart->hasShipping()) {
			return;
		}

		$payment = (!empty($this->session->data['payment_address']) && is_array($this->session->data['payment_address']))
			? $this->session->data['payment_address']
			: array();
		$shipping = (!empty($this->session->data['shipping_address']) && is_array($this->session->data['shipping_address']))
			? $this->session->data['shipping_address']
			: array();

		if (!$this->isJunkExpressAddress($payment)) {
			$this->session->data['shipping_address'] = $payment;
			return;
		}

		if (!$this->isJunkExpressAddress($shipping)) {
			$this->session->data['payment_address'] = $shipping;
		}
	}

	/**
	 * Prefer real checkout-form names on the guest session. Never invent a fake email.
	 */
	private function ensureGuestFromPaymentAddress() {
		$payment = (!empty($this->session->data['payment_address']) && is_array($this->session->data['payment_address']))
			? $this->session->data['payment_address']
			: array();

		if ($this->isJunkExpressAddress($payment)) {
			return;
		}

		$firstname = $this->sanitizeExpressValue(isset($payment['firstname']) ? $payment['firstname'] : '');
		$lastname = $this->sanitizeExpressValue(isset($payment['lastname']) ? $payment['lastname'] : '');

		if ($firstname === '' || strcasecmp($firstname, 'Guest') === 0) {
			$firstname = '';
		}

		if (empty($this->session->data['guest']) || !is_array($this->session->data['guest'])) {
			// Do not create a placeholder guest — email must come from the form or Revolut.
			return;
		}

		$guest = $this->session->data['guest'];
		$g_first = $this->sanitizeExpressValue(isset($guest['firstname']) ? $guest['firstname'] : '');
		$g_last = $this->sanitizeExpressValue(isset($guest['lastname']) ? $guest['lastname'] : '');

		if (($g_first === '' || strcasecmp($g_first, 'Guest') === 0) && $firstname !== '') {
			$this->session->data['guest']['firstname'] = $firstname;
		}

		if (($g_last === '' || strcasecmp($g_last, 'Customer') === 0) && $lastname !== '') {
			$this->session->data['guest']['lastname'] = $lastname;
		}

		// Strip legacy placeholders if still present.
		$email = isset($this->session->data['guest']['email']) ? trim((string)$this->session->data['guest']['email']) : '';
		if ($email === 'express@cyberpunks.shop') {
			$this->session->data['guest']['email'] = '';
		}

		$telephone = isset($this->session->data['guest']['telephone']) ? trim((string)$this->session->data['guest']['telephone']) : '';
		if ($telephone === '0000000') {
			$this->session->data['guest']['telephone'] = '';
		}
	}

	private function hasRealExpressGuestEmail() {
		if (empty($this->session->data['guest']) || !is_array($this->session->data['guest'])) {
			return false;
		}

		$email = isset($this->session->data['guest']['email']) ? trim((string)$this->session->data['guest']['email']) : '';

		return $email !== ''
			&& $email !== 'express@cyberpunks.shop'
			&& (bool)filter_var($email, FILTER_VALIDATE_EMAIL);
	}

	private function getExpressGuestDisplayName() {
		if (empty($this->session->data['guest']) || !is_array($this->session->data['guest'])) {
			return '';
		}

		$first = $this->sanitizeExpressValue(isset($this->session->data['guest']['firstname']) ? $this->session->data['guest']['firstname'] : '');
		$last = $this->sanitizeExpressValue(isset($this->session->data['guest']['lastname']) ? $this->session->data['guest']['lastname'] : '');

		if ($first === 'Guest') {
			$first = '';
		}

		if ($last === 'Customer') {
			$last = '';
		}

		return trim($first . ' ' . $last);
	}

	private function getExpressGuestPhone() {
		if (empty($this->session->data['guest']) || !is_array($this->session->data['guest'])) {
			return '';
		}

		$phone = $this->sanitizeExpressValue(isset($this->session->data['guest']['telephone']) ? $this->session->data['guest']['telephone'] : '');

		if ($phone === '0000000') {
			return '';
		}

		return $phone;
	}

	/**
	 * Push contact fields from the checkout form into the guest session before Revolut Pay createOrder.
	 * Revolut does not reliably return payer email for Pay — we must use the form email.
	 */
	public function express_set_contact() {
		$json = array('success' => false);
		$input = $this->getJsonInput();

		$email = isset($input['email']) ? trim((string)$input['email']) : '';
		$firstname = isset($input['firstname']) ? $this->sanitizeExpressValue($input['firstname']) : '';
		$lastname = isset($input['lastname']) ? $this->sanitizeExpressValue($input['lastname']) : '';
		$telephone = isset($input['telephone']) ? $this->sanitizeExpressValue($input['telephone']) : '';

		if ($email === '' || $email === 'express@cyberpunks.shop' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
			$json['error'] = 'email_required';
			$this->json($json);
			return;
		}

		if (empty($this->session->data['guest']) || !is_array($this->session->data['guest'])) {
			$this->session->data['account'] = 'guest';
			$this->session->data['guest'] = array(
				'customer_group_id' => $this->config->get('config_customer_group_id'),
				'firstname'         => $firstname !== '' ? $firstname : '',
				'lastname'          => $lastname !== '' ? $lastname : '',
				'email'             => $email,
				'telephone'         => $telephone !== '' ? $telephone : '',
				'custom_field'      => array(),
			);
		} else {
			$this->session->data['guest']['email'] = $email;
			if ($firstname !== '') {
				$this->session->data['guest']['firstname'] = $firstname;
			}
			if ($lastname !== '') {
				$this->session->data['guest']['lastname'] = $lastname;
			}
			if ($telephone !== '') {
				$this->session->data['guest']['telephone'] = $telephone;
			}
		}

		foreach (array('payment_address', 'shipping_address') as $key) {
			if (empty($this->session->data[$key]) || !is_array($this->session->data[$key])) {
				continue;
			}
			if ($firstname !== '') {
				$this->session->data[$key]['firstname'] = $firstname;
			}
			if ($lastname !== '') {
				$this->session->data[$key]['lastname'] = $lastname;
			}
		}

		$json['success'] = true;
		$json['email'] = $email;
		$this->json($json);
	}

	private function logValidateAddress($stage, $data) {
		$message = 'Revolut Fast checkout validate_address [' . $stage . ']: ' . json_encode($data);

		if (isset($this->log) && is_object($this->log) && method_exists($this->log, 'write')) {
			$this->log->write($message);
			return;
		}

		$logger = new Log('revolut_fast_checkout.log');
		$logger->write($message);
	}

	/**
	 * Register Revolut Pay Fast-checkout address webhook once per URL/mode.
	 * Uses a clean HTTPS URL (no &amp;language= from SEO rewrites).
	 *
	 * @return array{ok:bool,reason:string}
	 */
	private function ensureFastCheckoutWebhook() {
		$result = array('ok' => false, 'reason' => 'unknown');
		$is_test = (bool)$this->config->get('payment_revolut_test');
		$mode = $is_test ? 'sandbox' : 'prod';

		$base = defined('HTTPS_SERVER') ? (string)HTTPS_SERVER : '';
		if ($base === '' && !empty($this->request->server['HTTP_HOST'])) {
			$base = 'https://' . $this->request->server['HTTP_HOST'] . '/';
		}
		$url = rtrim($base, '/') . '/index.php?route=extension/module/cyberpunks_checkout_facade/express_validate_address';

		if (strpos($url, 'https://') !== 0) {
			$result['reason'] = 'not_https';
			return $result;
		}

		$marker = defined('DIR_CACHE') ? (DIR_CACHE . 'cp_fast_checkout_webhook_' . $mode . '.json') : '';
		if ($marker !== '' && is_file($marker)) {
			$saved = json_decode((string)@file_get_contents($marker), true);
			if (is_array($saved) && !empty($saved['ok']) && isset($saved['url']) && $saved['url'] === $url) {
				return array('ok' => true, 'reason' => 'cached');
			}
		}

		$api_key = (string)$this->config->get('payment_revolut_api_key');
		if ($api_key === '') {
			$result['reason'] = 'no_api_key';
			return $result;
		}

		$file = DIR_SYSTEM . 'library/vendor/revolut/api_request.php';
		if (!is_file($file)) {
			$result['reason'] = 'no_api_client';
			return $result;
		}

		require_once($file);

		try {
			$api = new ApiRequest($api_key, $is_test);
			$res = $api->post('synchronous-webhooks', array(
				'event_type' => 'fast_checkout.validate_address',
				'url'        => $url,
			), true);

			$http = isset($res['http_code']) ? (int)$res['http_code'] : 0;
			$ok = ($http >= 200 && $http < 300);

			$result['ok'] = $ok;
			$result['reason'] = $ok ? 'registered' : ('http_' . $http);
			$result['url'] = $url;

			if ($ok && $marker !== '') {
				@file_put_contents($marker, json_encode(array(
					'ok'      => true,
					'url'     => $url,
					'updated' => time(),
				)));
			}

			$this->logValidateAddress('webhook_register', $result);
		} catch (Throwable $e) {
			$result['reason'] = 'exception';
			$this->logValidateAddress('webhook_register', array('error' => $e->getMessage()));
		}

		return $result;
	}

	/**
	 * Rebuild cart in the webhook request from the OC draft linked to the Revolut order.
	 */
	private function hydrateCartFromRevolutOrderRef($revolut_ref) {
		$revolut_ref = trim((string)$revolut_ref);
		if ($revolut_ref === '' || !is_file(DIR_APPLICATION . 'model/extension/payment/revolut.php')) {
			return false;
		}

		if ($this->cart->hasProducts()) {
			return true;
		}

		$this->load->model('extension/payment/revolut');
		$record = $this->model_extension_payment_revolut->getOrderByRevolutPublicId($revolut_ref);
		if (empty($record['order_id']) && method_exists($this->model_extension_payment_revolut, 'getOrderByRevolutOrderId')) {
			$record = $this->model_extension_payment_revolut->getOrderByRevolutOrderId($revolut_ref);
		}
		if (empty($record['order_id'])) {
			return false;
		}

		$this->load->model('checkout/order');
		$order = $this->model_checkout_order->getOrder((int)$record['order_id']);
		if (!$order) {
			return false;
		}

		if (!empty($order['currency_code'])) {
			$this->session->data['currency'] = $order['currency_code'];
		}

		$products = $this->model_checkout_order->getOrderProducts((int)$record['order_id']);
		if (!$products) {
			return false;
		}

		$this->cart->clear();

		foreach ($products as $product) {
			$option = array();
			$order_options = $this->model_checkout_order->getOrderOptions((int)$record['order_id'], (int)$product['order_product_id']);
			foreach ($order_options as $order_option) {
				$type = isset($order_option['type']) ? $order_option['type'] : '';
				if ($type === 'select' || $type === 'radio' || $type === 'image') {
					$option[(int)$order_option['product_option_id']] = (int)$order_option['product_option_value_id'];
				} elseif ($type === 'checkbox') {
					if (!isset($option[(int)$order_option['product_option_id']])) {
						$option[(int)$order_option['product_option_id']] = array();
					}
					$option[(int)$order_option['product_option_id']][] = (int)$order_option['product_option_value_id'];
				} else {
					$option[(int)$order_option['product_option_id']] = $order_option['value'];
				}
			}
			$this->cart->add((int)$product['product_id'], (int)$product['quantity'], $option);
		}

		if (!empty($order['shipping_code'])) {
			$this->rebuildShippingMethodsSession();
			$this->tryRestoreShippingMethod((string)$order['shipping_code']);
		}

		$this->logValidateAddress('hydrate_cart', array(
			'order_id' => (int)$record['order_id'],
			'products' => count($products),
		));

		return $this->cart->hasProducts();
	}

	public function express_shipping() {
		$json = array('status' => 'fail');

		if ($this->getCheckoutRedirect()) {
			$json['error'] = 'cart';
			$this->json($json);
			return;
		}

		if (!$this->cart->hasShipping()) {
			$json['status'] = 'success';
			$json['total'] = array('amount' => $this->getOrderTotalMinor());
			$this->json($json);
			return;
		}

		$input = $this->getJsonInput();

		// Apple/Google often send country-only on first address change — quote without full guest payload.
		$applied = $this->applyExpressWalletPayload($input, true);

		if (!$applied['success']) {
			$quoted = $this->seedExpressQuoteFromWalletAddress($input);

			if (!$quoted) {
				$json['error'] = $applied['error'];
				$this->json($json);
				return;
			}
		}

		$this->rebuildShippingMethodsSession();

		if (empty($this->session->data['shipping_methods'])) {
			$json['error'] = 'shipping_unavailable';
			$this->json($json);
			return;
		}

		$shipping_options = $this->buildExpressShippingOptions();

		if (!$shipping_options) {
			$json['error'] = 'shipping_unavailable';
			$this->json($json);
			return;
		}

		$first = $shipping_options[0];
		$this->setExpressShippingMethodById($first['id']);

		$json['status'] = 'success';
		$json['shippingOptions'] = $shipping_options;
		$json['total'] = array('amount' => $this->getOrderTotalMinor());

		$this->json($json);
	}

	public function express_shipping_option() {
		$json = array('status' => 'fail');

		if ($this->getCheckoutRedirect()) {
			$json['error'] = 'cart';
			$this->json($json);
			return;
		}

		$input = $this->getJsonInput();
		$option_id = isset($input['shipping_option_id']) ? (string)$input['shipping_option_id'] : '';

		if ($option_id === '' && isset($input['id'])) {
			$option_id = (string)$input['id'];
		}

		if ($option_id === '' || !$this->setExpressShippingMethodById($option_id)) {
			$json['error'] = 'shipping_option';
			$this->json($json);
			return;
		}

		$json['status'] = 'success';
		$json['total'] = array('amount' => $this->getOrderTotalMinor());

		$this->json($json);
	}

	public function express_prepare_order() {
		$json = array('success' => false);

		if ($this->getCheckoutRedirect()) {
			$json['error'] = 'cart';
			$this->json($json);
			return;
		}

		$input = $this->getJsonInput();
		$revolut_pay = !empty($input['revolut_pay']);
		if ($revolut_pay) {
			unset($input['revolut_pay']);
		}

		// Apple / Google Pay: full wallet payload. Revolut Pay: address comes later from Revolut, not this form.
		if ($input) {
			$input = $this->mergeGuestContactIntoWalletInput($input);
			$applied = $this->applyExpressWalletPayload($input);
			if (!$applied['success']) {
				$json['error'] = $applied['error'];
				$this->json($json);
				return;
			}
		}

		if (!$this->hasRealExpressGuestEmail()) {
			$json['error'] = 'email_required';
			$this->json($json);
			return;
		}

		// Ensure payment address exists (copy shipping or country-only quote).
		if (empty($this->session->data['payment_address']) || !is_array($this->session->data['payment_address'])) {
			if (!empty($this->session->data['shipping_address']) && is_array($this->session->data['shipping_address'])) {
				$this->session->data['payment_address'] = $this->session->data['shipping_address'];
			} else {
				$json['error'] = 'address';
				$this->json($json);
				return;
			}
		}

		if ($this->cart->hasShipping() && empty($this->session->data['shipping_method'])) {
			$this->rebuildShippingMethodsSession();
			$options = $this->buildExpressShippingOptions();
			if ($options) {
				$this->setExpressShippingMethodById($options[0]['id']);
			}
		}

		if ($this->cart->hasShipping() && empty($this->session->data['shipping_method'])) {
			$json['error'] = 'shipping_required';
			$this->json($json);
			return;
		}

		if (!$this->ensureExpressPaymentMethod()) {
			$json['error'] = 'payment_method';
			$this->json($json);
			return;
		}

		unset($this->session->data['revolut_order_id']);

		if ($revolut_pay) {
			// Email and phone stay on the guest. Name and street must come from Revolut afterwards.
			$this->stripExpressFormIdentityForRevolutPay();
		} else {
			foreach (array('payment_address', 'shipping_address') as $key) {
				if (empty($this->session->data[$key]) || !is_array($this->session->data[$key])) {
					continue;
				}
				if (empty($this->session->data[$key]['firstname']) && !empty($this->session->data['guest']['firstname'])) {
					$this->session->data[$key]['firstname'] = $this->session->data['guest']['firstname'];
				}
			}
		}

		if (!$this->createCheckoutOrderFromSession()) {
			$json['error'] = 'order';
			$this->json($json);
			return;
		}

		$json['success'] = true;
		$json['order_id'] = (int)$this->session->data['order_id'];
		$json['amount_minor'] = $this->getOrderTotalMinor();
		$this->json($json);
	}

	/**
	 * Revolut Pay draft: drop form name, street and country so confirm cannot store them.
	 * Shipping method is already chosen. Email and phone stay on the guest.
	 * Country on the order is written later from the Revolut address webhook.
	 */
	private function stripExpressFormIdentityForRevolutPay() {
		if (!empty($this->session->data['guest']) && is_array($this->session->data['guest'])) {
			$this->session->data['guest']['firstname'] = '';
			$this->session->data['guest']['lastname'] = '';
		}

		foreach (array('payment_address', 'shipping_address') as $key) {
			if (empty($this->session->data[$key]) || !is_array($this->session->data[$key])) {
				continue;
			}
			foreach (array('firstname', 'lastname', 'company', 'address_1', 'address_2', 'city', 'postcode', 'country', 'zone', 'zone_code', 'iso_code_2', 'iso_code_3', 'address_format') as $field) {
				$this->session->data[$key][$field] = '';
			}
			$this->session->data[$key]['country_id'] = 0;
			$this->session->data[$key]['zone_id'] = 0;
		}
	}

	/**
	 * After Revolut Pay: apply Merchant API + Fast-checkout ship cache onto the OC order.
	 */
	public function express_sync_from_revolut() {
		$json = array('success' => false);
		$input = $this->getJsonInput();
		$public_id = isset($input['public_id']) ? trim((string)$input['public_id']) : '';

		if ($public_id === '' || !is_file(DIR_APPLICATION . 'model/extension/payment/revolut.php')) {
			$json['error'] = 'public_id';
			$this->json($json);
			return;
		}

		$this->load->model('extension/payment/revolut');
		$record = $this->model_extension_payment_revolut->getOrderByRevolutPublicId($public_id);

		if (empty($record['revolut_id']) || empty($record['order_id'])) {
			$json['error'] = 'mapping';
			$this->json($json);
			return;
		}

		$revolut_id = (string)$record['revolut_id'];
		$oc_order_id = (int)$record['order_id'];
		$result = array('applied' => false, 'source' => 'none');

		$sync_file = DIR_SYSTEM . 'library/cyberpunks_revolut_order_sync.php';
		if (is_file($sync_file)) {
			require_once($sync_file);
			if (class_exists('CyberpunksRevolutOrderSync')) {
				$result = CyberpunksRevolutOrderSync::applyToOpenCartOrder($this->registry, $oc_order_id, $revolut_id);
			}
		}

		$json['success'] = true;
		$json['order_id'] = $oc_order_id;
		$json['sync_source'] = isset($result['source']) ? $result['source'] : 'none';
		$json['sync_street'] = !empty($result['street']);
		$json['sync_name'] = !empty($result['name']);
		$this->json($json);
	}

	public function express_bind_public_id() {
		$json = array('success' => false);
		$input = $this->getJsonInput();
		$public_id = isset($input['public_id']) ? trim((string)$input['public_id']) : '';

		if ($public_id === '') {
			$json['error'] = 'public_id';
			$this->json($json);
			return;
		}

		$this->session->data['cp_express_public_id'] = $public_id;

		// Mirror ship cache from revolut_id → public token when both exist.
		if (is_file(DIR_APPLICATION . 'model/extension/payment/revolut.php')) {
			$this->load->model('extension/payment/revolut');
			$record = $this->model_extension_payment_revolut->getOrderByRevolutPublicId($public_id);
			if (!empty($record['revolut_id'])) {
				$ship = $this->loadRevolutShipCache((string)$record['revolut_id']);
				if ($ship) {
					$this->saveRevolutShipCache($public_id, $ship);
				}
			}
		}

		$json['success'] = true;
		$this->json($json);
	}

	private function saveRevolutShipCache($ref, array $address) {
		$safe = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$ref);
		if ($safe === '' || !defined('DIR_CACHE') || !$address) {
			return false;
		}

		// Normalize both camelCase + snake_case so Merchant sync loadShipCache never misses.
		$normalized = $address;
		$street_1 = $this->expressStreetLine($address, 0);
		$street_2 = $this->expressStreetLine($address, 1);
		$city = $this->pickAddressField($address, array('city', 'locality'));
		$postcode = $this->pickAddressField($address, array('postcode', 'postalCode', 'zip'));
		if (preg_match('/^0+$/', $postcode)) {
			$postcode = '';
		}
		$region = $this->pickAddressField($address, array('region', 'administrativeArea', 'state'));
		$country = $this->pickAddressField($address, array('countryCode', 'country_code', 'country'));
		$name = $this->pickAddressField($address, array('name', 'full_name', 'recipient_name', 'recipientName'));

		$normalized['streetLine1'] = $street_1;
		$normalized['street_line_1'] = $street_1;
		$normalized['streetLine2'] = $street_2;
		$normalized['street_line_2'] = $street_2;
		$normalized['city'] = $city;
		$normalized['postcode'] = $postcode;
		$normalized['region'] = $region;
		$normalized['countryCode'] = $country;
		$normalized['country_code'] = $country;
		if ($name !== '') {
			$normalized['name'] = $name;
		}

		$ok = (bool)@file_put_contents(DIR_CACHE . 'cp_revolut_ship_' . $safe . '.json', json_encode($normalized));

		// Also mirror under public token / revolut_id when we can resolve the pair.
		if ($ok && is_file(DIR_APPLICATION . 'model/extension/payment/revolut.php')) {
			$this->load->model('extension/payment/revolut');
			$record = $this->model_extension_payment_revolut->getOrderByRevolutPublicId($ref);
			if (empty($record['order_id']) && method_exists($this->model_extension_payment_revolut, 'getOrderByRevolutOrderId')) {
				$record = $this->model_extension_payment_revolut->getOrderByRevolutOrderId($ref);
			}
			if (!empty($record['revolut_id'])) {
				$alt = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$record['revolut_id']);
				if ($alt !== '' && $alt !== $safe) {
					@file_put_contents(DIR_CACHE . 'cp_revolut_ship_' . $alt . '.json', json_encode($normalized));
				}
			}
			if (!empty($record['revolut_public_id'])) {
				$alt = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$record['revolut_public_id']);
				if ($alt !== '' && $alt !== $safe) {
					@file_put_contents(DIR_CACHE . 'cp_revolut_ship_' . $alt . '.json', json_encode($normalized));
				}
			}
		}

		return $ok;
	}

	private function loadRevolutShipCache($ref) {
		$safe = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$ref);
		if ($safe === '' || !defined('DIR_CACHE')) {
			return null;
		}
		$path = DIR_CACHE . 'cp_revolut_ship_' . $safe . '.json';
		if (!is_file($path)) {
			return null;
		}
		$decoded = json_decode((string)file_get_contents($path), true);
		return (is_array($decoded) && $decoded) ? $decoded : null;
	}

	private function isUsableWalletStreetAddress($address) {
		if (!is_array($address) || !$address) {
			return false;
		}
		$street = $this->expressStreetLine($address, 0);
		$city = $this->pickAddressField($address, array('city', 'locality'));
		$postcode = $this->pickAddressField($address, array('postcode', 'postalCode', 'zip'));
		if ($street === '') {
			return false;
		}
		return ($city !== '' || $postcode !== '');
	}

	/** Write Fast-checkout shipping onto the OC draft (webhook has no shopper session). */
	private function persistFastCheckoutAddressToOrder($revolut_ref, array $wallet_address) {
		$revolut_ref = trim((string)$revolut_ref);
		if ($revolut_ref === '' || !$this->isUsableWalletStreetAddress($wallet_address)) {
			return false;
		}
		if (!is_file(DIR_APPLICATION . 'model/extension/payment/revolut.php')) {
			return false;
		}

		$this->load->model('extension/payment/revolut');
		$record = $this->model_extension_payment_revolut->getOrderByRevolutPublicId($revolut_ref);
		if (empty($record['order_id']) && method_exists($this->model_extension_payment_revolut, 'getOrderByRevolutOrderId')) {
			$record = $this->model_extension_payment_revolut->getOrderByRevolutOrderId($revolut_ref);
		}
		if (empty($record['order_id'])) {
			return false;
		}

		$country_info = $this->getCountryByIso2($this->pickAddressField($wallet_address, array('countryCode', 'country_code', 'country')));
		if (!$country_info) {
			return false;
		}

		$street_1 = $this->expressStreetLine($wallet_address, 0);
		$street_2 = $this->expressStreetLine($wallet_address, 1);
		$city = $this->pickAddressField($wallet_address, array('city', 'locality'));
		if (strcasecmp($street_1, 'Express checkout') === 0) {
			$street_1 = '';
		}
		if (strcasecmp($city, 'City') === 0) {
			$city = '';
		}
		if ($street_1 === '') {
			return false;
		}
		$postcode = $this->pickAddressField($wallet_address, array('postcode', 'postalCode', 'zip'));
		if (preg_match('/^0+$/', $postcode)) {
			$postcode = '';
		}
		$region = $this->pickAddressField($wallet_address, array('region', 'administrativeArea', 'state'));
		$zone_id = $this->resolveZoneId((int)$country_info['country_id'], $region);
		$zone_name = $region;

		if ($zone_id) {
			$this->load->model('localisation/zone');
			$zone_info = $this->model_localisation_zone->getZone($zone_id);
			if ($zone_info) {
				$zone_name = $zone_info['name'];
			}
		}

		$firstname = '';
		$lastname = '';
		$recipient = $this->sanitizeExpressValue($this->pickAddressField($wallet_address, array('name', 'full_name', 'recipient_name', 'recipientName')));
		if ($recipient !== '' && strcasecmp($recipient, 'Guest') !== 0 && strcasecmp($recipient, 'Customer') !== 0 && strcasecmp($recipient, 'Guest Customer') !== 0) {
			$parts = preg_split('/\s+/', $recipient, 2);
			$firstname = isset($parts[0]) ? $parts[0] : '';
			$lastname = isset($parts[1]) ? $parts[1] : '';
		}

		$oc_order_id = (int)$record['order_id'];
		$set = array(
			"payment_address_1 = '" . $this->db->escape($street_1) . "'",
			"payment_address_2 = '" . $this->db->escape($street_2) . "'",
			"payment_city = '" . $this->db->escape($city) . "'",
			"payment_postcode = '" . $this->db->escape($postcode) . "'",
			"payment_country = '" . $this->db->escape($country_info['name']) . "'",
			"payment_country_id = '" . (int)$country_info['country_id'] . "'",
			"payment_zone = '" . $this->db->escape($zone_name) . "'",
			"payment_zone_id = '" . (int)$zone_id . "'",
			"payment_address_format = '" . $this->db->escape($country_info['address_format']) . "'",
			"shipping_address_1 = '" . $this->db->escape($street_1) . "'",
			"shipping_address_2 = '" . $this->db->escape($street_2) . "'",
			"shipping_city = '" . $this->db->escape($city) . "'",
			"shipping_postcode = '" . $this->db->escape($postcode) . "'",
			"shipping_country = '" . $this->db->escape($country_info['name']) . "'",
			"shipping_country_id = '" . (int)$country_info['country_id'] . "'",
			"shipping_zone = '" . $this->db->escape($zone_name) . "'",
			"shipping_zone_id = '" . (int)$zone_id . "'",
			"shipping_address_format = '" . $this->db->escape($country_info['address_format']) . "'",
			"date_modified = NOW()",
		);

		// Never overwrite real names with empty strings (wiped customer column in admin).
		if ($firstname !== '' || $lastname !== '') {
			$set[] = "firstname = '" . $this->db->escape($firstname) . "'";
			$set[] = "lastname = '" . $this->db->escape($lastname) . "'";
			$set[] = "payment_firstname = '" . $this->db->escape($firstname) . "'";
			$set[] = "payment_lastname = '" . $this->db->escape($lastname) . "'";
			$set[] = "shipping_firstname = '" . $this->db->escape($firstname) . "'";
			$set[] = "shipping_lastname = '" . $this->db->escape($lastname) . "'";
		}

		$this->db->query(
			"UPDATE `" . DB_PREFIX . "order` SET " . implode(', ', $set) . " WHERE order_id = '" . (int)$oc_order_id . "'"
		);

		return true;
	}

	private function loadPaymentReviewData(&$data) {
		$this->load->language('extension/module/cyberpunks_checkout_facade');
		$data['text_cp_payment_method_label'] = $this->language->get('text_payment_method_label');

		$this->load->model('tool/image');
		$this->load->model('setting/extension');

		$data['products'] = array();

		foreach ($this->cart->getProducts() as $product) {
			$option_data = array();

			foreach ($product['option'] as $option) {
				$cp_display_name = '';

				if (is_file(DIR_APPLICATION . 'model/extension/module/cyberpunks_shop_option_fields.php') && isset($option['option_id'])) {
					$this->load->model('extension/module/cyberpunks_shop_option_fields');
					$cp_display_name = $this->model_extension_module_cyberpunks_shop_option_fields->resolveDisplayName((int)$product['product_id'], (int)$option['option_id']);
				}

				if ($cp_display_name === '') {
					$cp_display_name = isset($option['display_name']) ? (string)$option['display_name'] : '';
				}

				if ($cp_display_name === '') {
					$cp_display_name = str_replace(array('-', '_'), ' ', (string)$option['name']);
					$cp_display_name = ucwords($cp_display_name);
				}

				$option_data[] = array(
					'display_name' => $cp_display_name,
					'name'         => $option['name'],
					'value'        => (utf8_strlen($option['value']) > 60) ? utf8_substr($option['value'], 0, 60) . '..' : $option['value']
				);
			}

			// Default product thumb + optional variant_image / fields — theme picks priority.
			$thumb = '';
			$variant_image = '';
			$cart_image = isset($product['image']) ? ltrim((string)$product['image'], '/') : '';

			if ($cart_image !== '' && strpos($cart_image, 'catalog/view/theme/') === 0) {
				$thumb = '/' . $cart_image;
			} elseif ($cart_image !== '' && is_file(DIR_IMAGE . $cart_image)) {
				$thumb = $this->model_tool_image->resize($cart_image, 80, 80);
			}

			if ($thumb === '') {
				$thumb = '/catalog/view/theme/cybershops/media/altruist-bundle/Banner-1.webp';
			}

			if (is_file(DIR_SYSTEM . 'library/cyberpunks_shop_variant_images_storage.php')) {
				require_once(DIR_SYSTEM . 'library/cyberpunks_shop_variant_images_storage.php');

				if (method_exists('CyberpunksShopVariantImagesStorage', 'resolveCartImage')) {
					$variant_mappings = $this->config->get('module_cyberpunks_variant_images_mappings');
					if (!is_array($variant_mappings)) {
						$variant_mappings = array();
					}

					$resolved_image = CyberpunksShopVariantImagesStorage::resolveCartImage(
						$variant_mappings,
						(int)$product['product_id'],
						isset($product['option']) && is_array($product['option']) ? $product['option'] : array()
					);

					if ($resolved_image !== '') {
						if (method_exists('CyberpunksShopVariantImagesStorage', 'pathToUrl')) {
							$variant_image = CyberpunksShopVariantImagesStorage::pathToUrl($resolved_image, $this->model_tool_image, 80, 80);
						} else {
							$resolved = ltrim((string)$resolved_image, '/');
							if (strpos($resolved, 'catalog/view/theme/') === 0) {
								$variant_image = '/' . $resolved;
							} elseif ($resolved !== '' && is_file(DIR_IMAGE . $resolved)) {
								$variant_image = $this->model_tool_image->resize($resolved, 80, 80);
							} else {
								$variant_image = '/' . $resolved;
							}
						}
					}
				}
			}

			$product_row = array(
				'product_id'    => $product['product_id'],
				'name'          => $product['name'],
				'thumb'         => $thumb,
				'variant_image' => $variant_image,
				'quantity'      => $product['quantity'],
				'total'         => $this->currency->format($product['total'], $this->session->data['currency']),
				'option'        => $option_data,
				'href'          => $this->url->link('product/product', 'product_id=' . $product['product_id'])
			);

			if (is_file(DIR_APPLICATION . 'model/extension/module/cyberpunks_shop_product_fields.php')) {
				$this->load->model('extension/module/cyberpunks_shop_product_fields');
				$product_row = $this->model_extension_module_cyberpunks_shop_product_fields->attachProductFields($product_row);
			}

			$data['products'][] = $product_row;
		}

		$cp_total_label_overrides = $this->config->get('module_cyberpunks_language_overrides_total_labels');
		if (!is_array($cp_total_label_overrides)) {
			$cp_total_label_overrides = array();
		}

		$totals = array();
		$taxes = $this->cart->getTaxes();
		$total = 0;

		$total_data = array(
			'totals' => &$totals,
			'taxes'  => &$taxes,
			'total'  => &$total
		);

		$sort_order = array();
		$results = $this->model_setting_extension->getExtensions('total');

		foreach ($results as $key => $value) {
			$sort_order[$key] = (int)$this->config->get('total_' . $value['code'] . '_sort_order');
		}

		array_multisort($sort_order, SORT_ASC, $results);

		foreach ($results as $result) {
			if ($this->config->get('total_' . $result['code'] . '_status')) {
				$this->load->model('extension/total/' . $result['code']);
				$this->{'model_extension_total_' . $result['code']}->getTotal($total_data);
			}
		}

		$sort_order = array();
		foreach ($totals as $key => $value) {
			$sort_order[$key] = $value['sort_order'];
		}
		array_multisort($sort_order, SORT_ASC, $totals);

		$data['totals'] = array();
		foreach ($totals as $total_row) {
			$cp_total_code = isset($total_row['code']) ? (string)$total_row['code'] : '';
			$cp_total_title = $total_row['title'];
			if ($cp_total_code !== '' && !empty($cp_total_label_overrides[$cp_total_code])) {
				$cp_total_title = $cp_total_label_overrides[$cp_total_code];
			}

			$data['totals'][] = array(
				'code'  => isset($total_row['code']) ? $total_row['code'] : '',
				'title' => $cp_total_title,
				'text'  => $this->currency->format($total_row['value'], $this->session->data['currency'])
			);
		}

		$data['coupon_code'] = isset($this->session->data['coupon']) ? (string)$this->session->data['coupon'] : '';

		$data['coupon_combine_notice'] = '';
		$data['coupon_discount_label'] = '';
		if (is_file(DIR_SYSTEM . 'library/cyberpunks_coupon_combine.php')) {
			require_once(DIR_SYSTEM . 'library/cyberpunks_coupon_combine.php');
			if (class_exists('CyberpunksCouponCombine')) {
				$data['coupon_combine_notice'] = CyberpunksCouponCombine::noticeCode($this->session);
				$data['coupon_discount_label'] = CyberpunksCouponCombine::discountLabel($this);
			}
		}

		$data['cp_checkout_summary'] = $this->buildCheckoutOrderSummary();
	}

	/**
	 * Name, contact, shipping label and one-line address for the /payment review page (e.g. COD).
	 *
	 * @return array<string,string>
	 */
	private function buildCheckoutOrderSummary() {
		$out = array(
			'full_name'              => '',
			'email'                  => '',
			'telephone'              => '',
			'shipping_method'        => '',
			'payment_method_title'   => '',
			'ships_to'               => '',
		);

		$pa = (isset($this->session->data['payment_address']) && is_array($this->session->data['payment_address'])) ? $this->session->data['payment_address'] : array();
		$sa = (isset($this->session->data['shipping_address']) && is_array($this->session->data['shipping_address'])) ? $this->session->data['shipping_address'] : array();
		$guest = (isset($this->session->data['guest']) && is_array($this->session->data['guest'])) ? $this->session->data['guest'] : array();

		$fn = isset($pa['firstname']) ? trim((string)$pa['firstname']) : '';
		$ln = isset($pa['lastname']) ? trim((string)$pa['lastname']) : '';

		if ($fn === '' && $ln === '' && $guest) {
			$fn = isset($guest['firstname']) ? trim((string)$guest['firstname']) : '';
			$ln = isset($guest['lastname']) ? trim((string)$guest['lastname']) : '';
		}

		$out['full_name'] = trim($fn . ' ' . $ln);

		if ($guest && isset($guest['email'])) {
			$out['email'] = trim((string)$guest['email']);
		} elseif (isset($pa['email'])) {
			$out['email'] = trim((string)$pa['email']);
		}

		if ($guest && isset($guest['telephone'])) {
			$out['telephone'] = trim((string)$guest['telephone']);
		} elseif (isset($pa['telephone'])) {
			$out['telephone'] = trim((string)$pa['telephone']);
		}

		if (isset($this->session->data['shipping_method']['title'])) {
			$out['shipping_method'] = trim((string)$this->session->data['shipping_method']['title']);
		}

		if (isset($this->session->data['payment_method']['title'])) {
			$out['payment_method_title'] = trim((string)$this->session->data['payment_method']['title']);
		}

		$addr_src = $pa;

		if ($this->cart->hasShipping() && $sa && isset($sa['address_1']) && trim((string)$sa['address_1']) !== '') {
			$addr_src = $sa;
		}

		$out['ships_to'] = $this->formatCheckoutSummaryAddressLine($addr_src);

		return $out;
	}

	/**
	 * @param array $a payment or shipping address row from session
	 */
	private function formatCheckoutSummaryAddressLine($a) {
		if (!is_array($a)) {
			return '';
		}

		$parts = array();

		$append = function ($v) use (&$parts) {
			$v = trim((string)$v);

			if ($v !== '') {
				$parts[] = $v;
			}
		};

		$append(isset($a['postcode']) ? $a['postcode'] : '');
		$append(isset($a['country']) ? $a['country'] : '');
		$append(isset($a['zone']) ? $a['zone'] : '');
		$append(isset($a['city']) ? $a['city'] : '');
		$append(isset($a['address_1']) ? $a['address_1'] : '');
		$append(isset($a['company']) ? $a['company'] : '');
		$append(isset($a['address_2']) ? $a['address_2'] : '');

		return implode(', ', $parts);
	}

	private function hydrateSections(&$json) {
		$json['sections'] = array(
			'payment_method' => $this->renderPaymentMethodSection()
		);

		$preserve_payment = $this->cpPreservePaymentMethodCode;
		$this->cpPreservePaymentMethodCode = '';

		if ($preserve_payment !== '' && $this->tryRestorePaymentMethod($preserve_payment)) {
			$json['sections']['payment_method'] = $this->renderPaymentMethodSection();
		}

		if ($this->cart->hasShipping()) {
			$json['sections']['shipping_method'] = $this->renderControllerOutput('checkout/shipping_method');
		}
	}

	private function renderControllerOutput($route) {
		$previous = $this->response->getOutput();
		$this->response->setOutput('');

		$output = $this->load->controller($route);

		if (!is_string($output) || $output === '') {
			$output = $this->response->getOutput();
		}

		$this->response->setOutput($previous);

		return is_string($output) ? $output : '';
	}

	private function renderPaymentMethodSection() {
		$saved_status = array();

		// Express wallets live on /checkout; hide duplicate Revolut methods from the list.
		foreach (array('payment_revolut_prb_status', 'payment_revolut_pay_status') as $key) {
			$saved_status[$key] = $this->config->get($key);
			$this->config->set($key, 0);
		}

		$output = $this->renderControllerOutput('checkout/payment_method');

		if ($this->maybeAutoSelectSinglePayment()) {
			$output = $this->renderControllerOutput('checkout/payment_method');
		}

		foreach ($saved_status as $key => $value) {
			$this->config->set($key, $value);
		}

		if (isset($this->session->data['payment_method']['code'])
			&& in_array($this->session->data['payment_method']['code'], array('revolut_prb', 'revolut_pay'), true)
		) {
			unset($this->session->data['payment_method']);
			$this->maybeAutoSelectSinglePayment();
		}

		return $output;
	}

	private function isAutoSinglePaymentEnabled() {
		$v = $this->config->get('module_cyberpunks_checkout_facade_auto_single_payment');

		if ($v === null) {
			return true;
		}

		return (string)$v === '1';
	}

	private function maybeAutoSelectSinglePayment() {
		if (!$this->isAutoSinglePaymentEnabled()) {
			return false;
		}

		if (!isset($this->session->data['payment_methods']) || !is_array($this->session->data['payment_methods'])) {
			return false;
		}

		if (count($this->session->data['payment_methods']) !== 1) {
			return false;
		}

		$code = key($this->session->data['payment_methods']);

		if (isset($this->session->data['payment_method']['code']) && $this->session->data['payment_method']['code'] === $code) {
			return false;
		}

		$this->session->data['payment_method'] = $this->session->data['payment_methods'][$code];

		return true;
	}

	private function hasMinimumQuantityViolation() {
		$products = $this->cart->getProducts();

		foreach ($products as $product) {
			$product_total = 0;

			foreach ($products as $product_2) {
				if ($product_2['product_id'] == $product['product_id']) {
					$product_total += $product_2['quantity'];
				}
			}

			if ($product['minimum'] > $product_total) {
				return true;
			}
		}

		return false;
	}

	private function validateGuestPayload() {
		$json = array();

		if ((utf8_strlen(trim($this->request->post['firstname'])) < 1) || (utf8_strlen(trim($this->request->post['firstname'])) > 32)) {
			$json['error']['firstname'] = $this->language->get('error_firstname');
		}

		if ((utf8_strlen(trim($this->request->post['lastname'])) < 1) || (utf8_strlen(trim($this->request->post['lastname'])) > 32)) {
			$json['error']['lastname'] = $this->language->get('error_lastname');
		}

		if ((utf8_strlen($this->request->post['email']) > 96) || !filter_var($this->request->post['email'], FILTER_VALIDATE_EMAIL)) {
			$json['error']['email'] = $this->language->get('error_email');
		}

		if ((utf8_strlen($this->request->post['telephone']) < 3) || (utf8_strlen($this->request->post['telephone']) > 32)) {
			$json['error']['telephone'] = $this->language->get('error_telephone');
		}

		if ((utf8_strlen(trim($this->request->post['address_1'])) < 3) || (utf8_strlen(trim($this->request->post['address_1'])) > 128)) {
			$json['error']['address_1'] = $this->language->get('error_address_1');
		}

		if ((utf8_strlen(trim($this->request->post['city'])) < 2) || (utf8_strlen(trim($this->request->post['city'])) > 128)) {
			$json['error']['city'] = $this->language->get('error_city');
		}

		$country_id = isset($this->request->post['country_id']) ? (int)$this->request->post['country_id'] : 0;
		$postcode = isset($this->request->post['postcode']) ? (string)$this->request->post['postcode'] : '';

		$this->load->model('localisation/country');

		$country_info = $country_id ? $this->model_localisation_country->getCountry($country_id) : null;

		if ($country_info && $country_info['postcode_required'] && (utf8_strlen(trim($postcode)) < 2 || utf8_strlen(trim($postcode)) > 10)) {
			$json['error']['postcode'] = $this->language->get('error_postcode');
		}

		if ($country_id <= 0) {
			$json['error']['country'] = $this->language->get('error_country');
		}

		// Zone/region is optional for our checkout: shipping & payments are determined by country.
		// Use zone_id=0 when user didn't pick a region.
		if (!isset($this->request->post['zone_id']) || $this->request->post['zone_id'] === '' || !is_numeric($this->request->post['zone_id'])) {
			$this->request->post['zone_id'] = 0;
		}

		if (isset($this->request->post['customer_group_id']) && is_array($this->config->get('config_customer_group_display')) && in_array($this->request->post['customer_group_id'], $this->config->get('config_customer_group_display'))) {
			$customer_group_id = $this->request->post['customer_group_id'];
		} else {
			$customer_group_id = $this->config->get('config_customer_group_id');
		}

		$this->load->model('account/custom_field');
		$custom_fields = $this->model_account_custom_field->getCustomFields($customer_group_id);

		foreach ($custom_fields as $custom_field) {
			if ($custom_field['location'] == 'affiliate') {
				continue;
			}

			if ($custom_field['required'] && empty($this->request->post['custom_field'][$custom_field['location']][$custom_field['custom_field_id']])) {
				$json['error']['custom_field' . $custom_field['custom_field_id']] = sprintf($this->language->get('error_custom_field'), $custom_field['name']);
			} elseif (($custom_field['type'] == 'text') && !empty($custom_field['validation']) && !filter_var($this->request->post['custom_field'][$custom_field['location']][$custom_field['custom_field_id']], FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => $custom_field['validation'])))) {
				$json['error']['custom_field' . $custom_field['custom_field_id']] = sprintf($this->language->get('error_custom_field'), $custom_field['name']);
			}
		}

		if ($this->config->get('captcha_' . $this->config->get('config_captcha') . '_status') && in_array('guest', (array)$this->config->get('config_captcha_page'))) {
			$captcha = $this->load->controller('extension/captcha/' . $this->config->get('config_captcha') . '/validate');

			if ($captcha) {
				$json['error']['captcha'] = $captcha;
			}
		}

		return $json;
	}

	private function persistGuestPayload() {
		if (isset($this->request->post['customer_group_id']) && is_array($this->config->get('config_customer_group_display')) && in_array($this->request->post['customer_group_id'], $this->config->get('config_customer_group_display'))) {
			$customer_group_id = $this->request->post['customer_group_id'];
		} else {
			$customer_group_id = $this->config->get('config_customer_group_id');
		}

		$this->session->data['account'] = 'guest';
		$this->session->data['guest']['customer_group_id'] = $customer_group_id;
		$this->session->data['guest']['firstname'] = $this->sanitizeExpressValue(isset($this->request->post['firstname']) ? $this->request->post['firstname'] : '');
		$this->session->data['guest']['lastname'] = $this->sanitizeExpressValue(isset($this->request->post['lastname']) ? $this->request->post['lastname'] : '');
		$this->session->data['guest']['email'] = $this->sanitizeExpressValue(isset($this->request->post['email']) ? $this->request->post['email'] : '');
		$this->session->data['guest']['telephone'] = $this->sanitizeExpressValue(isset($this->request->post['telephone']) ? $this->request->post['telephone'] : '');
		$this->session->data['guest']['custom_field'] = isset($this->request->post['custom_field']['account']) ? $this->request->post['custom_field']['account'] : array();

		$this->session->data['payment_address']['firstname'] = $this->session->data['guest']['firstname'];
		$this->session->data['payment_address']['lastname'] = $this->session->data['guest']['lastname'];
		$this->session->data['payment_address']['company'] = $this->sanitizeExpressValue(isset($this->request->post['company']) ? $this->request->post['company'] : '');
		$this->session->data['payment_address']['address_1'] = $this->sanitizeExpressValue(isset($this->request->post['address_1']) ? $this->request->post['address_1'] : '');
		$this->session->data['payment_address']['address_2'] = $this->sanitizeExpressValue(isset($this->request->post['address_2']) ? $this->request->post['address_2'] : '');
		$this->session->data['payment_address']['postcode'] = $this->sanitizeExpressValue(isset($this->request->post['postcode']) ? $this->request->post['postcode'] : '');
		$this->session->data['payment_address']['city'] = $this->sanitizeExpressValue(isset($this->request->post['city']) ? $this->request->post['city'] : '');
		$this->session->data['payment_address']['country_id'] = $this->request->post['country_id'];
		$this->session->data['payment_address']['zone_id'] = $this->request->post['zone_id'];
		$this->session->data['payment_address']['custom_field'] = isset($this->request->post['custom_field']['address']) ? $this->request->post['custom_field']['address'] : array();

		$this->load->model('localisation/country');
		$country_info = $this->model_localisation_country->getCountry($this->request->post['country_id']);

		if ($country_info) {
			$this->session->data['payment_address']['country'] = $country_info['name'];
			$this->session->data['payment_address']['iso_code_2'] = $country_info['iso_code_2'];
			$this->session->data['payment_address']['iso_code_3'] = $country_info['iso_code_3'];
			$this->session->data['payment_address']['address_format'] = $country_info['address_format'];
		} else {
			$this->session->data['payment_address']['country'] = '';
			$this->session->data['payment_address']['iso_code_2'] = '';
			$this->session->data['payment_address']['iso_code_3'] = '';
			$this->session->data['payment_address']['address_format'] = '';
		}

		$this->load->model('localisation/zone');
		$zone_info = $this->model_localisation_zone->getZone($this->request->post['zone_id']);

		if ($zone_info) {
			$this->session->data['payment_address']['zone'] = $zone_info['name'];
			$this->session->data['payment_address']['zone_code'] = $zone_info['code'];
		} else {
			$this->session->data['payment_address']['zone'] = '';
			$this->session->data['payment_address']['zone_code'] = '';
		}

		// Ensure tax calculations (including shipping quotes) use the latest address.
		$this->tax->setPaymentAddress((int)$this->request->post['country_id'], (int)$this->request->post['zone_id']);

		$this->session->data['guest']['shipping_address'] = true;

		$preserve_shipping_code = '';

		if (isset($this->session->data['shipping_method']['code'])) {
			$preserve_shipping_code = $this->session->data['shipping_method']['code'];
		}

		if ($this->cart->hasShipping()) {
			// Always mirror the full payment address (do not leave a country-only shipping row).
			$this->session->data['shipping_address'] = $this->session->data['payment_address'];
			$this->tax->setShippingAddress((int)$this->request->post['country_id'], (int)$this->request->post['zone_id']);
		}

		// Rebuild payment method list for the new address, then apply UI selection from save_guest POST (see checkout.twig collectGuestPayload).
		$this->renderControllerOutput('checkout/payment_method');

		if (isset($this->request->post['payment_method']) && is_string($this->request->post['payment_method']) && $this->request->post['payment_method'] !== '') {
			$pm = $this->request->post['payment_method'];

			if (isset($this->session->data['payment_methods'][$pm])) {
				$this->session->data['payment_method'] = $this->session->data['payment_methods'][$pm];
			}
		}

		$this->cpPreservePaymentMethodCode = $this->getCurrentPaymentMethodCode();

		unset($this->session->data['shipping_method']);
		unset($this->session->data['shipping_methods']);
		unset($this->session->data['payment_method']);
		unset($this->session->data['payment_methods']);

		if ($this->cart->hasShipping()) {
			$this->rebuildShippingMethodsSession();
			$this->tryRestoreShippingMethod($preserve_shipping_code);
		}
	}

	private function getCurrentPaymentMethodCode() {
		if (isset($this->session->data['payment_method']['code']) && is_string($this->session->data['payment_method']['code'])) {
			return $this->session->data['payment_method']['code'];
		}

		return '';
	}

	/**
	 * Re-select payment in session after checkout/payment_method rebuilt the list.
	 *
	 * @param string $preserve_code Value from payment_method['code'] before unset.
	 * @return bool True if session payment_method was set.
	 */
	private function tryRestorePaymentMethod($preserve_code) {
		if ($preserve_code === '' || !is_string($preserve_code)) {
			return false;
		}

		if (!isset($this->session->data['payment_methods']) || !is_array($this->session->data['payment_methods'])) {
			return false;
		}

		if (isset($this->session->data['payment_methods'][$preserve_code])) {
			$this->session->data['payment_method'] = $this->session->data['payment_methods'][$preserve_code];

			return true;
		}

		foreach ($this->session->data['payment_methods'] as $method) {
			if (isset($method['code']) && $method['code'] === $preserve_code) {
				$this->session->data['payment_method'] = $method;

				return true;
			}
		}

		return false;
	}

	private function rebuildShippingMethodsSession() {
		if (!isset($this->session->data['shipping_address'])) {
			return;
		}

		$method_data = array();

		$this->load->model('setting/extension');

		$results = $this->model_setting_extension->getExtensions('shipping');

		foreach ($results as $result) {
			if ($this->config->get('shipping_' . $result['code'] . '_status')) {
				$this->load->model('extension/shipping/' . $result['code']);

				$quote = $this->{'model_extension_shipping_' . $result['code']}->getQuote($this->session->data['shipping_address']);

				if ($quote) {
					$method_data[$result['code']] = array(
						'title'      => $quote['title'],
						'quote'      => $quote['quote'],
						'sort_order' => $quote['sort_order'],
						'error'      => $quote['error']
					);
				}
			}
		}

		$sort_order = array();

		foreach ($method_data as $key => $value) {
			$sort_order[$key] = $value['sort_order'];
		}

		array_multisort($sort_order, SORT_ASC, $method_data);

		$this->session->data['shipping_methods'] = $method_data;
	}

	private function tryRestoreShippingMethod($code) {
		if ($code === '' || !is_string($code)) {
			return;
		}

		if (!isset($this->session->data['shipping_methods']) || !is_array($this->session->data['shipping_methods'])) {
			return;
		}

		$parts = explode('.', $code, 2);

		if (!isset($parts[0]) || !isset($parts[1])) {
			return;
		}

		if (!isset($this->session->data['shipping_methods'][$parts[0]]['quote'][$parts[1]])) {
			return;
		}

		$this->session->data['shipping_method'] = $this->session->data['shipping_methods'][$parts[0]]['quote'][$parts[1]];
	}

	private function getJsonInput() {
		$raw = file_get_contents('php://input');
		$data = json_decode($raw, true);

		return is_array($data) ? $data : array();
	}

	private function splitExpressName($name) {
		$name = $this->sanitizeExpressValue($name);

		if ($name === '') {
			return array('', '');
		}

		$parts = explode(' ', $name, 2);

		return array($parts[0], isset($parts[1]) ? $parts[1] : '');
	}

	private function getCountryByIso2($iso_code_2) {
		$iso = strtoupper(trim((string)$iso_code_2));

		if ($iso === '') {
			return null;
		}

		// Common aliases
		if ($iso === 'UK') {
			$iso = 'GB';
		}

		$query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "country` WHERE iso_code_2 = '" . $this->db->escape($iso) . "' AND status = '1' LIMIT 1");

		if ($query && $query->num_rows) {
			return $query->row;
		}

		// Revolut occasionally sends ISO3 (e.g. CYP) or a country name.
		if (strlen($iso) === 3) {
			$query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "country` WHERE iso_code_3 = '" . $this->db->escape($iso) . "' AND status = '1' LIMIT 1");

			if ($query && $query->num_rows) {
				return $query->row;
			}
		}

		$query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "country` WHERE LCASE(name) = '" . $this->db->escape(strtolower($iso_code_2)) . "' AND status = '1' LIMIT 1");

		return ($query && $query->num_rows) ? $query->row : null;
	}

	private function resolveZoneId($country_id, $region) {
		$region = trim((string)$region);

		if (!$country_id || $region === '') {
			return 0;
		}

		$this->load->model('localisation/zone');

		$zones = $this->model_localisation_zone->getZonesByCountryId((int)$country_id);

		foreach ($zones as $zone) {
			if (strcasecmp((string)$zone['name'], $region) === 0 || strcasecmp((string)$zone['code'], $region) === 0) {
				return (int)$zone['zone_id'];
			}
		}

		return 0;
	}

	private function extractExpressWalletAddress($input) {
		if (isset($input['shippingAddress']) && is_array($input['shippingAddress'])) {
			return $input['shippingAddress'];
		}

		if (isset($input['address']) && is_array($input['address'])) {
			return $input['address'];
		}

		if (isset($input['billingAddress']) && is_array($input['billingAddress'])) {
			return $input['billingAddress'];
		}

		return is_array($input) ? $input : array();
	}

	private function expressStreetLine($address, $index) {
		$index = (int)$index;

		// W3C: addressLine is usually an array; some Google Pay browsers send a single string.
		if (isset($address['addressLine'])) {
			if (is_array($address['addressLine']) && isset($address['addressLine'][$index])) {
				$line = $this->sanitizeExpressValue($address['addressLine'][$index]);
				if ($line !== '') {
					return $line;
				}
			} elseif ($index === 0 && is_string($address['addressLine'])) {
				$line = $this->sanitizeExpressValue($address['addressLine']);
				if ($line !== '') {
					return $line;
				}
			}
		}

		if (isset($address['addressLines'])) {
			if (is_array($address['addressLines']) && isset($address['addressLines'][$index])) {
				$line = $this->sanitizeExpressValue($address['addressLines'][$index]);
				if ($line !== '') {
					return $line;
				}
			} elseif ($index === 0 && is_string($address['addressLines'])) {
				$line = $this->sanitizeExpressValue($address['addressLines']);
				if ($line !== '') {
					return $line;
				}
			}
		}

		if ($index === 0) {
			foreach (array('streetLine1', 'street_line_1', 'line_1', 'address_line_1') as $key) {
				if (!empty($address[$key])) {
					$line = $this->sanitizeExpressValue($address[$key]);
					if ($line !== '') {
						return $line;
					}
				}
			}
		}

		if ($index === 1) {
			foreach (array('streetLine2', 'street_line_2', 'line_2', 'address_line_2') as $key) {
				if (!empty($address[$key])) {
					$line = $this->sanitizeExpressValue($address[$key]);
					if ($line !== '') {
						return $line;
					}
				}
			}
		}

		return '';
	}

	private function hasUsableExpressGuestSession() {
		if (empty($this->session->data['guest']) || !is_array($this->session->data['guest'])) {
			return false;
		}

		$email = isset($this->session->data['guest']['email']) ? trim((string)$this->session->data['guest']['email']) : '';

		if ($email === '' || $email === 'express@cyberpunks.shop' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
			return false;
		}

		return $this->hasUsableExpressShippingAddress();
	}

	private function hasUsableExpressShippingAddress() {
		$shipping = (!empty($this->session->data['shipping_address']) && is_array($this->session->data['shipping_address']))
			? $this->session->data['shipping_address']
			: array();
		$payment = (!empty($this->session->data['payment_address']) && is_array($this->session->data['payment_address']))
			? $this->session->data['payment_address']
			: array();

		if (!$this->isJunkExpressAddress($shipping) || !$this->isJunkExpressAddress($payment)) {
			return true;
		}

		return false;
	}

	private function seedExpressQuoteFromWalletAddress($input) {
		$address = $this->extractExpressWalletAddress($input);
		$country_code = $this->pickAddressField($address, array('countryCode', 'country_code', 'country'));
		$country_info = $this->getCountryByIso2($country_code);

		if (!$country_info) {
			return false;
		}

		$region = $this->pickAddressField($address, array('region', 'administrativeArea', 'state'));
		$zone_id = $this->resolveZoneId((int)$country_info['country_id'], $region);
		$guest = (!empty($this->session->data['guest']) && is_array($this->session->data['guest'])) ? $this->session->data['guest'] : array();
		$firstname = $this->sanitizeExpressValue(isset($guest['firstname']) ? $guest['firstname'] : '');
		$lastname = $this->sanitizeExpressValue(isset($guest['lastname']) ? $guest['lastname'] : '');

		// Zone shipping only needs country_id — never invent Guest / Express checkout / City / 00000.
		$address_row = array(
			'firstname'      => $firstname,
			'lastname'       => $lastname,
			'company'        => '',
			'address_1'      => $this->expressStreetLine($address, 0),
			'address_2'      => $this->expressStreetLine($address, 1),
			'postcode'       => $this->pickAddressField($address, array('postcode', 'postalCode', 'zip')),
			'city'           => $this->pickAddressField($address, array('city', 'locality')),
			'country_id'     => (int)$country_info['country_id'],
			'zone_id'        => (int)$zone_id,
			'country'        => $country_info['name'],
			'iso_code_2'     => $country_info['iso_code_2'],
			'iso_code_3'     => $country_info['iso_code_3'],
			'address_format' => $country_info['address_format'],
			'zone'           => $region,
			'zone_code'      => '',
			'custom_field'   => array(),
		);

		$this->session->data['shipping_address'] = $address_row;
		$this->tax->setShippingAddress((int)$country_info['country_id'], (int)$zone_id);

		return true;
	}

	private function applyExpressWalletPayload($input, $allow_incomplete = false) {
		$address = $this->extractExpressWalletAddress($input);

		$country_code = '';

		if (isset($address['countryCode'])) {
			$country_code = $address['countryCode'];
		} elseif (isset($address['country_code'])) {
			$country_code = $address['country_code'];
		} elseif (isset($address['country'])) {
			$country_code = $address['country'];
		}

		$country_info = $this->getCountryByIso2($country_code);

		if (!$country_info) {
			return array('success' => false, 'error' => 'country');
		}

		$region = isset($address['region']) ? $this->sanitizeExpressValue($address['region']) : '';
		if ($region === '' && isset($address['administrativeArea'])) {
			$region = $this->sanitizeExpressValue($address['administrativeArea']);
		}
		$zone_id = $this->resolveZoneId((int)$country_info['country_id'], $region);

		$street_line_1 = $this->expressStreetLine($address, 0);
		$street_line_2 = $this->expressStreetLine($address, 1);
		$city = isset($address['city']) ? $this->sanitizeExpressValue($address['city']) : '';
		if ($city === '' && isset($address['locality'])) {
			$city = $this->sanitizeExpressValue($address['locality']);
		}
		$postcode = isset($address['postcode']) ? $this->sanitizeExpressValue($address['postcode']) : '';
		if ($postcode === '' && isset($address['postalCode'])) {
			$postcode = $this->sanitizeExpressValue($address['postalCode']);
		}

		if ($street_line_1 === '' || $city === '') {
			return array('success' => false, 'error' => 'address');
		}

		// Reject legacy fake seeds if they somehow reappear.
		if (
			strcasecmp($street_line_1, 'Express checkout') === 0
			|| strcasecmp($city, 'City') === 0
		) {
			return array('success' => false, 'error' => 'address');
		}

		$name = '';
		if (isset($input['name'])) {
			$name = (string)$input['name'];
		} elseif (isset($input['contact']['name'])) {
			$name = (string)$input['contact']['name'];
		} elseif (!empty($address['recipient'])) {
			$name = (string)$address['recipient'];
		} elseif (!empty($address['name'])) {
			// Google Pay / Chrome Payment Request sometimes uses `name` instead of `recipient`.
			$name = (string)$address['name'];
		} elseif (!empty($address['givenName']) || !empty($address['familyName'])) {
			$name = trim(
				(isset($address['givenName']) ? (string)$address['givenName'] : '') . ' ' .
				(isset($address['familyName']) ? (string)$address['familyName'] : '')
			);
		}

		// Billing address name as last resort (Apple/Google Pay sometimes puts full contact there).
		if ($name === '' && isset($input['billingAddress']) && is_array($input['billingAddress'])) {
			if (!empty($input['billingAddress']['recipient'])) {
				$name = (string)$input['billingAddress']['recipient'];
			} elseif (!empty($input['billingAddress']['name'])) {
				$name = (string)$input['billingAddress']['name'];
			}
		}

		list($firstname, $lastname) = $this->splitExpressName($name);

		$email = '';
		if (isset($input['email'])) {
			$email = trim((string)$input['email']);
		} elseif (isset($input['contact']['email'])) {
			$email = trim((string)$input['contact']['email']);
		}

		$telephone = '';
		if (isset($input['phone'])) {
			$telephone = trim((string)$input['phone']);
		} elseif (isset($input['contact']['phone'])) {
			$telephone = trim((string)$input['contact']['phone']);
		} elseif (!empty($address['phone'])) {
			$telephone = trim((string)$address['phone']);
		}

		if ($telephone === '0000000') {
			$telephone = '';
		}

		if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
			if (!empty($this->session->data['guest']['email'])) {
				$session_email = trim((string)$this->session->data['guest']['email']);
				if ($session_email !== '' && $session_email !== 'express@cyberpunks.shop' && filter_var($session_email, FILTER_VALIDATE_EMAIL)) {
					$email = $session_email;
				}
			}
		}

		if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
			if ($allow_incomplete) {
				return array('success' => false, 'error' => 'email');
			}

			return array('success' => false, 'error' => 'email');
		}

		$this->session->data['account'] = 'guest';
		$this->session->data['guest'] = array(
			'customer_group_id' => $this->config->get('config_customer_group_id'),
			'firstname'         => $firstname,
			'lastname'          => $lastname,
			'email'             => $email,
			'telephone'         => $telephone,
			'custom_field'      => array(),
		);

		$address_row = array(
			'firstname'    => $firstname,
			'lastname'     => $lastname,
			'company'      => '',
			'address_1'    => $street_line_1,
			'address_2'    => $street_line_2,
			'postcode'     => $postcode,
			'city'         => $city,
			'country_id'   => (int)$country_info['country_id'],
			'zone_id'        => $zone_id,
			'country'      => $country_info['name'],
			'iso_code_2'   => $country_info['iso_code_2'],
			'iso_code_3'   => $country_info['iso_code_3'],
			'address_format' => $country_info['address_format'],
			'zone'         => $region,
			'zone_code'    => '',
			'custom_field' => array(),
		);

		$this->session->data['payment_address'] = $address_row;
		$this->session->data['shipping_address'] = $address_row;

		$this->tax->setPaymentAddress((int)$country_info['country_id'], $zone_id);
		$this->tax->setShippingAddress((int)$country_info['country_id'], $zone_id);

		return array('success' => true);
	}

	private function getOrderTotalMinor() {
		$totals = array();
		$taxes = $this->cart->getTaxes();
		$total = 0;

		$total_data = array(
			'totals' => &$totals,
			'taxes'  => &$taxes,
			'total'  => &$total
		);

		$this->load->model('setting/extension');
		$results = $this->model_setting_extension->getExtensions('total');
		$sort_order = array();

		foreach ($results as $key => $value) {
			$sort_order[$key] = (int)$this->config->get('total_' . $value['code'] . '_sort_order');
		}

		array_multisort($sort_order, SORT_ASC, $results);

		foreach ($results as $result) {
			if ($this->config->get('total_' . $result['code'] . '_status')) {
				$this->load->model('extension/total/' . $result['code']);
				$this->{'model_extension_total_' . $result['code']}->getTotal($total_data);
			}
		}

		return $this->convertAmountToMinorUnits((float)$total, (string)$this->session->data['currency']);
	}

	private function convertAmountToMinorUnits($amount, $currency_code) {
		$formatter = new NumberFormatter('en_GB', NumberFormatter::CURRENCY);
		$formatter->setTextAttribute(NumberFormatter::CURRENCY_CODE, $currency_code);
		$fractional_length = (int)$formatter->getAttribute(NumberFormatter::FRACTION_DIGITS);
		$minor_unit_factor = pow(10, $fractional_length);

		return (int)round($amount * $minor_unit_factor);
	}

	private function buildExpressShippingOptions() {
		$options = array();

		if (empty($this->session->data['shipping_methods']) || !is_array($this->session->data['shipping_methods'])) {
			return $options;
		}

		foreach ($this->session->data['shipping_methods'] as $method) {
			if (empty($method['quote']) || !is_array($method['quote'])) {
				continue;
			}

			foreach ($method['quote'] as $quote) {
				if (empty($quote['code'])) {
					continue;
				}

				$cost = isset($quote['cost']) ? (float)$quote['cost'] : 0;
				$tax_class_id = isset($quote['tax_class_id']) ? (int)$quote['tax_class_id'] : 0;
				$cost_with_tax = $this->tax->calculate($cost, $tax_class_id, $this->config->get('config_tax'));

				$options[] = array(
					'id'          => (string)$quote['code'],
					'label'       => isset($quote['title']) ? (string)$quote['title'] : 'Shipping',
					'amount'      => $this->convertAmountToMinorUnits($cost_with_tax, (string)$this->session->data['currency']),
					'description' => isset($quote['delivery_days']) ? (string)$quote['delivery_days'] : '',
				);
			}
		}

		return $options;
	}

	private function getExpressShippingOptionsForCountryIso($country_iso) {
		$country_iso = strtoupper(trim((string)$country_iso));
		$country_id = 0;

		if ($country_iso !== '') {
			$country_info = $this->getCountryByIso2($country_iso);
			if ($country_info) {
				$country_id = (int)$country_info['country_id'];
			}
		}

		if (!$country_id && !empty($this->session->data['shipping_address']['country_id'])) {
			$country_id = (int)$this->session->data['shipping_address']['country_id'];
		}

		if (!$country_id && !empty($this->session->data['payment_address']['country_id'])) {
			$country_id = (int)$this->session->data['payment_address']['country_id'];
		}

		if (!$country_id) {
			$country_id = (int)$this->config->get('config_country');
		}

		if (!$country_id) {
			return array();
		}

		$this->seedExpressQuoteAddress($country_id);
		$this->rebuildShippingMethodsSession();

		return $this->buildExpressShippingOptions();
	}

	private function seedExpressQuoteAddress($country_id) {
		$this->load->model('localisation/country');
		$country_info = $this->model_localisation_country->getCountry((int)$country_id);

		if (!$country_info) {
			return;
		}

		$existing = (!empty($this->session->data['shipping_address']) && is_array($this->session->data['shipping_address']))
			? $this->session->data['shipping_address']
			: array();

		// Never wipe a real guest/payment street address — zone shipping only needs country_id.
		if (!$this->isJunkExpressAddress($existing)) {
			$zone_id = isset($existing['zone_id']) ? (int)$existing['zone_id'] : 0;

			if ((int)$existing['country_id'] !== (int)$country_info['country_id']) {
				$existing['country_id'] = (int)$country_info['country_id'];
				$existing['country'] = $country_info['name'];
				$existing['iso_code_2'] = $country_info['iso_code_2'];
				$existing['iso_code_3'] = $country_info['iso_code_3'];
				$existing['address_format'] = $country_info['address_format'];
				$existing['zone_id'] = 0;
				$existing['zone'] = '';
				$existing['zone_code'] = '';
				$zone_id = 0;
				$this->session->data['shipping_address'] = $existing;
			}

			$this->tax->setShippingAddress((int)$country_info['country_id'], $zone_id);
			return;
		}

		// Prefer copying a usable payment address rather than country-only placeholders.
		$payment = (!empty($this->session->data['payment_address']) && is_array($this->session->data['payment_address']))
			? $this->session->data['payment_address']
			: array();

		if (!$this->isJunkExpressAddress($payment)) {
			$this->session->data['shipping_address'] = $payment;
			$zone_id = isset($payment['zone_id']) ? (int)$payment['zone_id'] : 0;
			$this->tax->setShippingAddress((int)$payment['country_id'], $zone_id);
			return;
		}

		$guest = (!empty($this->session->data['guest']) && is_array($this->session->data['guest'])) ? $this->session->data['guest'] : array();

		$address_row = array(
			'firstname'      => $this->sanitizeExpressValue(isset($guest['firstname']) ? $guest['firstname'] : ''),
			'lastname'       => $this->sanitizeExpressValue(isset($guest['lastname']) ? $guest['lastname'] : ''),
			'company'        => '',
			'address_1'      => '',
			'address_2'      => '',
			'postcode'       => '',
			'city'           => '',
			'country_id'     => (int)$country_info['country_id'],
			'zone_id'        => 0,
			'country'        => $country_info['name'],
			'iso_code_2'     => $country_info['iso_code_2'],
			'iso_code_3'     => $country_info['iso_code_3'],
			'address_format' => $country_info['address_format'],
			'zone'           => '',
			'zone_code'      => '',
			'custom_field'   => array(),
		);

		$this->session->data['shipping_address'] = $address_row;
		$this->tax->setShippingAddress((int)$country_info['country_id'], 0);
	}

	private function setExpressShippingMethodById($option_id) {
		$option_id = (string)$option_id;

		if ($option_id === '' || empty($this->session->data['shipping_methods']) || !is_array($this->session->data['shipping_methods'])) {
			return false;
		}

		$parts = explode('.', $option_id, 2);

		if (!isset($parts[0]) || !isset($parts[1])) {
			return false;
		}

		if (!isset($this->session->data['shipping_methods'][$parts[0]]['quote'][$parts[1]])) {
			return false;
		}

		$this->session->data['shipping_method'] = $this->session->data['shipping_methods'][$parts[0]]['quote'][$parts[1]];

		return true;
	}

	private function ensureExpressPaymentMethod() {
		$this->renderPaymentMethodSection();

		if (isset($this->session->data['payment_methods']['revolut_card'])) {
			$this->session->data['payment_method'] = $this->session->data['payment_methods']['revolut_card'];

			return true;
		}

		return $this->maybeAutoSelectSinglePayment() && !empty($this->session->data['payment_method']);
	}

	private function createCheckoutOrderFromSession() {
		if (empty($this->session->data['payment_address'])) {
			return false;
		}

		if ($this->cart->hasShipping() && empty($this->session->data['shipping_method'])) {
			return false;
		}

		if (empty($this->session->data['payment_method'])) {
			return false;
		}

		$this->healExpressSessionAddresses();

		// Draft may still be quote-seed placeholders — express_sync_from_revolut fills real Revolut data after pay.
		// Do not block createOrder here or Revolut Pay returns "The provided order is not valid".

		// Apple Pay validate + createOrder can both call prepare — reuse draft only when total still matches.
		if (!empty($this->session->data['order_id'])) {
			$order_id = (int)$this->session->data['order_id'];
			$this->load->model('checkout/order');
			$existing = $this->model_checkout_order->getOrder($order_id);
			$cart_total = $this->getCartGrandTotal();

			if (
				$existing
				&& (int)$existing['order_status_id'] === 0
				&& abs((float)$existing['total'] - $cart_total) < 0.005
				&& $this->hasUsableExpressGuestSession()
			) {
				return $this->updateExpressOrderFromSession($order_id);
			}

			// Coupon / cart change left a stale draft — Revolut would get the wrong amount ("order is not valid").
			unset($this->session->data['order_id']);
			unset($this->session->data['revolut_order_id']);
		}

		$this->renderControllerOutput('checkout/confirm');

		return !empty($this->session->data['order_id']);
	}

	private function getCartGrandTotal() {
		$totals = array();
		$taxes = $this->cart->getTaxes();
		$total = 0;

		$total_data = array(
			'totals' => &$totals,
			'taxes'  => &$taxes,
			'total'  => &$total
		);

		$this->load->model('setting/extension');
		$results = $this->model_setting_extension->getExtensions('total');
		$sort_order = array();

		foreach ($results as $key => $value) {
			$sort_order[$key] = (int)$this->config->get('total_' . $value['code'] . '_sort_order');
		}

		array_multisort($sort_order, SORT_ASC, $results);

		foreach ($results as $result) {
			if ($this->config->get('total_' . $result['code'] . '_status')) {
				$this->load->model('extension/total/' . $result['code']);
				$this->{'model_extension_total_' . $result['code']}->getTotal($total_data);
			}
		}

		return (float)$total;
	}

	private function updateExpressOrderFromSession($order_id) {
		$order_id = (int)$order_id;
		if ($order_id <= 0) {
			return false;
		}

		$this->healExpressSessionAddresses();

		$payment = !empty($this->session->data['payment_address']) && is_array($this->session->data['payment_address'])
			? $this->sanitizeExpressAddressFields($this->session->data['payment_address'])
			: array();
		$shipping = !empty($this->session->data['shipping_address']) && is_array($this->session->data['shipping_address'])
			? $this->sanitizeExpressAddressFields($this->session->data['shipping_address'])
			: $payment;

		if ($this->isJunkExpressAddress($payment) && !$this->isJunkExpressAddress($shipping)) {
			$payment = $shipping;
		}
		if ($this->isJunkExpressAddress($shipping) && !$this->isJunkExpressAddress($payment)) {
			$shipping = $payment;
		}

		$guest = (!empty($this->session->data['guest']) && is_array($this->session->data['guest'])) ? $this->session->data['guest'] : array();
		$firstname = $this->sanitizeExpressValue(isset($guest['firstname']) ? $guest['firstname'] : '');
		$lastname = $this->sanitizeExpressValue(isset($guest['lastname']) ? $guest['lastname'] : '');
		$email = $this->sanitizeExpressValue(isset($guest['email']) ? $guest['email'] : '');
		$telephone = $this->sanitizeExpressValue(isset($guest['telephone']) ? $guest['telephone'] : '');

		$shipping_method = !empty($this->session->data['shipping_method']['title']) ? (string)$this->session->data['shipping_method']['title'] : '';
		$shipping_code = !empty($this->session->data['shipping_method']['code']) ? (string)$this->session->data['shipping_method']['code'] : '';

		// Never wipe street/name already written by Fast-checkout webhook with country-only session seeds.
		$this->load->model('checkout/order');
		$existing = $this->model_checkout_order->getOrder($order_id);
		if ($existing) {
			if ($firstname === '' && !empty($existing['firstname'])) {
				$firstname = $this->sanitizeExpressValue($existing['firstname']);
			}
			if ($lastname === '' && !empty($existing['lastname'])) {
				$lastname = $this->sanitizeExpressValue($existing['lastname']);
			}
			if ($email === '' && !empty($existing['email'])) {
				$email = $this->sanitizeExpressValue($existing['email']);
			}
			if ($telephone === '' && !empty($existing['telephone'])) {
				$telephone = $this->sanitizeExpressValue($existing['telephone']);
			}
			if ($this->isJunkExpressAddress($payment) && !empty($existing['payment_address_1'])) {
				$payment = array(
					'company'        => isset($existing['payment_company']) ? $existing['payment_company'] : '',
					'address_1'      => $existing['payment_address_1'],
					'address_2'      => isset($existing['payment_address_2']) ? $existing['payment_address_2'] : '',
					'city'           => isset($existing['payment_city']) ? $existing['payment_city'] : '',
					'postcode'       => isset($existing['payment_postcode']) ? $existing['payment_postcode'] : '',
					'country'        => isset($existing['payment_country']) ? $existing['payment_country'] : '',
					'country_id'     => isset($existing['payment_country_id']) ? $existing['payment_country_id'] : 0,
					'zone'           => isset($existing['payment_zone']) ? $existing['payment_zone'] : '',
					'zone_id'        => isset($existing['payment_zone_id']) ? $existing['payment_zone_id'] : 0,
					'address_format' => isset($existing['payment_address_format']) ? $existing['payment_address_format'] : '',
				);
			}
			if ($this->isJunkExpressAddress($shipping) && !empty($existing['shipping_address_1'])) {
				$shipping = array(
					'company'        => isset($existing['shipping_company']) ? $existing['shipping_company'] : '',
					'address_1'      => $existing['shipping_address_1'],
					'address_2'      => isset($existing['shipping_address_2']) ? $existing['shipping_address_2'] : '',
					'city'           => isset($existing['shipping_city']) ? $existing['shipping_city'] : '',
					'postcode'       => isset($existing['shipping_postcode']) ? $existing['shipping_postcode'] : '',
					'country'        => isset($existing['shipping_country']) ? $existing['shipping_country'] : '',
					'country_id'     => isset($existing['shipping_country_id']) ? $existing['shipping_country_id'] : 0,
					'zone'           => isset($existing['shipping_zone']) ? $existing['shipping_zone'] : '',
					'zone_id'        => isset($existing['shipping_zone_id']) ? $existing['shipping_zone_id'] : 0,
					'address_format' => isset($existing['shipping_address_format']) ? $existing['shipping_address_format'] : '',
				);
			}
			if ($shipping_method === '' && !empty($existing['shipping_method'])) {
				$shipping_method = (string)$existing['shipping_method'];
			}
			if ($shipping_code === '' && !empty($existing['shipping_code'])) {
				$shipping_code = (string)$existing['shipping_code'];
			}
		}

		$this->db->query(
			"UPDATE `" . DB_PREFIX . "order` SET
				firstname = '" . $this->db->escape($firstname) . "',
				lastname = '" . $this->db->escape($lastname) . "',
				email = '" . $this->db->escape($email) . "',
				telephone = '" . $this->db->escape($telephone) . "',
				payment_firstname = '" . $this->db->escape($firstname) . "',
				payment_lastname = '" . $this->db->escape($lastname) . "',
				payment_company = '" . $this->db->escape(isset($payment['company']) ? $payment['company'] : '') . "',
				payment_address_1 = '" . $this->db->escape(isset($payment['address_1']) ? $payment['address_1'] : '') . "',
				payment_address_2 = '" . $this->db->escape(isset($payment['address_2']) ? $payment['address_2'] : '') . "',
				payment_city = '" . $this->db->escape(isset($payment['city']) ? $payment['city'] : '') . "',
				payment_postcode = '" . $this->db->escape(isset($payment['postcode']) ? $payment['postcode'] : '') . "',
				payment_country = '" . $this->db->escape(isset($payment['country']) ? $payment['country'] : '') . "',
				payment_country_id = '" . (int)(isset($payment['country_id']) ? $payment['country_id'] : 0) . "',
				payment_zone = '" . $this->db->escape(isset($payment['zone']) ? $payment['zone'] : '') . "',
				payment_zone_id = '" . (int)(isset($payment['zone_id']) ? $payment['zone_id'] : 0) . "',
				payment_address_format = '" . $this->db->escape(isset($payment['address_format']) ? $payment['address_format'] : '') . "',
				shipping_firstname = '" . $this->db->escape($firstname) . "',
				shipping_lastname = '" . $this->db->escape($lastname) . "',
				shipping_company = '" . $this->db->escape(isset($shipping['company']) ? $shipping['company'] : '') . "',
				shipping_address_1 = '" . $this->db->escape(isset($shipping['address_1']) ? $shipping['address_1'] : '') . "',
				shipping_address_2 = '" . $this->db->escape(isset($shipping['address_2']) ? $shipping['address_2'] : '') . "',
				shipping_city = '" . $this->db->escape(isset($shipping['city']) ? $shipping['city'] : '') . "',
				shipping_postcode = '" . $this->db->escape(isset($shipping['postcode']) ? $shipping['postcode'] : '') . "',
				shipping_country = '" . $this->db->escape(isset($shipping['country']) ? $shipping['country'] : '') . "',
				shipping_country_id = '" . (int)(isset($shipping['country_id']) ? $shipping['country_id'] : 0) . "',
				shipping_zone = '" . $this->db->escape(isset($shipping['zone']) ? $shipping['zone'] : '') . "',
				shipping_zone_id = '" . (int)(isset($shipping['zone_id']) ? $shipping['zone_id'] : 0) . "',
				shipping_address_format = '" . $this->db->escape(isset($shipping['address_format']) ? $shipping['address_format'] : '') . "',
				shipping_method = '" . $this->db->escape($shipping_method) . "',
				shipping_code = '" . $this->db->escape($shipping_code) . "',
				date_modified = NOW()
			WHERE order_id = '" . (int)$order_id . "'"
		);

		return true;
	}

	private function getCheckoutRedirect() {
		if ((!$this->cart->hasProducts() && empty($this->session->data['vouchers'])) || (!$this->cart->hasStock() && !$this->config->get('config_stock_checkout'))) {
			return $this->url->link('checkout/cart');
		}

		if ($this->hasMinimumQuantityViolation()) {
			return $this->url->link('checkout/cart');
		}

		return '';
	}

	private function json($json) {
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}
}
