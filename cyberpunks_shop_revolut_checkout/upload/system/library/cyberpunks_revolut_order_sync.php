<?php
/**
 * Copy Revolut Pay shipping + customer onto an OpenCart order.
 * Address: Fast-checkout cache file (written by validate_address webhook).
 * Name/email: Merchant API customer object when present.
 */
class CyberpunksRevolutOrderSync {
	public static function applyToOpenCartOrder($registry, $oc_order_id, $revolut_order_id, $revolut_order = null) {
		$oc_order_id = (int)$oc_order_id;
		$revolut_order_id = trim((string)$revolut_order_id);
		$result = array('applied' => false, 'source' => 'none', 'detail' => '');

		if ($oc_order_id <= 0 || $revolut_order_id === '') {
			$result['detail'] = 'missing_ids';
			return $result;
		}

		$db = $registry->get('db');
		$log = $registry->get('log');

		// App return often lands before Revolut attaches shipping / billing_address / payer.
		$passed_order = (is_array($revolut_order) && !empty($revolut_order['id']));
		$ship = null;
		$source = 'none';
		$customer = array();
		$contact = array();
		$payer = array('name' => '', 'email' => '', 'phone' => '');
		$name = '';
		$email = '';
		$phone = '';

		for ($attempt = 0; $attempt < 3; $attempt++) {
			if ($attempt > 0) {
				usleep(400000);
				$passed_order = false;
			}

			if (!$passed_order) {
				$revolut_order = self::fetchOrder($registry, $revolut_order_id);
			}

			if (!is_array($revolut_order)) {
				$revolut_order = array();
			}

			$ship = self::loadShipCache($revolut_order_id, $revolut_order);
			$source = $ship ? 'cache' : 'none';

			if (!$ship) {
				$ship = self::extractShip($revolut_order);
				if ($ship) {
					$source = 'api';
				}
			}

			$customer = (isset($revolut_order['customer']) && is_array($revolut_order['customer'])) ? $revolut_order['customer'] : array();
			$customer = self::enrichCustomer($registry, $customer);
			$contact = (isset($revolut_order['shipping']['contact']) && is_array($revolut_order['shipping']['contact'])) ? $revolut_order['shipping']['contact'] : array();
			$payer = self::payerContact($revolut_order);

			// App profile wins over the stub customer we created with only the form email.
			$email = self::clean(isset($contact['email']) ? $contact['email'] : '');
			if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
				$email = self::clean(isset($payer['email']) ? $payer['email'] : '');
			}
			if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
				$email = self::clean(isset($customer['email']) ? $customer['email'] : '');
			}

			$name = self::clean(isset($contact['name']) ? $contact['name'] : '');
			if ($name === '') {
				$name = self::clean(isset($customer['full_name']) ? $customer['full_name'] : '');
			}
			if ($name === '' && !empty($customer['name'])) {
				$name = self::clean($customer['name']);
			}
			if ($name === '' && !empty($payer['name'])) {
				$name = self::clean($payer['name']);
			}
			if ($name === '' && is_array($ship)) {
				$name = self::pick($ship, array('name', 'full_name', 'recipient_name', 'recipientName'));
			}
			if ($name === '') {
				$name = self::cardholderName($revolut_order);
			}

			$phone = self::clean(isset($contact['phone']) ? $contact['phone'] : '');
			if ($phone === '') {
				$phone = self::clean(isset($payer['phone']) ? $payer['phone'] : '');
			}
			if ($phone === '') {
				$phone = self::clean(isset($customer['phone']) ? $customer['phone'] : '');
			}

