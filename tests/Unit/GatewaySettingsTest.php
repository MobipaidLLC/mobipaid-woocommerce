<?php

/**
 * Gateway construction, settings validation, availability and logging.
 *
 * @package Mobipaid\Tests
 */

final class GatewaySettingsTest extends Mobipaid_TestCase
{
 protected function setUp(): void
 {
  self::load_woocommerce();
  parent::setUp();
  $_POST = array();
 }

 protected function tearDown(): void
 {
  $_POST = array();
  parent::tearDown();
 }

 /**
  * Post the settings form the way WooCommerce names its fields.
  *
  * @param array $fields Field values over valid sandbox defaults; null leaves a field out (unticked checkbox).
  */
 private function post_settings(array $fields = array()): void
 {
  $fields = array_merge(
   array(
    'enabled'    => '1',
    'sandbox'    => '1',
    'title'      => 'Mobipaid',
    'description' => 'Pay with Mobipaid',
    'access_key' => self::TEST_KEY,
   ),
   $fields
  );
  foreach ($fields as $key => $value) {
   if (null !== $value) {
    $_POST['woocommerce_mobipaid_' . $key] = $value;
   }
  }
 }

 /** Queue a GET /pos response for a POS link that accepts the given currencies. */
 private function queue_pos_link(array $pos_link = array('currency' => array('ZAR'))): void
 {
  $this->queue_http(200, array('result' => 'success') + $pos_link);
 }

 private function saved_settings(): ?array
 {
  return Mobipaid_Test_State::$options['woocommerce_mobipaid_settings'] ?? null;
 }

 public function test_constructor_reads_settings_and_configures_api(): void
 {
  $this->set_settings(array('sandbox' => 'no', 'access_key' => self::LIVE_KEY, 'enable_logging' => 'yes', 'title' => 'Pay'));

  $gateway = new Mobipaid();

  $this->assertSame('mobipaid', $gateway->id);
  $this->assertSame('Pay', $gateway->title);
  $this->assertSame('Pay with Mobipaid', $gateway->description);
  $this->assertSame('DB', $gateway->payment_type);
  $this->assertTrue($gateway->enable_logging);
  $this->assertFalse($gateway->is_test_mode);
  $this->assertSame(array('products', 'subscriptions', 'subscription_cancellation', 'refunds'), $gateway->supports);
  $this->assertStringEndsWith('assets/img/mp-logo.png', $gateway->icon);
  $this->assertSame(self::LIVE_KEY, Mobipaid_API::$access_key);
  $this->assertSame('https://live.mobipaid.io/v2', Mobipaid_API::get_api_url());

  $callbacks = Mobipaid_Test_State::callbacks('woocommerce_update_options_payment_gateways_mobipaid');
  $this->assertCount(1, $callbacks, 'Settings are validated and saved by one callback.');
  $this->assertSame(array($gateway, 'process_admin_options'), $callbacks[0][0]);
 }

 public function test_form_fields_hide_the_access_key_from_autofill(): void
 {
  $gateway = new Mobipaid();

  $this->assertSame(array('enabled', 'sandbox', 'title', 'description', 'access_key', 'enable_logging'), array_keys($gateway->form_fields));
  $this->assertSame('password', $gateway->form_fields['access_key']['type']);
  $this->assertSame('off', $gateway->form_fields['access_key']['custom_attributes']['autocomplete']);
 }

 public function test_validate_access_key_field_trims_and_accepts_valid_or_empty_keys(): void
 {
  $gateway = new Mobipaid();

  $this->assertSame(self::LIVE_KEY, $gateway->validate_access_key_field('access_key', '  ' . self::LIVE_KEY . "\n"));
  $this->assertSame('', $gateway->validate_access_key_field('access_key', ''));
  $this->assertSame('', $gateway->validate_access_key_field('access_key', null));
 }

 public function test_validate_access_key_field_rejects_header_injection(): void
 {
  $this->expectException(Exception::class);
  $this->expectExceptionMessage('The access key is not valid.');

  (new Mobipaid())->validate_access_key_field('access_key', "mp_live_abc\r\nX-Evil: 1");
 }

