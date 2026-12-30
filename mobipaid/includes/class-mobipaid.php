<?php

/**
 * Mobipaid payment gateway for WooCommerce.
 *
 * Checkout, webhook, refund and subscription cancellation logic for the
 * Mobipaid hosted payment page.
 *
 * @package Mobipaid
 * @since   1.0.0
 */

defined('ABSPATH') || exit; // Exit if accessed directly.

require_once __DIR__ . '/class-mobipaid-security.php';
require_once __DIR__ . '/class-mobipaid-api.php';
require_once __DIR__ . '/class-mobipaid-pos-link.php';

/**
 * WooCommerce payment gateway that redirects customers to Mobipaid.
 *
 * Card data never reaches this site: customers pay on the Mobipaid hosted page
 * and the site only receives the payment result (PCI DSS SAQ A scope).
 *
 * @since 1.0.0
 */
class Mobipaid extends WC_Payment_Gateway
{

 /**
  * Gateway ID, also used as the settings key and the log source.
  */
 public const ID = 'mobipaid';

 /**
  * GET /pos codes that end the POS link check: no response, bad key or suspended account.
  */
 private const POS_LINK_FINAL_CODES = array(0, 401, 403);

 /**
  * Largest webhook body accepted, in bytes (64 KB); larger bodies get 413.
  */
 private const WEBHOOK_MAX_BODY_BYTES = 65536;

 /**
  * Failed webhook attempts allowed per client IP inside the window; more get 429.
  */
 private const WEBHOOK_MAX_FAILURES = 20;

 /**
  * Failure window for the webhook rate limiter, in seconds (15 minutes).
  */
 private const WEBHOOK_FAILURE_WINDOW = 900;

 /**
  * Nonce action prefix for the cancellation link; the order ID is appended.
  */
 private const CANCEL_NONCE_ACTION = 'mobipaid_cancel_subscription_';

 /**
  * Query argument that carries the action of the cancellation link.
  */
 public const CANCEL_ACTION_ARG = 'mobipaid_action';

 /**
  * Value of CANCEL_ACTION_ARG that requests a subscription cancellation.
  */
 public const CANCEL_ACTION = 'cancel_subscription';

 /**
  * Absolute path of the includes/ directory, with a trailing slash.
  */
 public string $plugin_directory = '';

 /**
  * Mobipaid payment type; 'DB' (debit) charges the customer immediately.
  */
 public string $payment_type = 'DB';

 /**
  * Mobipaid access key from the settings; never logged unmasked.
  */
 public string $access_key = '';

 /**
  * Whether info and debug messages are logged; warnings and errors always are.
  */
 public bool $enable_logging = false;

 /**
  * Whether the sandbox environment is used instead of production.
  */
 public bool $is_test_mode = false;

 /**
  * WooCommerce logger (WC_Logger_Interface), created on first use by log().
  * @var WC_Logger_Interface|null
  */
 protected $logger = null;

 /**
  * Set up the gateway from its saved settings.
  *
  * Only the settings hooks are added here, because WooCommerce may build this
  * class more than once per request; all other hooks are added in mobipaid.php.
  *
  * @return void
  */
 public function __construct()
 {
  // Set the gateway ID
  $this->id = self::ID;

  // Title for backend.
  $this->method_title       = __('Mobipaid', 'mobipaid');
  $this->method_description = __('Mobipaid redirects customers to Mobipaid to enter their payment information.', 'mobipaid');

  // Title and icon for frontend.
  $this->icon     = plugins_url('assets/img/mp-logo.png', __DIR__);
  $this->supports = array(
   'products',
   'subscriptions',
   'subscription_cancellation',
   'refunds',
  );

  // Absolute path of the includes/ directory, with a trailing slash.
  $this->plugin_directory = plugin_dir_path(__FILE__);

  // Setup backend configuration.
  $this->init_form_fields();
  $this->init_settings();

  // Load settings into class properties.
  $this->title          = $this->get_option('title');
  $this->description    = $this->get_option('description');
  $this->payment_type   = 'DB';
  $this->access_key     = (string) $this->get_option('access_key');
  $this->enable_logging = 'yes' === $this->get_option('enable_logging');
  $this->is_test_mode   = 'yes' === $this->get_option('sandbox');
  $this->init_api();

  // Check the posted settings against the Mobipaid API, and save them only when they pass.
  add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
 }

 /**
  * Define the gateway settings fields.
  *
  * Shown on WooCommerce > Settings > Payments > Mobipaid; the access key
  * field is a password field with autocomplete turned off.
  *
  * @return void
  */
 public function init_form_fields()
 {
  $this->form_fields = array(
   'enabled'        => array(
    'title'   => __('Enable/Disable', 'mobipaid'),
    'label'   => __('Enable Mobipaid', 'mobipaid'),
    'type'    => 'checkbox',
    'default' => 'no',
   ),
   'sandbox'        => array(
    'title'   => __('Sandbox', 'mobipaid'),
    'label'   => __('Enable Development Mode', 'mobipaid'),
    'type'    => 'checkbox',
    'default' => 'no',
   ),
   'title'          => array(
    'title'       => __('Title', 'mobipaid'),
    'type'        => 'text',
    'description' => __('This is the title which the user sees during checkout.', 'mobipaid'),
    'default'     => __('Mobipaid', 'mobipaid'),
    'desc_tip'    => true,
   ),
   'description'    => array(
    'title'       => __('Description', 'mobipaid'),
    'type'        => 'text',
    'description' => __('This is the description which the user sees during checkout.', 'mobipaid'),
    'default'     => __('Pay with Mobipaid', 'mobipaid'),
    'desc_tip'    => true,
   ),
   'access_key'     => array(
    'title'             => __('Access Key', 'mobipaid'),
    'type'              => 'password',
    'description'       => __('* This is the access key, received from Mobipaid developer portal. ( required )<br><br>* Access key for development mode have the prefix mp_test_<br>* Access key for production mode have the prefix mp_live_', 'mobipaid'),
    'default'           => '',
    'custom_attributes' => array(
     'autocomplete' => 'off',
     'spellcheck'   => 'false',
    ),
   ),
   'enable_logging' => array(
    'title'       => __('Enable Logging', 'mobipaid'),
    'type'        => 'checkbox',
    'label'       => __('Enable transaction logging for mobipaid.', 'mobipaid'),
    'description' => __('Logs are written to WooCommerce > Status > Logs. Secrets, card numbers and customer contact details are redacted. Security warnings are always logged.', 'mobipaid'),
    'default'     => 'no',
   ),
  );
 }

 /**
  * Validate and sanitize the access key before it is saved.
  *
  * An empty field keeps the saved key, because the form never shows it;
  * WooCommerce shows the exception message as an error.
  *
  * @param string $key   Field key.
  * @param mixed  $value Posted value.
  *
  * @return string Sanitized access key.
  * @throws Exception When the key contains characters an access key never has.
  */
 public function validate_access_key_field($key, $value)
 {
  $value = is_string($value) ? trim(wp_unslash($value)) : '';

  if ('' !== $value && ! Mobipaid_Security::is_valid_access_key($value)) {
   throw new Exception(esc_html__('The access key is not valid. Copy it again from the Mobipaid developer portal.', 'mobipaid'));
  }

  return '' === $value ? (string) $this->get_option($key) : $value;
 }