			$street_ready = self::pick($ship, array('street_line_1', 'streetLine1', 'address_1', 'street')) !== '';
			if (($street_ready && $name !== '') || $attempt === 2) {
				break;
			}
		}

		$registry->get('load')->model('checkout/order');
		$existing = $registry->get('model_checkout_order')->getOrder($oc_order_id);
		if (!$existing) {
			$result['detail'] = 'oc_order_missing';
			return $result;
		}

		// Email and phone stay from the checkout form when the shopper entered them.
		$form_email = self::clean(isset($existing['email']) ? $existing['email'] : '');
		if ($form_email !== '' && filter_var($form_email, FILTER_VALIDATE_EMAIL)) {
			$email = $form_email;
		}

		$form_phone = self::clean(isset($existing['telephone']) ? $existing['telephone'] : '');
		if ($form_phone !== '') {
			$phone = $form_phone;
		}

		$pay_type = self::paymentMethodType($revolut_order);
		$pay_sub = self::paymentMethodSubtype($revolut_order);
		$is_revolut_pay = ($pay_type !== '' && strpos($pay_type, 'revolut') === 0)
			|| ($pay_sub !== '' && strpos($pay_sub, 'revolut') !== false);

		list($firstname, $lastname) = self::splitName($name);
		$had_revolut_name = ($firstname !== '' || $lastname !== '');
		// Apple/Google keep the wallet name already stored on the draft when the API has none.
		if (!$is_revolut_pay) {
			if ($firstname === '') {
				$firstname = self::clean(isset($existing['firstname']) ? $existing['firstname'] : '');
			}
			if ($lastname === '') {
				$lastname = self::clean(isset($existing['lastname']) ? $existing['lastname'] : '');
			}
		}

		$set = array(
			"date_modified = NOW()",
		);

		if ($is_revolut_pay || $had_revolut_name || $firstname !== '' || $lastname !== '') {
			$set[] = "firstname = '" . $db->escape($firstname) . "'";
			$set[] = "lastname = '" . $db->escape($lastname) . "'";
			$set[] = "payment_firstname = '" . $db->escape($firstname) . "'";
			$set[] = "payment_lastname = '" . $db->escape($lastname) . "'";
			$set[] = "shipping_firstname = '" . $db->escape($firstname) . "'";
			$set[] = "shipping_lastname = '" . $db->escape($lastname) . "'";
		}

		if ($phone !== '') {
			$set[] = "telephone = '" . $db->escape($phone) . "'";
		}

		if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
			$set[] = "email = '" . $db->escape($email) . "'";
		}

		// Overwrite stock "Revolut Pay" with real wallet/card type when API knows it.
		$payment_title = self::paymentMethodTitle($revolut_order);
		if ($payment_title !== '') {
			$set[] = "payment_method = '" . $db->escape($payment_title) . "'";
		}

		$street_1 = self::pick($ship, array('street_line_1', 'streetLine1', 'address_1', 'street'));
		$street_2 = self::pick($ship, array('street_line_2', 'streetLine2', 'address_2'));
		$city = self::pick($ship, array('city', 'locality'));
		$postcode = self::pick($ship, array('postcode', 'postalCode', 'zip'));
		$region = self::pick($ship, array('region', 'administrativeArea', 'state'));
		$country_code = self::pick($ship, array('country_code', 'countryCode', 'country'));

		if ($street_1 !== '' && ($city !== '' || $postcode !== '') && $country_code !== '') {
			$country = self::countryByIso($db, $country_code);
			if ($country) {
				$zone = self::resolveZone($db, (int)$country['country_id'], $region);
				$zone_name = $zone['name'] !== '' ? $zone['name'] : $region;
				foreach (array('payment', 'shipping') as $p) {
					$set[] = "{$p}_address_1 = '" . $db->escape($street_1) . "'";
					$set[] = "{$p}_address_2 = '" . $db->escape($street_2) . "'";
					$set[] = "{$p}_city = '" . $db->escape($city) . "'";
					$set[] = "{$p}_postcode = '" . $db->escape($postcode) . "'";
					$set[] = "{$p}_country = '" . $db->escape($country['name']) . "'";
					$set[] = "{$p}_country_id = '" . (int)$country['country_id'] . "'";
					$set[] = "{$p}_zone = '" . $db->escape($zone_name) . "'";
					$set[] = "{$p}_zone_id = '" . (int)$zone['zone_id'] . "'";
					$set[] = "{$p}_address_format = '" . $db->escape($country['address_format']) . "'";
				}
				$result['applied'] = true;
				$result['source'] = $source;
			}
		} elseif ($firstname !== '' || ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL))) {
			$result['applied'] = true;
			$result['source'] = 'contact';
		}

		$db->query("UPDATE `" . DB_PREFIX . "order` SET " . implode(', ', $set) . " WHERE order_id = '" . (int)$oc_order_id . "'");
		$result['street'] = ($street_1 !== '' || !empty($existing['shipping_address_1']));
		$result['name'] = ($name !== '' || $firstname !== '');
		$result['detail'] = 'street=' . ($result['street'] ? 'yes' : 'no') . ';name=' . ($result['name'] ? 'yes' : 'no');

		if ($log) {
			$log->write('CyberpunksRevolutOrderSync OC#' . $oc_order_id . ' source=' . $result['source'] . ' ' . $result['detail']);
		}

		return $result;
	}

	private static function fetchOrder($registry, $revolut_order_id) {
		$file = DIR_SYSTEM . 'library/vendor/revolut/api_request.php';
		if (!is_file($file)) {
			return array();
		}
		require_once($file);
		$config = $registry->get('config');
		$api = new ApiRequest($config->get('payment_revolut_api_key'), $config->get('payment_revolut_test'));
		$res = $api->get('orders/' . $revolut_order_id, true);
		return (!empty($res['response']) && is_array($res['response'])) ? $res['response'] : array();
	}

	private static function loadShipCache($revolut_order_id, array $revolut_order) {
		$refs = array($revolut_order_id);
		if (!empty($revolut_order['token'])) {
			$refs[] = $revolut_order['token'];
		}
		foreach ($refs as $ref) {
			$safe = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$ref);
			if ($safe === '' || !defined('DIR_CACHE')) {
				continue;
			}
			$path = DIR_CACHE . 'cp_revolut_ship_' . $safe . '.json';
			if (!is_file($path)) {
				continue;
			}
			$decoded = json_decode((string)file_get_contents($path), true);
			if (is_array($decoded) && self::pick($decoded, array('street_line_1', 'streetLine1', 'address_1', 'street')) !== '') {
				return $decoded;
			}
		}
		return null;
	}

	private static function extractShip(array $order) {
		if (isset($order['shipping']['address']) && is_array($order['shipping']['address'])) {
			if (self::pick($order['shipping']['address'], array('street_line_1', 'streetLine1', 'address_1', 'street')) !== '') {
				return $order['shipping']['address'];
			}
		}
		if (isset($order['shipping_address']) && is_array($order['shipping_address'])) {
			if (self::pick($order['shipping_address'], array('street_line_1', 'streetLine1', 'address_1', 'street')) !== '') {
				return $order['shipping_address'];
			}
		}
		if (isset($order['delivery_address']) && is_array($order['delivery_address'])) {
			if (self::pick($order['delivery_address'], array('street_line_1', 'streetLine1', 'address_1', 'street')) !== '') {
				return $order['delivery_address'];
			}
		}

		// Revolut Pay puts the app address on the payment when Fast checkout did not attach order.shipping.
		if (!empty($order['payments']) && is_array($order['payments'])) {
			foreach ($order['payments'] as $payment) {
				if (!is_array($payment) || empty($payment['billing_address']) || !is_array($payment['billing_address'])) {
					continue;
				}
				$state = isset($payment['state']) ? strtolower((string)$payment['state']) : '';
				if ($state === 'declined' || $state === 'failed' || $state === 'cancelled' || $state === 'canceled') {
					continue;
				}
				if (self::pick($payment['billing_address'], array('street_line_1', 'streetLine1', 'address_1', 'street')) !== '') {
					return $payment['billing_address'];
				}
			}
		}

		return array();
	}

	/** Customer record holds full_name/phone that the order object often omits. */
	private static function enrichCustomer($registry, array $customer) {
		$id = isset($customer['id']) ? trim((string)$customer['id']) : '';
		if ($id === '') {
			return $customer;
		}

		$has_name = self::clean(isset($customer['full_name']) ? $customer['full_name'] : '') !== ''
			|| self::clean(isset($customer['name']) ? $customer['name'] : '') !== '';
		$has_phone = self::clean(isset($customer['phone']) ? $customer['phone'] : '') !== '';
		if ($has_name && $has_phone) {
			return $customer;
		}

		$file = DIR_SYSTEM . 'library/vendor/revolut/api_request.php';
		if (!is_file($file)) {
			return $customer;
		}
		require_once($file);
		$config = $registry->get('config');
		$api = new ApiRequest($config->get('payment_revolut_api_key'), $config->get('payment_revolut_test'));
		$res = $api->get('customers/' . rawurlencode($id), true);
		$row = (!empty($res['response']) && is_array($res['response'])) ? $res['response'] : array();
		if (!$row) {
			return $customer;
		}

		foreach (array('full_name', 'name', 'email', 'phone') as $key) {
			if (self::clean(isset($customer[$key]) ? $customer[$key] : '') === '' && self::clean(isset($row[$key]) ? $row[$key] : '') !== '') {
				$customer[$key] = $row[$key];
			}
		}

		return $customer;
	}

	/** Cardholder name from payments[].payment_method when present. */
	private static function cardholderName(array $order) {
		if (empty($order['payments']) || !is_array($order['payments'])) {
			return '';
		}
		foreach ($order['payments'] as $payment) {
			if (!is_array($payment) || empty($payment['payment_method']) || !is_array($payment['payment_method'])) {
				continue;
			}
			$state = isset($payment['state']) ? strtolower((string)$payment['state']) : '';
			if ($state === 'declined' || $state === 'failed' || $state === 'cancelled' || $state === 'canceled') {
				continue;
			}
			$pm = $payment['payment_method'];
			$name = self::clean(isset($pm['cardholder_name']) ? $pm['cardholder_name'] : '');
			if ($name === '') {
				$name = self::clean(isset($pm['cardholderName']) ? $pm['cardholderName'] : '');
			}
			if ($name !== '') {
				return $name;
			}
		}
		return '';
	}

	/**
	 * Best-effort contact from payments[].payer (email/phone; name uncommon).
	 * @return array{name:string,email:string,phone:string}
	 */
	private static function payerContact(array $order) {
		$out = array('name' => '', 'email' => '', 'phone' => '');
		if (empty($order['payments']) || !is_array($order['payments'])) {
			return $out;
		}
		foreach ($order['payments'] as $payment) {
			if (!is_array($payment) || empty($payment['payer']) || !is_array($payment['payer'])) {
				continue;
			}
			$state = isset($payment['state']) ? strtolower((string)$payment['state']) : '';
			if ($state === 'declined' || $state === 'failed' || $state === 'cancelled' || $state === 'canceled') {
				continue;
			}
			$payer = $payment['payer'];
			$name = self::clean(isset($payer['full_name']) ? $payer['full_name'] : '');
			if ($name === '') {
				$name = self::clean(isset($payer['name']) ? $payer['name'] : '');
			}
			if ($name === '') {
				$fn = self::clean(isset($payer['first_name']) ? $payer['first_name'] : (isset($payer['firstname']) ? $payer['firstname'] : ''));
				$ln = self::clean(isset($payer['last_name']) ? $payer['last_name'] : (isset($payer['lastname']) ? $payer['lastname'] : ''));
				$name = trim($fn . ' ' . $ln);
			}
			$email = self::clean(isset($payer['email']) ? $payer['email'] : '');
			$phone = self::clean(isset($payer['phone']) ? $payer['phone'] : '');
			if ($name !== '' || $email !== '' || $phone !== '') {
				$out['name'] = $name;
				$out['email'] = $email;
				$out['phone'] = $phone;
				return $out;
			}
		}
		return $out;
	}

	/** Human title from payments[].payment_method.type — empty = leave OC alone. */
	private static function paymentMethodTitle(array $order) {
		$type = self::paymentMethodType($order);
		if ($type === 'apple_pay') {
			return 'Apple Pay';
		}
		if ($type === 'google_pay') {
			return 'Google Pay';
		}
		if ($type === 'card') {
			return 'Credit / Debit card';
		}
		if ($type === 'revolut_pay_card' || $type === 'revolut_pay_account' || $type === 'revolut_pay' || strpos($type, 'revolut') === 0) {
			return 'Revolut Pay';
		}
		$subtype = self::paymentMethodSubtype($order);
		if ($subtype !== '' && strpos($subtype, 'revolut') !== false) {
			return 'Revolut Pay';
		}
		if ($type === 'sepa_direct_debit') {
			return 'SEPA Direct Debit';
		}
		return '';
	}

	private static function paymentMethodSubtype(array $order) {
		if (empty($order['payments']) || !is_array($order['payments'])) {
			return '';
		}
		foreach ($order['payments'] as $payment) {
			if (!is_array($payment) || empty($payment['payment_method']) || !is_array($payment['payment_method'])) {
				continue;
			}
			$state = isset($payment['state']) ? strtolower((string)$payment['state']) : '';
			if ($state === 'declined' || $state === 'failed' || $state === 'cancelled' || $state === 'canceled') {
				continue;
			}
			if (empty($payment['payment_method']['subtype'])) {
				continue;
			}
			return strtolower(trim((string)$payment['payment_method']['subtype']));
		}
		return '';
	}

	private static function paymentMethodType(array $order) {
		if (empty($order['payments']) || !is_array($order['payments'])) {
			return '';
		}
		foreach ($order['payments'] as $payment) {
			if (!is_array($payment) || empty($payment['payment_method']['type'])) {
				continue;
			}
			$state = isset($payment['state']) ? strtolower((string)$payment['state']) : '';
			if ($state === 'declined' || $state === 'failed' || $state === 'cancelled' || $state === 'canceled') {
				continue;
			}
			return strtolower(trim((string)$payment['payment_method']['type']));
		}
		return '';
	}

	private static function pick($arr, $keys) {
		if (!is_array($arr)) {
			return '';
		}
		foreach ($keys as $key) {
			if (!isset($arr[$key])) {
				continue;
			}
			$val = self::clean($arr[$key]);
			if ($val !== '') {
				return $val;
			}
		}
		return '';
	}

	private static function clean($value) {
		$value = trim((string)$value);
		if ($value === '' || strcasecmp($value, 'undefined') === 0 || strcasecmp($value, 'null') === 0) {
			return '';
		}
		if (strcasecmp($value, 'Express checkout') === 0 || strcasecmp($value, 'City') === 0 || preg_match('/^0+$/', $value)) {
			return '';
		}
		if (strcasecmp($value, 'Guest') === 0 || strcasecmp($value, 'Customer') === 0) {
			return '';
		}
		return $value;
	}

	private static function splitName($name) {
		$name = trim((string)$name);
		if ($name === '') {
			return array('', '');
		}
		$parts = preg_split('/\s+/', $name, 2);
		return array($parts[0], isset($parts[1]) ? $parts[1] : '');
	}

	private static function countryByIso($db, $iso) {
		$iso = strtoupper(trim((string)$iso));
		if (strlen($iso) !== 2) {
			return null;
		}
		$q = $db->query("SELECT * FROM `" . DB_PREFIX . "country` WHERE iso_code_2 = '" . $db->escape($iso) . "' AND status = '1' LIMIT 1");
		return $q->num_rows ? $q->row : null;
	}

	private static function resolveZone($db, $country_id, $region) {
		$out = array('zone_id' => 0, 'name' => '');
		$region = trim((string)$region);
		if ($region === '') {
			return $out;
		}
		$q = $db->query("SELECT * FROM `" . DB_PREFIX . "zone` WHERE country_id = '" . (int)$country_id . "' AND (name = '" . $db->escape($region) . "' OR code = '" . $db->escape($region) . "') AND status = '1' LIMIT 1");
		if ($q->num_rows) {
			$out['zone_id'] = (int)$q->row['zone_id'];
			$out['name'] = $q->row['name'];
		}
		return $out;
	}
}
