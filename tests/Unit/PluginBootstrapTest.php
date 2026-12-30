<?php

/**
 * The main plugin file: header constants, lifecycle, hook wiring, REST
 * route, and the thin wrappers that hand work to the gateway.
 *
 * @package Mobipaid\Tests
 */

use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

final class PluginBootstrapTest extends Mobipaid_TestCase
{
 protected function setUp(): void
 {
  self::load_blocks();
  parent::setUp();
  $this->set_settings();
 }

 /** Callables registered for a hook. */
 private function hooked(string $hook): array
 {
  return array_map(static fn(array $entry) => $entry[0], Mobipaid_Test_State::callbacks($hook));
 }

 public function test_constants_and_header_versions_match(): void
 {
  $header = (string) file_get_contents(MOBIPAID_PLUGIN_DIR . '/mobipaid.php');
  $readme = (string) file_get_contents(MOBIPAID_PLUGIN_DIR . '/readme.txt');

  $this->assertMatchesRegularExpression('/\* Version:\s+' . preg_quote(MOBIPAID_PLUGIN_VERSION, '/') . '\b/', $header);
  $this->assertMatchesRegularExpression('/Stable tag: ' . preg_quote(MOBIPAID_PLUGIN_VERSION, '/') . '\b/', $readme);
  $this->assertMatchesRegularExpression('/\* Tested up to:\s+7\.2\b/', $header);
  $this->assertMatchesRegularExpression('/Tested up to: 7\.2\b/', $readme);
  $this->assertMatchesRegularExpression('/\* WC tested up to:\s+11\.4\.2\b/', $header);
  $this->assertStringContainsString('Requires Plugins:     woocommerce', $header);
  $this->assertSame('woocommerce_mobipaid_api', MOBIPAID_REST_NAMESPACE);
  $this->assertSame('response_url', MOBIPAID_REST_ROUTE);
  $this->assertSame(realpath(MOBIPAID_PLUGIN_DIR . '/mobipaid.php'), realpath(MOBIPAID_PLUGIN_FILE));
 }

 public function test_file_load_registers_only_lightweight_hooks(): void
 {
  $this->assertSame(array('mobipaid_init'), $this->hooked('plugins_loaded'));
  $this->assertSame(0, Mobipaid_Test_State::callbacks('plugins_loaded')[0][1]);
  $this->assertSame(array('mobipaid_load_textdomain'), $this->hooked('init'));
  $this->assertSame(array('mobipaid_register_rest_routes'), $this->hooked('rest_api_init'));
  $this->assertSame(array('mobipaid_gateway_block_support'), $this->hooked('woocommerce_blocks_loaded'));
  $this->assertSame(array('mobipaid_plugin_links'), $this->hooked('plugin_action_links_mobipaid/mobipaid.php'));
  $this->assertSame('mobipaid_activate_plugin', Mobipaid_Test_State::$lifecycle['activation']);
  $this->assertSame('mobipaid_uninstall_plugin', Mobipaid_Test_State::$lifecycle['uninstall']);
 }

 public function test_declares_hpos_and_checkout_blocks_compatibility(): void
 {
  $declare = $this->hooked('before_woocommerce_init')[0];
  $declare();

  $this->assertSame(array('custom_order_tables' => true, 'cart_checkout_blocks' => true), FeaturesUtil::$declared);
 }

 public function test_activation_and_uninstall_manage_options(): void
 {
  mobipaid_activate_plugin();
  $this->assertSame(MOBIPAID_PLUGIN_VERSION, get_option('mobipaid_plugin_version'));

  mobipaid_uninstall_plugin();
  $this->assertFalse(get_option('mobipaid_plugin_version'));
  $this->assertFalse(get_option('woocommerce_mobipaid_settings'));
 }

 public function test_init_registers_gateway_and_order_hooks(): void
 {
  mobipaid_init();

  $this->assertSame(array('mobipaid_add_gateway'), $this->hooked('woocommerce_payment_gateways'));
  $this->assertSame(array('mobipaid_process_full_refund'), $this->hooked('woocommerce_order_edit_status'));
  $this->assertSame(array('mobipaid_add_full_refund_notes'), $this->hooked('woocommerce_order_status_changed'));
  $this->assertSame(array('mobipaid_render_cancel_subscription_admin'), $this->hooked('woocommerce_admin_order_data_after_order_details'));
  $this->assertSame(array('mobipaid_render_cancel_subscription_account'), $this->hooked('woocommerce_order_details_after_order_table'));
  $this->assertSame(array('mobipaid_maybe_cancel_subscription'), $this->hooked('wp_loaded'));
  $this->assertSame(array(array('Mobipaid_API', 'enforce_tls')), $this->hooked('http_api_curl'));
 }

 public function test_textdomain_is_loaded_from_bundled_languages_folder(): void
 {
  mobipaid_load_textdomain();

  $this->assertSame(array(array('mobipaid', 'mobipaid/languages')), Mobipaid_Test_State::$textdomains);
 }

 public function test_add_gateway_and_settings_link(): void
 {
  $this->assertSame(array('Other', 'Mobipaid'), mobipaid_add_gateway(array('Other')));

  $links = mobipaid_plugin_links(array('deactivate' => '<a>Deactivate</a>'));
  $this->assertSame(
   '<a href="https://shop.test/wp-admin/admin.php?page=wc-settings&amp;tab=checkout&amp;section=mobipaid">Settings</a>',
   $links[0]
  );
  $this->assertSame('<a>Deactivate</a>', $links['deactivate']);
 }