 /**
  * Render a password field without its saved value.
  *
  * The saved access key is never sent to the browser; a placeholder tells
  * the merchant that a key is saved and how to keep it.
  *
  * @param string $key  Field key.
  * @param array  $data Field definition.
  *
  * @return string Field HTML.
  */
 public function generate_password_html($key, $data)
 {
  $saved = (string) $this->get_option($key);
  if ('' === $saved) {
   return parent::generate_password_html($key, $data);
  }

  $data['placeholder']  = __('Saved. Leave blank to keep the current key.', 'mobipaid');
  $this->settings[$key] = '';
  $html                 = parent::generate_password_html($key, $data);
  $this->settings[$key] = $saved;

  return $html;
 }

 /**
  * Save the posted settings, but only when they are valid.
  *
  * Validates every field and checks the access key with the Mobipaid API first;
  * on any error nothing is saved. WooCommerce has already checked nonce and capability.
  *
  * @return bool True when the settings were saved.
  */
 public function process_admin_options()
 {
  $this->init_settings();
  $post_data = $this->get_post_data();
  $settings  = $this->settings;
  $errors    = array();

  foreach ($this->get_form_fields() as $key => $field) {
   if ('title' === $this->get_field_type($field)) {
    continue;
   }

   try {
    $settings[$key] = $this->get_field_value($key, $field, $post_data);
   } catch (Exception $e) {
    $errors[] = $e->getMessage();
   }
  }

  if (array() === $errors) {
   $errors = $this->check_settings($settings);
  }

  if (array() !== $errors) {
   foreach ($errors as $error) {
    WC_Admin_Settings::add_error($error);
   }

   // The check configured the API with the rejected key; go back to the saved one.
   $this->init_api();
   return false;
  }

  $this->settings     = $settings;
  $this->access_key   = (string) $this->get_option('access_key');
  $this->is_test_mode = 'yes' === $this->get_option('sandbox');
  $this->init_api();

  // Same WooCommerce hooks the parent method fires, so other extensions still see the save.
  $option_key = $this->get_option_key();
  do_action('woocommerce_update_option', array('id' => $option_key)); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
  return update_option($option_key, apply_filters('woocommerce_settings_api_sanitized_fields_' . $this->id, $this->settings), 'yes'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
 }

 /**
  * Check settings before they are saved.
  *
  * An enabled gateway needs a key; a key must match Sandbox (mp_test_/mp_live_)
  * and be accepted by the Mobipaid API. A disabled gateway may have no key.
  *
  * @param array $settings Settings about to be saved.
  *
  * @return string[] Error messages; empty when the settings can be saved.
  */
 public function check_settings(array $settings)
 {
  $access_key   = (string) ($settings['access_key'] ?? '');
  $is_test_mode = 'yes' === ($settings['sandbox'] ?? 'no');

  if ('' === $access_key) {
   return 'yes' === ($settings['enabled'] ?? 'no')
    ? array(__('Please enter an access key!', 'mobipaid'))
    : array();
  }

  $key_mode = Mobipaid_Security::access_key_mode($access_key);
  if (null !== $key_mode && ('test' === $key_mode) !== $is_test_mode) {
   return array(
    $is_test_mode
     ? __('Sandbox is enabled, but the access key is a production key (mp_live_). Use a mp_test_ key or turn Sandbox off.', 'mobipaid')
     : __('Sandbox is disabled, but the access key is a development key (mp_test_). Use a mp_live_ key or turn Sandbox on.', 'mobipaid'),
   );
  }

  $error = $this->validate_pos_link($access_key, $is_test_mode);
  return null === $error ? array() : array($error);
 }

 /**
  * Check the access key with the Mobipaid API and make sure the POS link fits the store.
  *
  * Creates the POS link when none exists and adds store currencies it
  * does not accept yet, so checkout never fails on the currency.
  *
  * @param string $access_key   Mobipaid access key.
  * @param bool   $is_test_mode Whether to use the sandbox environment.
  *
  * @return string|null Error message, or null when the key and POS link are ready.
  */
 public function validate_pos_link($access_key, $is_test_mode)
 {
  Mobipaid_API::configure($access_key, $is_test_mode);
  $this->log('validate_pos_link: access_key ' . Mobipaid_Security::mask_secret((string) $access_key) . ', test mode ' . ($is_test_mode ? 'yes' : 'no'));

  $currencies = $this->get_store_currencies();
  if (array() === $currencies) {
   return __('Settings not saved: the store currency is not a valid ISO 4217 code.', 'mobipaid');
  }

  $check = Mobipaid_API::get_pos_link();
  $this->log('get_pos_link - results', 'info', $check);

  if (200 === $check['response']['code']) {
   return $this->add_missing_currencies($check['body'], $currencies);
  }

  // No point creating a POS link for a key the API refused or could not check.
  if (in_array($check['response']['code'], self::POS_LINK_FINAL_CODES, true)) {
   return $this->settings_error($check);
  }

  $result = Mobipaid_API::create_default_pos_link($currencies);
  $this->log('create_default_pos_link - results', 'info', $result);

  return 200 === $result['response']['code'] ? null : $this->settings_error($result);
 }

 /**
  * Get the currencies customers can pay in, as ISO 4217 codes.
  *
  * Uses the store currency; multi-currency plugins can add theirs with the
  * mobipaid_pos_currencies filter.
  *
  * @return string[] Upper-case currency codes.
  */
 public function get_store_currencies()
 {
  return Mobipaid_Pos_Link::normalize_currencies(
   apply_filters('mobipaid_pos_currencies', array(get_woocommerce_currency()))
  );
 }

 /**
  * Add store currencies that the merchant's POS link does not accept yet.
  *
  * A POS link with custom checkout fields is left alone, because PUT /pos
  * could drop their settings; the merchant adds the currency in Mobipaid.
  *
  * @param array    $pos_link   GET /pos response body.
  * @param string[] $currencies Store currencies.
  *
  * @return string|null Error message, or null when the POS link accepts every currency.
  */
 private function add_missing_currencies(array $pos_link, array $currencies)
 {
  $missing = Mobipaid_Pos_Link::missing_currencies($pos_link, $currencies);
  if (array() === $missing) {
   return null;
  }

  if (Mobipaid_Pos_Link::has_custom_fields($pos_link)) {
   return $this->pos_currency_error($missing);
  }

  $result = Mobipaid_API::update_pos_link(Mobipaid_Pos_Link::update_body($pos_link, $missing));
  $this->log('update_pos_link - results', 'info', $result);

  if (200 === $result['response']['code']) {
   return null;
  }

  $api_message = $this->api_message($result);

  return '' === $api_message
   ? $this->pos_currency_error($missing)
   : sprintf(
    /* translators: 1: comma-separated currency codes, 2: error message returned by the Mobipaid API. */
    __('Settings not saved: Mobipaid could not add %1$s to your POS link: %2$s', 'mobipaid'),
    implode(', ', $missing),
    $api_message
   );
 }

 /**
  * Build the error for currencies the POS link does not accept.
  *
  * Used when the plugin may not or could not add them itself,
  * so it tells the merchant to do it in Mobipaid.
  *
  * @param string[] $missing Currency codes.
  *
  * @return string Error message.
  */
 private function pos_currency_error(array $missing)
 {
  return sprintf(
   /* translators: %s: comma-separated currency codes, such as "EUR, USD". */
   __('Settings not saved: your Mobipaid POS link does not accept %s. Add it to the POS link in your Mobipaid account, then save again.', 'mobipaid'),
   implode(', ', $missing)
  );
 }

 /**
  * Turn a failed access key check into a settings error.
  *
  * Shows the API's own message when there is one; a network error or
  * an empty message gets the "could not be checked" text.
  *
  * @param array $result Normalised API response.
  *
  * @return string Error message.
  */
 private function settings_error(array $result)
 {
  // Code 0: the request never completed (network error), so the key was not checked.
  $api_message = 0 === $result['response']['code'] ? '' : $this->api_message($result);

  return '' === $api_message
   ? __('Settings not saved: the access key could not be checked with Mobipaid. Please try again later or contact Mobipaid support.', 'mobipaid')
   /* translators: %s: error message returned by the Mobipaid API. */
   : sprintf(__('Settings not saved: %s', 'mobipaid'), $api_message);
 }

 /**
  * Read the error message from a Mobipaid API response.
  *
  * The API uses "message" or "error_message"; the first one with
  * text is returned as plain text.
  *
  * @param array $result Normalised API response.
  *
  * @return string Plain text message, empty when there is none.
  */
 private function api_message(array $result)
 {
  foreach (array('message', 'error_message') as $field) {
   $message = Mobipaid_Security::plain_text($result['body'][$field] ?? '');
   if ('' !== $message) {
    return $message;
   }
  }

  return '';
 }

 /**
  * Tell whether the gateway can be offered at checkout.
  *
  * Requires WooCommerce's own checks (enabled, order limits) to pass
  * and a well-formed access key to be configured.
  *
  * @return bool True when the gateway is available.
  */
 public function is_available()
 {
  return parent::is_available() && Mobipaid_Security::is_valid_access_key($this->access_key);
 }

 /**
  * Read an order property through its getter method.
  *
  * Kept for backward compatibility with code written for 1.1.4 and earlier;
  * 'order_total' maps to get_total().
  *
  * @param WC_Order $order Order object.
  * @param string   $prop  Property name, e.g. 'currency' for get_currency().
  *
  * @return mixed Property value, or null when the getter does not exist.
  */
 public static function get_order_prop($order, $prop)
 {
  $getter = array($order, 'order_total' === $prop ? 'get_total' : 'get_' . $prop);

  return is_callable($getter) ? call_user_func($getter) : null;
 }

 /**
  * Write to the WooCommerce log with secrets and personal data redacted.
  *
  * Info and debug messages need logging enabled; warnings and errors are always
  * written, so security events such as forged webhooks are recorded (OWASP A09).
  *
  * @param string $message Log message.
  * @param string $level   PSR-3 level: debug, info, notice, warning, error, critical, alert, emergency.
  * @param mixed  $context Optional data appended as redacted JSON.
  *
  * @return void
  */
 public function log($message, $level = 'info', $context = null)
 {
  $always_logged = array('warning', 'error', 'critical', 'alert', 'emergency');
  if (! $this->enable_logging && ! in_array($level, $always_logged, true)) {
   return;
  }

  if (null === $this->logger) {
   $this->logger = wc_get_logger();
  }

  $message = Mobipaid_Security::redact((string) $message);
  if (null !== $context) {
   $message .= ': ' . wp_json_encode(Mobipaid_Security::redact($context));
  }

  $this->logger->log($level, $message, array('source' => self::ID));
 }

 /**
  * Pass the gateway credentials to the API client.
  *
  * Called whenever the access key or sandbox setting may have changed,
  * so the next API request uses the current settings.
  *
  * @return void
  */
 protected function init_api()
 {
  Mobipaid_API::configure($this->access_key, $this->is_test_mode);
 }

 /**
  * Create the Mobipaid hosted payment page URL for an order.
  *
  * Subscription orders get a recurring payment request, other orders a POS
  * payment link; only an HTTPS URL returned by Mobipaid is accepted.
  *
  * @param int|string $order_id       Order ID.
  * @param string     $transaction_id Mobipaid reference for the order.
  *
  * @return string HTTPS payment page URL.
  * @throws Exception When the order is missing or Mobipaid refuses the request.
  */
 protected function get_payment_url($order_id, $transaction_id)
 {
  $order = wc_get_order($order_id);
  if (! $order instanceof WC_Order) {
   throw new Exception(esc_html__('Error while Processing Request: please try again.', 'mobipaid'));
  }

  $currency     = $order->get_currency();
  $response_url = add_query_arg(
   array(
    'order_id' => $order->get_id(),
    'mp_token' => $this->generate_token($order),
   ),
   $this->get_mobipaid_response_url()
  );

  $body = array(
   'payment_type' => $this->payment_type,
   'currency'     => $currency,
   'cancel_url'   => wc_get_checkout_url(),
   'response_url' => $response_url,
  );

  if ($this->is_subscription($order->get_id())) {
   $body                     = array_merge($body, $this->get_mobipaid_subscription_parameter($order));
   $body['redirect_url']     = $this->get_return_url($order);
   $body['reference_number'] = $transaction_id;
   $body['request_methods']  = array('WEB');

   $this->log('get_payment_url (subscription) - body', 'info', $body);
   $results = Mobipaid_API::create_payment_request($body);
  } else {
   $body['return_url'] = $this->get_return_url($order);
   $body['cart_items'] = $this->get_cart_items($order->get_id());
   $body['reference']  = $transaction_id;
   $body['amount']     = (float) $order->get_total();

   $this->log('get_payment_url - body', 'info', $body);
   $results = Mobipaid_API::generate_pos_link($body);
  }

  $this->log('get_payment_url - results', 'info', $results);
  $code     = $results['response']['code'];
  $result   = $results['body']['result'] ?? '';
  $long_url = $results['body']['long_url'] ?? '';

  if (200 === $code && 'success' === $result && Mobipaid_Security::is_https_url($long_url)) {
   return $long_url;
  }

  // The customer sees a general message; the reason goes to the log for the merchant.
  $this->log(
   'Payment link failed for order #' . $order->get_id(),
   'warning',
   array(
    'code'    => $code,
    'message' => $this->api_message($results),
   )
  );

  if (422 === $code && 'currency' === ($results['body']['error_field'] ?? '')) {
   throw new Exception(esc_html__('We are sorry, currency is not supported. Please contact us.', 'mobipaid'));
  }

  throw new Exception(esc_html__('Error while Processing Request: please try again.', 'mobipaid'));
 }

 /**
  * Get the Mobipaid webhook endpoint URL.
  *
  * Built with rest_url(), so it also works with plain permalinks
  * and with a changed REST prefix.
  *
  * @return string Webhook endpoint URL without query arguments.
  */
 protected function get_mobipaid_response_url()
 {
  return rest_url(MOBIPAID_REST_NAMESPACE . '/' . MOBIPAID_REST_ROUTE);
 }

 /**
  * Build the recurring payment parameters for a subscription order.
  *
  * Mobipaid bills every 1 week, month or year starting one period from today (UTC),
  * so other periods and intervals are refused instead of being billed wrongly.
  *
  * @param WC_Order $order Order that contains or renews a subscription.
  *
  * @return array Frequency, start date, amounts and optional end date.
  * @throws Exception When the subscription is missing or its billing interval is unsupported.
  */
 protected function get_mobipaid_subscription_parameter($order)
 {
  $subscription = $this->get_order_subscription($order);
  if (! $subscription) {
   throw new Exception(esc_html__('Error while Processing Request: please try again.', 'mobipaid'));
  }

  $frequencies = array(
   'week'  => 'WEEKLY',
   'month' => 'MONTHLY',
   'year'  => 'YEARLY',
  );

  $period   = (string) $subscription->get_billing_period();
  $interval = (int) $subscription->get_billing_interval();

  // Mobipaid bills every 1 week, month or year; "every 2 months" would be billed monthly.
  if (! isset($frequencies[$period]) || 1 !== $interval) {
   throw new Exception(esc_html__('We are sorry, Mobipaid subscription payments only support weekly, monthly and yearly billing intervals.', 'mobipaid'));
  }

  $date_format = 'Y-m-d\TH:i:s.000\Z';
  $today_utc   = (int) strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC');

  $parameters = array(
   'payment_frequency'      => $frequencies[$period],
   'payment_start_date'     => gmdate($date_format, (int) strtotime('+1 ' . $period, $today_utc)),
   'initial_payment_amount' => (float) $order->get_total(),
   'amount'                 => (float) $subscription->get_total(),
  );

  $end_time = (int) $subscription->get_time('end');
  if ($end_time > 0) {
   $parameters['payment_end_date'] = gmdate($date_format, (int) strtotime('-1 ' . $period, $end_time));
  }

  return $parameters;
 }

 /**
  * Build the cart line items shown on the Mobipaid payment page.
  *
  * Unit prices include tax, like the order total Mobipaid charges; names are stripped
  * of HTML, items without a SKU get '-', and fees are included without a product.
  *
  * @param int|string $order_id Order ID.
  *
  * @return array[] Items with sku, name, qty and unit_price; empty when the order is missing.
  */
 public function get_cart_items($order_id)
 {
  $cart_items = array();
  $order      = wc_get_order($order_id);
  if (! $order instanceof WC_Order) {
   return $cart_items;
  }

  foreach ($order->get_items() as $item) {
   $product = is_callable(array($item, 'get_product')) ? $item->get_product() : false;
   $sku     = $product ? (string) $product->get_sku() : '';

   $cart_items[] = array(
    'sku'        => '' === $sku ? '-' : $sku,
    'name'       => wp_strip_all_tags($item->get_name()),
    'qty'        => $item->get_quantity(),
    'unit_price' => (float) $order->get_item_total($item, true),
   );
  }

  return $cart_items;
 }

 /**
  * Start the payment and send the customer to Mobipaid.
  *
  * Stores a fresh per-order secret on every attempt, so payment links
  * created by earlier attempts can no longer mark the order as paid.
  *
  * @param int|string $order_id Order ID.
  *
  * @return array{result: string, redirect?: string} 'success' with the payment page URL, or 'failure'.
  */
 public function process_payment($order_id)
 {
  $order = wc_get_order($order_id);
  if (! $order instanceof WC_Order) {
   wc_add_notice(__('Error while Processing Request: please try again.', 'mobipaid'), 'error');
   return array('result' => 'failure');
  }

  // A fresh secret for every attempt: links created by earlier attempts stop working.
  $transaction_id = 'wc-' . $order->get_order_number();
  $order->update_meta_data('_mobipaid_transaction_id', $transaction_id);
  $order->update_meta_data('_mobipaid_secret_key', bin2hex(random_bytes(32)));
  $order->update_meta_data('_mobipaid_token_version', Mobipaid_Security::TOKEN_VERSION);
  // The result of an earlier attempt must not make this attempt look paid.
  $order->update_meta_data('_mobipaid_payment_result', '');
  $order->save();

  try {
   $payment_url = $this->get_payment_url($order->get_id(), $transaction_id);
  } catch (Exception $e) {
   $this->log('process_payment: ' . $e->getMessage(), 'error');
   wc_add_notice($e->getMessage(), 'error');
   return array('result' => 'failure');
  }

  return array(
   'result'   => 'success',
   'redirect' => $payment_url,
  );
 }

 /**
  * Refund part of a Mobipaid payment from the order screen.
  *
  * WooCommerce has already checked the edit_shop_orders capability and the
  * nonce; the amount must be positive and the order paid with Mobipaid.
  *
  * @param int|string $order_id Order ID.
  * @param float|null $amount   Refund amount.
  * @param string     $reason   Refund reason.
  *
  * @return bool|WP_Error True on success, or WP_Error on failure.
  */
 public function process_refund($order_id, $amount = null, $reason = '')
 {
  $order = wc_get_order($order_id);
  if (! $order instanceof WC_Order || self::ID !== $order->get_payment_method()) {
   return new WP_Error('mobipaid_refund_invalid_order', __('Refund Failed', 'mobipaid'));
  }

  if (! is_numeric($amount) || (float) $amount <= 0) {
   return new WP_Error('mobipaid_refund_invalid_amount', __('Refund Failed', 'mobipaid') . ': ' . __('The refund amount must be greater than zero.', 'mobipaid'));
  }

  $payment_id = (string) $order->get_meta('_mobipaid_payment_id', true);
  if (! Mobipaid_Security::is_valid_payment_id($payment_id)) {
   return new WP_Error('mobipaid_refund_no_payment', __('Refund Failed', 'mobipaid') . ': ' . $this->no_payment_message());
  }

  $body = array(
   'email'  => $order->get_billing_email(),
   'amount' => (float) $amount,
  );

  $this->log('process_refund - order #' . $order->get_id() . ' request', 'info', $body);
  $results = Mobipaid_API::do_refund($payment_id, $body);
  $this->log('process_refund - results', 'info', $results);

  if ($this->is_refund_success($results)) {
   $order->add_order_note(__('Mobipaid partial refund successfull.', 'mobipaid'));
   return true;
  }

  $this->log('Refund failed for order #' . $order->get_id(), 'warning', $results);

  return new WP_Error('mobipaid_refund_failed', __('Refund Failed', 'mobipaid') . ': ' . $this->get_api_error_message($results));
 }

 /**
  * Refund the remaining amount when an admin sets the status to Refunded.
  *
  * Only the amount not yet refunded is sent, so partial refunds are never repeated;
  * on failure the admin is sent back and the status change is not saved.
  *
  * @param int|string $order_id  Order ID.
  * @param string     $status_to Target order status.
  *
  * @return void
  */
 public function process_full_refund($order_id, $status_to)
 {
  if ('refunded' !== $status_to || ! current_user_can('edit_shop_orders')) {
   return;
  }

  $order = wc_get_order($order_id);
  if (! $order instanceof WC_Order || self::ID !== $order->get_payment_method()) {
   return;
  }

  $amount = (float) $order->get_remaining_refund_amount();
  if ($amount <= 0) {
   return;
  }

  // Any status may be refunded, as long as Mobipaid has a payment for the order.
  $payment_id = (string) $order->get_meta('_mobipaid_payment_id', true);
  if (! Mobipaid_Security::is_valid_payment_id($payment_id)) {
   $this->stop_full_refund($order, $this->no_payment_message());
  }

  $body = array(
   'email'  => $order->get_billing_email(),
   'amount' => $amount,
  );

  $this->log('process_full_refund - order #' . $order->get_id() . ' request', 'info', $body);
  $results = Mobipaid_API::do_refund($payment_id, $body);
  $this->log('process_full_refund - results', 'info', $results);

  if ($this->is_refund_success($results)) {
   $this->restock_refunded_items($order);
   $order->add_order_note(__('Mobipaid full refund successfull.', 'mobipaid'));
   return;
  }

  $this->log('Full refund failed for order #' . $order->get_id(), 'warning', $results);
  $this->stop_full_refund($order, $this->get_api_error_message($results));
 }

 /**
  * Stop a change to Refunded and show the admin why.
  *
  * Redirects before WooCommerce saves the new status, so an order
  * never shows Refunded when no money moved.
  *
  * @param WC_Order $order  Order.
  * @param string   $reason Plain text reason.
  *
  * @return never Ends the request with a redirect to the order.
  */
 private function stop_full_refund(WC_Order $order, $reason)
 {
  WC_Admin_Meta_Boxes::add_error(__('Refund Failed', 'mobipaid') . ': ' . $reason);
  wp_safe_redirect($order->get_edit_order_url());
  exit; // @codeCoverageIgnore
 }

 /**
  * Get the message for a refund without a Mobipaid payment.
  *
  * Shown when the order was never paid through Mobipaid, or its
  * payment ID is missing.
  *
  * @return string Error message.
  */
 private function no_payment_message()
 {
  return __('No successful Mobipaid payment was found to refund for this order.', 'mobipaid');
 }

 /**
  * Add an order note when the customer paid more than the order total.
  *
  * Happens when the merchant added tax or a tip on Mobipaid; that extra
  * amount is not part of the WooCommerce refund and must be refunded separately.
  *
  * @param int|string $order_id    Order ID.
  * @param string     $status_from Previous order status; unused, any paid order can be refunded.
  * @param string     $status_to   Target order status.
  *
  * @return void
  */
 public function add_full_refund_notes($order_id, $status_from, $status_to)
 {
  if ('refunded' !== $status_to) {
   return;
  }

  $order = wc_get_order($order_id);
  if (! $order instanceof WC_Order || self::ID !== $order->get_payment_method()) {
   return;
  }

  $payment_id = (string) $order->get_meta('_mobipaid_payment_id', true);
  if (! Mobipaid_Security::is_valid_payment_id($payment_id)) {
   return;
  }

  $results = Mobipaid_API::get_payment($payment_id);
  $this->log('add_full_refund_notes - get_payment results', 'info', $results);

  $payment_amount = $results['body']['payment']['amount'] ?? null;
  if (200 === $results['response']['code'] && is_numeric($payment_amount) && (float) $payment_amount > (float) $order->get_total()) {
   $order->add_order_note(__('Mobipaid notes: You still have amount to be refunded, because Merchant use tax/tip when customer paid. Please contact the merchant to refund the tax/tip amount.', 'mobipaid'));
  }
 }

 /**
  * Put the stock of a fully refunded order back.
  *
  * Quantities already restocked by earlier partial refunds are skipped,
  * so stock is never increased twice for the same item.
  *
  * @param WC_Order $order Order object.
  *
  * @return void
  */
 public function restock_refunded_items($order)
 {
  $refunded_line_items = array();

  foreach ($order->get_items() as $item_id => $item) {
   $quantity = (int) $item->get_quantity() + (int) $order->get_qty_refunded_for_item($item_id);
   if ($quantity > 0) {
    $refunded_line_items[$item_id] = array('qty' => $quantity);
   }
  }

  if ($refunded_line_items) {
   wc_restock_refunded_items($order, $refunded_line_items);
  }
 }

 /**
  * Get the webhook token for an order.
  *
  * Returns the token that matches the order's token version,
  * so it is the same value the webhook will be checked against.
  *
  * @param int|string|WC_Order $order_id Order ID or WC_Order instance.
  * @param string              $currency Unused; kept for backward compatibility. The order currency is signed.
  *
  * @return string Webhook token, or an empty string when the order has no secret.
  */
 protected function generate_token($order_id, $currency = '')
 {
  $order = ($order_id instanceof WC_Order) ? $order_id : wc_get_order($order_id);
  if (! $order instanceof WC_Order) {
   return '';
  }

  $candidates = $this->expected_webhook_tokens($order);

  return $candidates ? $candidates[0] : '';
 }

 /**
  * Get the tokens a genuine webhook for this order may carry.
  *
  * Orders created by 1.1.4 or earlier keep their MD5 token until the customer
  * starts a new payment attempt, which issues a new HMAC-SHA256 token.
  *
  * @param WC_Order $order Order.
  *
  * @return string[] Expected tokens; empty when the order has no secret.
  */
 private function expected_webhook_tokens(WC_Order $order)
 {
  $transaction_id = (string) $order->get_meta('_mobipaid_transaction_id', true);
  $secret_key     = (string) $order->get_meta('_mobipaid_secret_key', true);

  if ('' === $transaction_id || '' === $secret_key) {
   return array();
  }

  $version = (int) $order->get_meta('_mobipaid_token_version', true);
  if ($version >= Mobipaid_Security::TOKEN_VERSION) {
   return array(Mobipaid_Security::webhook_token($order->get_id(), $order->get_currency(), $transaction_id, $secret_key));
  }

  return array(Mobipaid_Security::legacy_webhook_token($order->get_id(), $order->get_currency(), $transaction_id, $secret_key));
 }

 /**
  * Handle the payment result webhook sent by Mobipaid.
  *
  * Rate limited per IP and trusted only after the order token matches; amount and
  * currency must match the order, and a paid order is never changed again (replay safe).
  *
  * @param WP_REST_Request $request REST request; order_id and mp_token are validated by the route schema.
  *
  * @return WP_REST_Response Status 200, 400, 403, 413, 422, 429 or 500.
  */
 public function handle_webhook(WP_REST_Request $request)
 {
  $client_ip   = Mobipaid_Security::client_ip();
  $rate_bucket = 'webhook:' . $client_ip;

  if (Mobipaid_Security::is_rate_limited($rate_bucket, self::WEBHOOK_MAX_FAILURES)) {
   $this->log('Webhook rejected: too many failed attempts from ' . $client_ip, 'warning');
   return $this->webhook_response('Too Many Requests', 429);
  }

  if (strlen($request->get_body()) > self::WEBHOOK_MAX_BODY_BYTES) {
   $this->log('Webhook rejected: body larger than ' . self::WEBHOOK_MAX_BODY_BYTES . ' bytes', 'warning');
   return $this->webhook_response('Payload Too Large', 413);
  }

  $order_id = (int) $request->get_param('order_id');
  $token    = (string) $request->get_param('mp_token');
  $order    = wc_get_order($order_id);

  if (
   ! $order instanceof WC_Order
   || self::ID !== $order->get_payment_method()
   || ! Mobipaid_Security::verify_webhook_token($token, $this->expected_webhook_tokens($order))
  ) {
   Mobipaid_Security::record_failure($rate_bucket, self::WEBHOOK_FAILURE_WINDOW);
   $this->log('Webhook rejected for order #' . $order_id . ' from ' . $client_ip . ': unknown order, other payment method, or invalid token', 'warning');
   return $this->webhook_response('Forbidden', 403);
  }

  $payload = $this->parse_webhook_payload($request);
  if (null === $payload) {
   $this->log('Webhook rejected for order #' . $order_id . ': payload is not valid JSON', 'warning');
   return $this->webhook_response('Bad Request', 400);
  }

  $this->log('Webhook received for order #' . $order_id, 'info', $payload);
  $payment = $this->normalise_webhook_payload($payload);

  if (isset($payload['transaction_type'])) {
   return $this->handle_scheduled_payment($order, $payment, (string) $payload['transaction_type']);
  }

  return $this->handle_order_payment($order, $payment);
 }

 /**
  * Handle the webhook through the 1.1.4 method name.
  *
  * Kept so custom code that called this method keeps working;
  * it forwards to handle_webhook() and ignores anything but a REST request.
  *
  * @deprecated 1.1.5 Use handle_webhook().
  *
  * @param WP_REST_Request|null $request REST request object.
  *
  * @return WP_REST_Response|null Webhook response, or null without a REST request.
  */
 public function response_page($request = null)
 {
  return ($request instanceof WP_REST_Request) ? $this->handle_webhook($request) : null;
 }

 /**
  * Read the payment result from the webhook request.
  *
  * Mobipaid sends `{"response": "<JSON string>"}` as JSON or form data; a body
  * that is the result object itself is accepted too (JSON depth limited to 32).
  *
  * @param WP_REST_Request $request REST request.
  *
  * @return array|null Decoded payload, or null when it is not a JSON object.
  */
 private function parse_webhook_payload(WP_REST_Request $request)
 {
  $response = $request->get_param('response');
  if (null === $response) {
   $response = $request->get_body();
  }

  if (is_string($response)) {
   $response = json_decode($response, true, 32);
  }

  return is_array($response) ? $response : null;
 }

 /**
  * Pick the payment fields out of the webhook payload.
  *
  * Reads top-level fields first and the nested `response` object second;
  * non-scalar values are dropped, and status and currency are upper-cased.
  *
  * @param array $payload Decoded payload.
  *
  * @return array{status: string, payment_id: string, currency: string, amount: mixed, message: string} Normalised payment data.
  */
 private function normalise_webhook_payload(array $payload)
 {
  $nested = (isset($payload['response']) && is_array($payload['response'])) ? $payload['response'] : array();

  $status     = $payload['status'] ?? ($payload['result'] ?? '');
  $payment_id = $payload['payment_id'] ?? ($nested['id'] ?? '');
  $currency   = $payload['currency'] ?? ($nested['currency'] ?? '');
  $amount     = $payload['amount'] ?? ($nested['amount'] ?? null);

  return array(
   'status'     => is_scalar($status) ? strtoupper(trim((string) $status)) : '',
   'payment_id' => is_scalar($payment_id) ? trim((string) $payment_id) : '',
   'currency'   => is_scalar($currency) ? strtoupper(trim((string) $currency)) : '',
   'amount'     => is_scalar($amount) ? $amount : null,
   'message'    => Mobipaid_Security::plain_text($payload['message'] ?? ($payload['result_description'] ?? '')),
  );
 }

 /**
  * Apply a one-time payment result to its order.
  *
  * Currency and amount must match, and a paid or refunded order is never changed again.
  * The result is saved last and a failed update answers 500, so Mobipaid sends it again.
  *
  * @param WC_Order $order   Order, already authenticated by token.
  * @param array    $payment Normalised payment data.
  *
  * @return WP_REST_Response Status 200, 422 or 500.
  */
 private function handle_order_payment(WC_Order $order, array $payment)
 {
  $order_ref = 'order #' . $order->get_id();

  if (strtoupper($order->get_currency()) !== $payment['currency']) {
   $this->log('Webhook rejected for ' . $order_ref . ': currency does not match the order', 'warning');
   return $this->webhook_response('Unprocessable Entity', 422);
  }

  if (! Mobipaid_Security::amounts_match($payment['amount'], $order->get_total(), wc_get_price_decimals())) {
   $this->log('Webhook rejected for ' . $order_ref . ': amount does not match the order', 'warning');
   return $this->webhook_response('Unprocessable Entity', 422);
  }

  if ($this->is_payment_handled($order)) {
   $this->log('Webhook ignored for ' . $order_ref . ': order is already paid');
   return $this->webhook_response('OK', 200);
  }

  if ('ACK' !== $payment['status']) {
   if ($order->has_status(array('pending', 'on-hold', 'failed'))) {
    if (false === $order->update_status('failed', trim(__('Mobipaid payment failed.', 'mobipaid') . ' ' . $payment['message']))) {
     return $this->order_update_failed($order);
    }
    $order->update_meta_data('_mobipaid_payment_result', 'failed');
    $order->save();
   }

   $this->log('Webhook processed for ' . $order_ref . ': payment failed');
   return $this->webhook_response('OK', 200);
  }

  if (! Mobipaid_Security::is_valid_payment_id($payment['payment_id'])) {
   $this->log('Webhook rejected for ' . $order_ref . ': missing or malformed payment ID', 'warning');
   return $this->webhook_response('Unprocessable Entity', 422);
  }

  $order->set_transaction_id($payment['payment_id']);
  $order->update_meta_data('_mobipaid_payment_id', $payment['payment_id']);

  $updated = $order->update_status(
   $this->get_paid_order_status($order),
   /* translators: %s: Mobipaid payment ID. */
   sprintf(__('Mobipaid payment successful (payment ID: %s).', 'mobipaid'), $payment['payment_id'])
  );
  if (false === $updated) {
   return $this->order_update_failed($order);
  }

  // Saved last: if the order update fails, Mobipaid's retry must not find the payment as already handled.
  // The spelling is kept as written by earlier versions, for reports that read it.
  $order->update_meta_data('_mobipaid_payment_result', 'succes');
  $order->save();

  $this->log('Webhook processed for ' . $order_ref . ': payment successful');
  return $this->webhook_response('OK', 200);
 }

 /**
  * Tell whether the payment of an order was already handled.
  *
  * A repeated webhook must not reopen an order that was refunded,
  * cancelled or put on hold after it was paid.
  *
  * @param WC_Order $order Order.
  *
  * @return bool True when the order must not be changed again.
  */
 private function is_payment_handled(WC_Order $order)
 {
  return $order->is_paid()
   || $order->has_status('refunded')
   || 'succes' === $order->get_meta('_mobipaid_payment_result', true);
 }

 /**
  * Answer a webhook whose order could not be saved.
  *
  * Logs the failure and returns 500, the only status
  * that makes Mobipaid send the webhook again.
  *
  * @param WC_Order $order Order.
  *
  * @return WP_REST_Response Status 500.
  */
 private function order_update_failed(WC_Order $order)
 {
  $this->log('Webhook failed for order #' . $order->get_id() . ': the order could not be updated', 'error');

  return $this->webhook_response('Internal Server Error', 500);
 }

 /**
  * Create a renewal order for a scheduled subscription payment.
  *
  * Creates at most one renewal order per Mobipaid payment ID, and only when the
  * subscription is active and the amount and currency match.
  *
  * @param WC_Order $order            Parent order, already authenticated by token.
  * @param array    $payment          Normalised payment data.
  * @param string   $transaction_type Transaction type sent by Mobipaid.
  *
  * @return WP_REST_Response Status 200, 422 or 500.
  */
 private function handle_scheduled_payment(WC_Order $order, array $payment, $transaction_type)
 {
  $order_ref = 'order #' . $order->get_id();

  if ('scheduled' !== $transaction_type || 'ACK' !== $payment['status'] || ! function_exists('wcs_create_renewal_order')) {
   $this->log('Webhook ignored for ' . $order_ref . ': not a successful scheduled payment, or WooCommerce Subscriptions is inactive');
   return $this->webhook_response('OK', 200);
  }

  if (! Mobipaid_Security::is_valid_payment_id($payment['payment_id'])) {
   $this->log('Webhook rejected for ' . $order_ref . ': missing or malformed recurring payment ID', 'warning');
   return $this->webhook_response('Unprocessable Entity', 422);
  }

  // Idempotency: one renewal order per Mobipaid payment, however often the webhook is replayed.
  $existing = wc_get_orders(
   array(
    'transaction_id' => $payment['payment_id'],
    'limit'          => 1,
    'return'         => 'ids',
   )
  );

  if (! empty($existing)) {
   $this->log('Webhook ignored for ' . $order_ref . ': recurring payment already recorded');
   return $this->webhook_response('OK', 200);
  }

  $subscription = $this->get_order_subscription($order);
  if (! $subscription || ! $subscription->has_status('active')) {
   $this->log('Webhook ignored for ' . $order_ref . ': no active subscription');
   return $this->webhook_response('OK', 200);
  }

  if (
   strtoupper($subscription->get_currency()) !== $payment['currency']
   || ! Mobipaid_Security::amounts_match($payment['amount'], $subscription->get_total(), wc_get_price_decimals())
  ) {
   $this->log('Webhook rejected for ' . $order_ref . ': recurring amount or currency does not match the subscription', 'warning');
   return $this->webhook_response('Unprocessable Entity', 422);
  }

  $renewal_order = wcs_create_renewal_order($subscription);
  if (! $renewal_order instanceof WC_Order) {
   $this->log('Webhook failed for ' . $order_ref . ': renewal order could not be created', 'error', $renewal_order);
   return $this->webhook_response('Internal Server Error', 500);
  }

  $renewal_order->set_payment_method($this->id);
  $renewal_order->set_transaction_id($payment['payment_id']);
  $renewal_order->update_meta_data('_mobipaid_payment_id', $payment['payment_id']);
  $renewal_order->save();

  $renewal_order->add_order_note(
   /* translators: %s: Mobipaid recurring payment ID. */
   sprintf(__('Mobipaid recurring payment approved (payment ID: %s).', 'mobipaid'), $payment['payment_id'])
  );
  $renewal_order->payment_complete($payment['payment_id']);

  $this->log('Webhook processed for ' . $order_ref . ': renewal order #' . $renewal_order->get_id() . ' created');
  return $this->webhook_response('OK', 200);
 }

 /**
  * Build a webhook response.
  *
  * The body only holds a short status text, so a caller never
  * learns order details or why a token was refused.
  *
  * @param string $message Short status text.
  * @param int    $status  HTTP status code.
  *
  * @return WP_REST_Response JSON response with a `message` field.
  */
 private function webhook_response($message, $status)
 {
  return new WP_REST_Response(array('message' => $message), $status);
 }

 /**
  * Get the status for an order paid with Mobipaid.
  *
  * Processing when something must be shipped, completed for virtual products
  * and gift cards only; the filter may choose processing, completed or on-hold.
  *
  * @param WC_Order $order Order.
  *
  * @return string Order status without the wc- prefix.
  */
 private function get_paid_order_status(WC_Order $order)
 {
  $status = $this->is_product_contain_physical($order) ? 'processing' : 'completed';

  /**
   * Filter the status given to an order paid with Mobipaid.
   *
   * Return 'processing', 'completed' or 'on-hold'; any other value
   * is ignored and the default status is used.
   *
   * @since 1.1.5
   *
   * @param string   $status Default status, 'processing' or 'completed'.
   * @param WC_Order $order  Paid order.
   */
  $filtered = apply_filters('mobipaid_paid_order_status', $status, $order);

  return in_array($filtered, array('processing', 'completed', 'on-hold'), true) ? $filtered : $status;
 }

 /**
  * Tell whether a product is a gift card.
  *
  * Matches product types that contain both "gift" and "card",
  * which covers the common gift card extensions.
  *
  * @param WC_Product|false $product Product to check.
  *
  * @return bool True when the product is a gift card.
  */
 public function is_gift_card($product)
 {
  if (! $product || ! is_callable(array($product, 'get_type'))) {
   return false;
  }

  $type = (string) $product->get_type();

  return str_contains($type, 'gift') && str_contains($type, 'card');
 }

 /**
  * Tell whether an order contains anything that must be shipped.
  *
  * Virtual products, gift cards and items without a product (such as fees)
  * do not need shipping.
  *
  * @param WC_Order|false $order Order to inspect.
  *
  * @return bool True when at least one item must be shipped.
  */
 public function is_product_contain_physical($order)
 {
  if (! $order) {
   return false;
  }

  foreach ($order->get_items() as $order_item) {
   $product = is_callable(array($order_item, 'get_product')) ? $order_item->get_product() : false;

   if ($product && ! $product->is_virtual() && ! $this->is_gift_card($product)) {
    return true;
   }
  }

  return false;
 }

 /**
  * Tell whether an order belongs to a subscription.
  *
  * True for a parent order, a subscription or a renewal order;
  * always false when WooCommerce Subscriptions is not active.
  *
  * @param int|string $order_id Order ID.
  *
  * @return bool True when the order belongs to a subscription.
  */
 public function is_subscription($order_id)
 {
  if (! function_exists('wcs_order_contains_subscription')) {
   return false;
  }

  return wcs_order_contains_subscription($order_id)
   || (function_exists('wcs_is_subscription') && wcs_is_subscription($order_id))
   || (function_exists('wcs_order_contains_renewal') && wcs_order_contains_renewal($order_id));
 }

 /**
  * Find the subscription an order belongs to.
  *
  * Returns the order itself when it is a subscription, else its latest one;
  * callers run only when WooCommerce Subscriptions is active.
  *
  * @param WC_Order $order Order or subscription.
  *
  * @return WC_Subscription|null Subscription, or null when there is none.
  */
 private function get_order_subscription(WC_Order $order)
 {
  if (function_exists('wcs_is_subscription') && wcs_is_subscription($order)) {
   return $order;
  }

  $subscriptions = wcs_get_subscriptions_for_order($order, array('order_type' => 'any'));

  return $subscriptions ? end($subscriptions) : null;
 }

 /**
  * Show the subscription cancellation box on the admin order screen.
  *
  * Hooked to `woocommerce_admin_order_data_after_order_details`;
  * shown only to users who can edit shop orders.
  *
  * @param WC_Order $order Order.
  *
  * @return void
  */
 public function render_cancel_subscription_admin($order)
 {
  if ($order instanceof WC_Order && current_user_can('edit_shop_orders')) {
   $this->render_cancel_subscription($order, 'admin');
  }
 }

 /**
  * Show the subscription cancellation box on My Account > View order.
  *
  * The hook also runs on the thank-you page, so the box is rendered only on
  * the view-order endpoint and only for the customer who owns the order.
  *
  * @param WC_Order $order Order.
  *
  * @return void
  */
 public function render_cancel_subscription_account($order)
 {
  if (
   $order instanceof WC_Order
   && function_exists('is_wc_endpoint_url')
   && is_wc_endpoint_url('view-order')
   && current_user_can('view_order', $order->get_id())
  ) {
   $this->render_cancel_subscription($order, 'account');
  }
 }

 /**
  * Render the cancellation template for a Mobipaid subscription order.
  *
  * Shows a "cancelled" notice or a nonce-protected cancel button; themes can
  * override the template in yourtheme/mobipaid/cancel-recurring.php.
  *
  * @param WC_Order $order   Order.
  * @param string   $context 'admin' or 'account'.
  *
  * @return void
  */
 private function render_cancel_subscription($order, $context)
 {
  if (self::ID !== $order->get_payment_method() || ! $this->is_subscription($order->get_id())) {
   return;
  }

  $is_cancelled = $this->is_subscription_cancelled($order);
  if (! $is_cancelled && ! $this->is_cancellable_subscription($order)) {
   return;
  }

  wc_get_template(
   'cancel-recurring.php',
   array(
    'context'      => $context,
    'is_cancelled' => $is_cancelled,
    'cancel_url'   => $is_cancelled ? '' : $this->get_cancel_subscription_url($order, $context),
   ),
   'mobipaid/',
   dirname($this->plugin_directory) . '/templates/admin/order/'
  );
 }

 /**
  * Build the nonce-protected cancellation link.
  *
  * Points back to the admin order screen or the My Account view-order page,
  * with a nonce bound to this order to prevent CSRF.
  *
  * @param WC_Order $order   Order.
  * @param string   $context 'admin' or 'account'.
  *
  * @return string Raw URL; escape with esc_url() on output.
  */
 private function get_cancel_subscription_url(WC_Order $order, $context)
 {
  $base_url = ('admin' === $context) ? $order->get_edit_order_url() : $order->get_view_order_url();

  return add_query_arg(
   array(
    self::CANCEL_ACTION_ARG => self::CANCEL_ACTION,
    'order_id'              => $order->get_id(),
    'mobipaid_nonce'        => wp_create_nonce(self::CANCEL_NONCE_ACTION . $order->get_id()),
   ),
   $base_url
  );
 }

 /**
  * Handle a click on the cancellation link.
  *
  * Checks the nonce (CSRF) and the edit_shop_orders or view_order capability,
  * then cancels the subscription and redirects back to the order.
  *
  * @return void Ends the request with a redirect, or with wp_die() on a 403.
  */
 public function handle_cancel_subscription_request()
 {
  // phpcs:disable WordPress.Security.NonceVerification.Recommended -- The nonce is verified just below.
  $order_id = isset($_GET['order_id']) ? absint(wp_unslash($_GET['order_id'])) : 0;
  $nonce    = isset($_GET['mobipaid_nonce']) ? sanitize_text_field(wp_unslash($_GET['mobipaid_nonce'])) : '';
  // phpcs:enable

  if (! is_user_logged_in() || 0 === $order_id || ! wp_verify_nonce($nonce, self::CANCEL_NONCE_ACTION . $order_id)) {
   wp_die(esc_html__('This link has expired. Please go back and try again.', 'mobipaid'), '', array('response' => 403, 'back_link' => true));
  }

  $is_admin = is_admin();
  $order    = wc_get_order($order_id);
  $allowed  = $order instanceof WC_Order
   && ($is_admin ? current_user_can('edit_shop_orders') : current_user_can('view_order', $order_id));

  if (! $allowed) {
   wp_die(esc_html__('You are not allowed to cancel this subscription.', 'mobipaid'), '', array('response' => 403, 'back_link' => true));
  }

  $cancelled = $this->is_cancellable_subscription($order) && $this->cancel_subscription($order);

  if (! $cancelled) {
   $message = __('Subscription can not be Cancelled', 'mobipaid');
   if ($is_admin) {
    WC_Admin_Meta_Boxes::add_error($message);
   } else {
    wc_add_notice($message, 'error');
   }
  } elseif (! $is_admin) {
   wc_add_notice(__('Your Mobipaid subscription has been cancelled.', 'mobipaid'), 'success');
  }

  wp_safe_redirect($is_admin ? $order->get_edit_order_url() : $order->get_view_order_url());
  exit; // @codeCoverageIgnore
 }

 /**
  * Tell whether the Mobipaid subscription of an order can still be cancelled.
  *
  * The order must be paid with Mobipaid, be Processing, belong to
  * a subscription and not be cancelled already.
  *
  * @param WC_Order $order Order.
  *
  * @return bool True when the subscription can be cancelled.
  */
 private function is_cancellable_subscription(WC_Order $order)
 {
  return self::ID === $order->get_payment_method()
   && $order->has_status('processing')
   && ! $this->is_subscription_cancelled($order)
   && $this->is_subscription($order->get_id());
 }

 /**
  * Tell whether the Mobipaid subscription of an order was cancelled.
  *
  * Reads the _mobipaid_subscription_cancelled meta and, for orders from
  * 1.1.4 and earlier, the 'subscription-cancelled' created_via value.
  *
  * @param WC_Order $order Order.
  *
  * @return bool True when the subscription was cancelled.
  */
 private function is_subscription_cancelled(WC_Order $order)
 {
  return 'yes' === $order->get_meta('_mobipaid_subscription_cancelled', true)
   || 'subscription-cancelled' === $order->get_created_via();
 }

 /**
  * Cancel the subscription at Mobipaid and expire it in WooCommerce.
  *
  * The order is marked cancelled only after Mobipaid confirms with
  * status subscription_ended, so a failed call changes nothing.
  *
  * @param WC_Order $order Order.
  *
  * @return bool True when the subscription was cancelled.
  */
 private function cancel_subscription(WC_Order $order)
 {
  $results = Mobipaid_API::cancel_subscription((string) $order->get_transaction_id());
  $this->log('cancel_subscription - order #' . $order->get_id() . ' results', 'info', $results);

  if (200 !== $results['response']['code'] || 'subscription_ended' !== ($results['body']['status'] ?? '')) {
   return false;
  }

  $order->update_meta_data('_mobipaid_subscription_cancelled', 'yes');
  $order->save();
  $order->add_order_note(__('Mobipaid subscription cancelled.', 'mobipaid'));

  if (class_exists('WC_Subscriptions_Manager') && is_callable(array('WC_Subscriptions_Manager', 'expire_subscriptions_for_order'))) {
   WC_Subscriptions_Manager::expire_subscriptions_for_order($order);
  }

  return true;
 }

 /**
  * Tell whether a refund call succeeded.
  *
  * Mobipaid confirms a refund with HTTP 200 and status 'refund';
  * anything else is treated as a failure.
  *
  * @param array $results Normalised API response.
  *
  * @return bool True when the refund succeeded.
  */
 private function is_refund_success(array $results)
 {
  return 200 === $results['response']['code'] && 'refund' === ($results['body']['status'] ?? '');
 }

 /**
  * Get an API error message that is safe to show to an admin.
  *
  * The Mobipaid message is sanitized as plain text; a generic message
  * is used when the response has none.
  *
  * @param array $results Normalised API response.
  *
  * @return string Error message.
  */
 private function get_api_error_message(array $results)
 {
  $message = $this->api_message($results);

  return '' !== $message
   ? $message
   : __('Unknown error from Mobipaid. Please try again or contact Mobipaid support.', 'mobipaid');
 }
}
