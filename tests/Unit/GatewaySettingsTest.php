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
  $this->assertSame(array($gateway, 'process_admin_options'), $callbacks[0][0]);
  $this->assertSame(array($gateway, 'validate_admin_options'), $callbacks[1][0]);
  $this->assertSame(20, $callbacks[1][1], 'Validation must run after the settings are saved.');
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

 public function test_validate_admin_options_requires_an_access_key(): void
 {
  $this->set_settings(array('access_key' => ''));

  (new Mobipaid())->validate_admin_options();

  $this->assertSame(array('Please enter an access key!'), Mobipaid_Test_WC::$settings_errors);
  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);
 }

 public function test_validate_admin_options_warns_when_live_key_is_used_in_sandbox(): void
 {
  $this->set_settings(array('access_key' => self::LIVE_KEY, 'sandbox' => 'yes'));
  $this->queue_http(200);

  (new Mobipaid())->validate_admin_options();

  $this->assertStringContainsString('Sandbox is enabled, but the access key is a production key', Mobipaid_Test_WC::$settings_errors[0]);
 }

 public function test_validate_admin_options_warns_when_test_key_is_used_in_production(): void
 {
  $this->set_settings(array('access_key' => self::TEST_KEY, 'sandbox' => 'no'));
  $this->queue_http(200);

  (new Mobipaid())->validate_admin_options();

  $this->assertStringContainsString('Sandbox is disabled, but the access key is a development key', Mobipaid_Test_WC::$settings_errors[0]);
 }

 public function test_validate_admin_options_accepts_matching_or_unprefixed_keys(): void
 {
  $this->set_settings(array('access_key' => 'legacykey123'));
  $this->queue_http(200);

  (new Mobipaid())->validate_admin_options();

  $this->assertSame(array(), Mobipaid_Test_WC::$settings_errors);
  $this->assertSame('legacykey123', Mobipaid_API::$access_key);
 }

 public function test_validate_pos_link_stops_when_pos_link_exists(): void
 {
  $this->queue_http(200);

  (new Mobipaid())->validate_pos_link(self::TEST_KEY, true);

  $this->assertCount(1, Mobipaid_Test_State::$http_calls);
  $this->assertSame(array(), Mobipaid_Test_WC::$settings_errors);
 }

 public function test_validate_pos_link_creates_default_pos_link_when_missing(): void
 {
  $this->queue_http(404);
  $this->queue_http(200);

  (new Mobipaid())->validate_pos_link(self::TEST_KEY, true);

  $this->assertSame('POST', Mobipaid_Test_State::$http_calls[1]['args']['method']);
  $this->assertSame(array(), Mobipaid_Test_WC::$settings_errors);
 }

 public function test_validate_pos_link_reports_sanitized_api_error(): void
 {
  $this->queue_http(404);
  $this->queue_http(401, array('message' => '<b>Invalid</b> key'));

  (new Mobipaid())->validate_pos_link(self::TEST_KEY, true);

  $this->assertSame(array('Failed when saving changes: Invalid key'), Mobipaid_Test_WC::$settings_errors);
 }

 public function test_validate_pos_link_reports_generic_error_without_api_message(): void
 {
  $this->queue_http(404);
  $this->queue_http(500, array('message' => array('not', 'a', 'string')));

  (new Mobipaid())->validate_pos_link(self::TEST_KEY, true);

  $this->assertSame(array('Failed when saving changes. Please contact admin or developer.'), Mobipaid_Test_WC::$settings_errors);
 }

 public function test_validate_pos_link_never_logs_the_full_access_key(): void
 {
  $this->set_settings(array('enable_logging' => 'yes'));
  $this->queue_http(200);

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
}