 public function test_process_admin_options_saves_valid_settings(): void
 {
  $this->set_settings(array('access_key' => 'mp_test_oldkey12345'));
  $this->post_settings(array('enable_logging' => null));
  $this->queue_pos_link();
  $gateway = new Mobipaid();

  $this->assertTrue($gateway->process_admin_options());

  $this->assertSame(array(), Mobipaid_Test_WC::$settings_errors);
  $this->assertSame(self::TEST_KEY, $this->saved_settings()['access_key']);
  $this->assertSame('yes', $this->saved_settings()['sandbox']);
  $this->assertSame('no', $this->saved_settings()['enable_logging']);
  $this->assertSame(self::TEST_KEY, $gateway->access_key);
  $this->assertSame(self::TEST_KEY, Mobipaid_API::$access_key);
 }

 public function test_process_admin_options_keeps_saved_settings_when_api_rejects_key(): void
 {
  $this->set_settings(array('access_key' => 'mp_test_oldkey12345', 'title' => 'Old title'));
  $saved = $this->saved_settings();
  $this->post_settings(array('access_key' => 'mp_test_wrongkey1234', 'title' => 'New title'));
  $this->queue_http(401, array('message' => 'Access key not found'));
  $gateway = new Mobipaid();

  $this->assertFalse($gateway->process_admin_options());

  $this->assertSame(array('Settings not saved: Access key not found'), Mobipaid_Test_WC::$settings_errors);
  $this->assertSame($saved, $this->saved_settings(), 'No setting is saved when the key is rejected.');
  $this->assertSame('mp_test_oldkey12345', $gateway->access_key);
  $this->assertSame('mp_test_oldkey12345', Mobipaid_API::$access_key, 'The API goes back to the saved key.');
 }