 public function test_get_gateway_prefers_the_registered_instance(): void
 {
  $registered                     = new Mobipaid();
  Mobipaid_Test_WC::$gateways = array('mobipaid' => $registered);
  $this->assertSame($registered, mobipaid_get_gateway());

  Mobipaid_Test_WC::$gateways = array('mobipaid' => new stdClass());
  $this->assertInstanceOf(Mobipaid::class, mobipaid_get_gateway());

  Mobipaid_Test_WC::$has_gateways = false;
  $this->assertInstanceOf(Mobipaid::class, mobipaid_get_gateway());
 }

 public function test_full_refund_wrapper_delegates_to_gateway(): void
 {
  Mobipaid_Test_State::$caps = array('edit_shop_orders');
  $order                     = Mobipaid_Test_WC::add_order(new WC_Order(42));
  $order->status             = 'processing';
  $order->update_meta_data('_mobipaid_payment_id', 'PAY1');
  $this->queue_http(200, array('status' => 'refund'));

  mobipaid_process_full_refund(42, 'refunded');

  $this->assertSame('https://test.mobipaid.io/v2/refunds/PAY1', Mobipaid_Test_State::$http_calls[0]['url']);
 }

 public function test_refund_notes_wrapper_only_loads_gateway_for_refunds(): void
 {
  $order = Mobipaid_Test_WC::add_order(new WC_Order(42));
  $order->update_meta_data('_mobipaid_payment_id', 'PAY1');
  $this->queue_http(200, array('payment' => array('amount' => '99')));

  mobipaid_add_full_refund_notes(42, 'processing', 'completed');
  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);

  mobipaid_add_full_refund_notes(42, 'processing', 'refunded');
  $this->assertCount(1, Mobipaid_Test_State::$http_calls);
 }

 public function test_render_wrappers_skip_other_gateways_and_render_mobipaid(): void
 {
  self::load_subscriptions();
  Mobipaid_Test_WCS::reset();
  Mobipaid_Test_State::$caps            = array('edit_shop_orders');
  Mobipaid_Test_State::$view_order_ids = array(42);
  Mobipaid_Test_WC::$endpoint           = 'view-order';
  Mobipaid_Test_WCS::$contains          = array(42, 43);

  $mobipaid         = Mobipaid_Test_WC::add_order(new WC_Order(42));
  $mobipaid->status = 'processing';
  $other            = Mobipaid_Test_WC::add_order(new WC_Order(43));
  $other->status    = 'processing';
  $other->payment_method = 'bacs';

  $this->assertStringContainsString('Stop Mobipaid subscription', $this->capture(fn() => mobipaid_render_cancel_subscription_admin($mobipaid)));
  $this->assertStringContainsString('Stop Mobipaid subscription', $this->capture(fn() => mobipaid_render_cancel_subscription_account($mobipaid)));
  $this->assertSame('', $this->capture(fn() => mobipaid_render_cancel_subscription_admin($other)));
  $this->assertSame('', $this->capture(fn() => mobipaid_render_cancel_subscription_account($other)));
  $this->assertSame('', $this->capture(fn() => mobipaid_render_cancel_subscription_admin('not an order')));
 }

 public function test_cancel_router_ignores_other_requests_and_hands_cancel_to_gateway(): void
 {
  mobipaid_maybe_cancel_subscription();
  $_GET = array('mobipaid_action' => 'something_else');
  mobipaid_maybe_cancel_subscription();

  $_GET = array('mobipaid_action' => 'cancel_subscription', 'order_id' => '1', 'mobipaid_nonce' => 'bad');
  $this->expectException(Mobipaid_Test_Die::class);
  mobipaid_maybe_cancel_subscription();
 }

 public function test_rest_route_schema_validates_order_id_and_token(): void
 {
  mobipaid_register_rest_routes();
  $route = Mobipaid_Test_State::$rest_routes['woocommerce_mobipaid_api/response_url'];

  $this->assertSame('POST', $route['methods']);
  $this->assertSame('mobipaid_handle_response_url', $route['callback']);
  $this->assertSame('__return_true', $route['permission_callback']);
  $this->assertTrue($route['args']['order_id']['required']);
  $this->assertSame('integer', $route['args']['order_id']['type']);
  $this->assertSame(1, $route['args']['order_id']['minimum']);
  $this->assertSame('absint', $route['args']['order_id']['sanitize_callback']);
  $this->assertTrue($route['args']['mp_token']['required']);

  $pattern = '#' . $route['args']['mp_token']['pattern'] . '#';
  $this->assertSame(1, preg_match($pattern, str_repeat('a', 32)));
  $this->assertSame(1, preg_match($pattern, str_repeat('b', 64)));
  $this->assertSame(0, preg_match($pattern, str_repeat('a', 40)));
  $this->assertSame(0, preg_match($pattern, "' OR 1=1"));
  $this->assertTrue(__return_true());
 }

 public function test_rest_callback_hands_request_to_gateway(): void
 {
  $response = mobipaid_handle_response_url(new WP_REST_Request(array('order_id' => 1, 'mp_token' => str_repeat('a', 64)), '{}'));

  $this->assertSame(403, $response->get_status());
 }

 public function test_block_support_registers_payment_method_type(): void
 {
  mobipaid_gateway_block_support();
  $register = $this->hooked('woocommerce_blocks_payment_method_type_registration')[0];
  $registry = new PaymentMethodRegistry();

  $register($registry);

  $this->assertCount(1, $registry->registered);
  $this->assertInstanceOf(Mobipaid_Blocks_Support::class, $registry->registered[0]);
 }
}