 public function test_process_admin_options_rejects_malformed_key_without_calling_api(): void
 {
  $this->set_settings();
  $saved = $this->saved_settings();
  $this->post_settings(array('access_key' => "mp_test_abc\r\nX-Evil: 1"));

  $this->assertFalse((new Mobipaid())->process_admin_options());

  $this->assertStringContainsString('The access key is not valid.', Mobipaid_Test_WC::$settings_errors[0]);
  $this->assertSame($saved, $this->saved_settings());
  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);
 }

 public function test_process_admin_options_does_not_save_without_saved_settings_on_error(): void
 {
  $this->post_settings(array('access_key' => ''));

  $this->assertFalse((new Mobipaid())->process_admin_options());

  $this->assertSame(array('Please enter an access key!'), Mobipaid_Test_WC::$settings_errors);
  $this->assertNull($this->saved_settings());
  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);
 }

 public function test_process_admin_options_saves_disabled_gateway_without_key(): void
 {
  $this->post_settings(array('enabled' => null, 'access_key' => ''));

  $this->assertTrue((new Mobipaid())->process_admin_options());

  $this->assertSame(array(), Mobipaid_Test_WC::$settings_errors);
  $this->assertSame('no', $this->saved_settings()['enabled']);
  $this->assertSame('', $this->saved_settings()['access_key']);
  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);
 }

 public function test_process_admin_options_skips_title_fields(): void
 {
  $this->post_settings();
  $this->queue_pos_link();
  $gateway = new Mobipaid();
  $gateway->form_fields['section'] = array('title' => 'Section', 'type' => 'title');

  $this->assertTrue($gateway->process_admin_options());

  $this->assertArrayNotHasKey('section', $this->saved_settings());
 }

 public function test_check_settings_rejects_live_key_in_sandbox(): void
 {
  $errors = (new Mobipaid())->check_settings(array('enabled' => 'yes', 'sandbox' => 'yes', 'access_key' => self::LIVE_KEY));

  $this->assertStringContainsString('Sandbox is enabled, but the access key is a production key', $errors[0]);
  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);
 }

 public function test_check_settings_rejects_test_key_in_production(): void
 {
  $errors = (new Mobipaid())->check_settings(array('enabled' => 'yes', 'sandbox' => 'no', 'access_key' => self::TEST_KEY));

  $this->assertStringContainsString('Sandbox is disabled, but the access key is a development key', $errors[0]);
  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);
 }

 public function test_check_settings_accepts_unprefixed_keys_the_api_accepts(): void
 {
  $this->queue_pos_link();

  $errors = (new Mobipaid())->check_settings(array('enabled' => 'yes', 'sandbox' => 'yes', 'access_key' => 'legacykey123'));

  $this->assertSame(array(), $errors);
  $this->assertSame('legacykey123', Mobipaid_API::$access_key);
 }

 public function test_validate_pos_link_stops_when_pos_link_exists(): void
 {
  $this->queue_pos_link();

  $this->assertNull((new Mobipaid())->validate_pos_link(self::TEST_KEY, true));

  $this->assertCount(1, Mobipaid_Test_State::$http_calls);
 }

 public function test_validate_pos_link_creates_default_pos_link_when_missing(): void
 {
  $this->queue_http(404);
  $this->queue_http(200);

  $this->assertNull((new Mobipaid())->validate_pos_link(self::TEST_KEY, true));

  $this->assertSame('POST', Mobipaid_Test_State::$http_calls[1]['args']['method']);
  $this->assertSame(array('ZAR'), json_decode(Mobipaid_Test_State::$http_calls[1]['args']['body'], true)['currency']);
 }

 public function test_validate_pos_link_stops_when_the_api_refuses_the_key(): void
 {
  $this->queue_http(403, array('message' => 'Your account has been suspended'));

  $this->assertSame('Settings not saved: Your account has been suspended', (new Mobipaid())->validate_pos_link(self::TEST_KEY, true));
  $this->assertCount(1, Mobipaid_Test_State::$http_calls, 'No POS link is created for a refused key.');
 }

 public function test_validate_pos_link_adds_missing_store_currency_and_keeps_pos_settings(): void
 {
  Mobipaid_Test_State::$currency = 'eur';
  $this->queue_pos_link(array(
   'currency'          => array('ZAR,NAD'),
   'payment_methods'   => array('APPLE_PAY', 'GOOGLE_PAY'),
   'tip_enabled'       => false,
   'ref_number_prefix' => null,
   'ref_number_suffix' => 133,
   'response_url'      => 'https://shop.example/response',
   'db_transaction_id' => '800398PO',
  ));
  $this->queue_http(200);

  $this->assertNull((new Mobipaid())->validate_pos_link(self::TEST_KEY, true));

  $put = Mobipaid_Test_State::$http_calls[1];
  $this->assertSame('PUT', $put['args']['method']);
  $this->assertSame('https://test.mobipaid.io/v2/pos', $put['url']);
  $this->assertSame(
   array(
    'response_url'      => 'https://shop.example/response',
    'payment_methods'   => array('APPLE_PAY', 'GOOGLE_PAY'),
    'tip_enabled'       => false,
    'ref_number_suffix' => 133,
    'currency'          => array('ZAR', 'NAD', 'EUR'),
   ),
   json_decode($put['args']['body'], true)
  );
 }

 public function test_validate_pos_link_reports_currency_the_api_refuses_to_add(): void
 {
  Mobipaid_Test_State::$currency = 'USD';
  $this->queue_pos_link();
  $this->queue_http(422, array('error_message' => 'merchant does not have access to the specified currency: USD'));

  $this->assertSame(
   'Settings not saved: Mobipaid could not add USD to your POS link: merchant does not have access to the specified currency: USD',
   (new Mobipaid())->validate_pos_link(self::TEST_KEY, true)
  );
 }

 public function test_validate_pos_link_leaves_pos_link_with_custom_fields_alone(): void
 {
  Mobipaid_Test_State::$currency = 'USD';
  $this->queue_pos_link(array('currency' => array('ZAR'), 'additional_info_text' => array('note' => 'Note')));

  $error = (new Mobipaid())->validate_pos_link(self::TEST_KEY, true);

  $this->assertStringContainsString('does not accept USD', (string) $error);
  $this->assertCount(1, Mobipaid_Test_State::$http_calls, 'The POS link is not updated.');
 }

 public function test_validate_pos_link_rejects_invalid_store_currency_without_calling_api(): void
 {
  Mobipaid_Test_State::$currency = 'RAND';

  $this->assertStringContainsString('not a valid ISO 4217 code', (string) (new Mobipaid())->validate_pos_link(self::TEST_KEY, true));
  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);
 }

 public function test_store_currencies_can_be_extended_by_filter(): void
 {
  Mobipaid_Test_State::$filter_returns['mobipaid_pos_currencies'] = static fn(array $codes) => array_merge($codes, array('usd', 'ZAR'));

  $this->assertSame(array('ZAR', 'USD'), (new Mobipaid())->get_store_currencies());
 }

 public function test_validate_pos_link_reports_sanitized_api_error(): void
 {
  $this->queue_http(404);
  $this->queue_http(401, array('message' => '<b>Invalid</b> key'));

  $this->assertSame('Settings not saved: Invalid key', (new Mobipaid())->validate_pos_link(self::TEST_KEY, true));
 }

 public function test_validate_pos_link_reports_generic_error_without_api_message(): void
 {
  $this->queue_http(404);
  $this->queue_http(500, array('message' => array('not', 'a', 'string')));

  $this->assertSame('Settings not saved: the access key could not be checked with Mobipaid. Please try again later or contact Mobipaid support.', (new Mobipaid())->validate_pos_link(self::TEST_KEY, true));
 }

 public function test_validate_pos_link_never_logs_the_full_access_key(): void
 {
  $this->set_settings(array('enable_logging' => 'yes'));
  $this->queue_pos_link();

  (new Mobipaid())->validate_pos_link(self::LIVE_KEY, false);

  $this->assertStringNotContainsString(self::LIVE_KEY, Mobipaid_Test_WC::log_text());
  $this->assertStringContainsString('test mode no', Mobipaid_Test_WC::log_text());
 }

 public function test_is_available_needs_enabled_gateway_and_valid_key(): void
 {
  $this->set_settings();
  $this->assertTrue((new Mobipaid())->is_available());

  $this->set_settings(array('access_key' => ''));
  $this->assertFalse((new Mobipaid())->is_available());

  $this->set_settings(array('enabled' => 'no'));
  $this->assertFalse((new Mobipaid())->is_available());
 }

 public function test_get_order_prop_maps_order_total_and_returns_null_for_unknown_props(): void
 {
  $order = new WC_Order(7, '12.00');

  $this->assertSame('12.00', Mobipaid::get_order_prop($order, 'order_total'));
  $this->assertSame('USD', Mobipaid::get_order_prop($order, 'currency'));
  $this->assertNull(Mobipaid::get_order_prop($order, 'does_not_exist'));
 }

 public function test_log_skips_info_when_logging_is_disabled_but_always_writes_warnings(): void
 {
  $gateway = new Mobipaid();

  $gateway->log('info message');
  $gateway->log('security warning', 'warning');

  $this->assertCount(1, Mobipaid_Test_WC::$logs);
  $this->assertSame(array('warning', 'security warning', array('source' => 'mobipaid')), Mobipaid_Test_WC::$logs[0]);
 }

 public function test_log_redacts_message_and_context_and_reuses_logger(): void
 {
  $this->set_settings(array('enable_logging' => 'yes'));
  $gateway = new Mobipaid();

  $gateway->log('key mp_live_SECRET', 'info', array('token' => 'abc', 'amount' => 5));
  $gateway->log('second');

  $this->assertSame('key mp_live_[REDACTED]: {"token":"[REDACTED]","amount":5}', Mobipaid_Test_WC::$logs[0][1]);
  $this->assertSame(1, Mobipaid_Test_WC::$logger_instances);
 }

 public function test_saved_access_key_is_never_sent_to_the_browser(): void
 {
  $this->set_settings();
  $gateway = new Mobipaid();
  $html    = $gateway->generate_password_html('access_key', $gateway->form_fields['access_key']);

  $this->assertStringNotContainsString(self::TEST_KEY, $html);
  $this->assertStringContainsString('Saved. Leave blank to keep the current key.', $html);
  $this->assertSame(self::TEST_KEY, $gateway->get_option('access_key'), 'The setting itself is not changed.');
 }

 public function test_password_field_has_no_placeholder_before_a_key_is_saved(): void
 {
  $gateway = new Mobipaid();

  $this->assertStringNotContainsString('Saved.', $gateway->generate_password_html('access_key', $gateway->form_fields['access_key']));
 }

 public function test_empty_access_key_field_keeps_the_saved_key(): void
 {
  $this->set_settings();
  $this->post_settings(array('access_key' => '', 'title' => 'New title'));
  $this->queue_pos_link();

  $this->assertTrue((new Mobipaid())->process_admin_options());

  $this->assertSame(self::TEST_KEY, $this->saved_settings()['access_key']);
  $this->assertSame('New title', $this->saved_settings()['title']);
 }

 public function test_network_error_says_the_key_could_not_be_checked(): void
 {
  // Nothing queued: every request fails with a WP_Error.
  $error = (new Mobipaid())->validate_pos_link(self::TEST_KEY, true);

  $this->assertStringContainsString('the access key could not be checked', (string) $error);
  $this->assertStringNotContainsString('No response queued', (string) $error);
 }

 public function test_refused_currency_without_api_message_names_the_currency(): void
 {
  Mobipaid_Test_State::$currency = 'USD';
  $this->queue_pos_link();
  $this->queue_http(500);

  $this->assertStringContainsString('POS link does not accept USD', (string) (new Mobipaid())->validate_pos_link(self::TEST_KEY, true));
 }
}
