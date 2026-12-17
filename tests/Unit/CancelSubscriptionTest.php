<?php

/**
 * Subscription cancellation: rendering, CSRF and authorization checks,
 * and the cancellation itself.
 *
 * @package Mobipaid\Tests
 */

final class CancelSubscriptionTest extends Mobipaid_TestCase
{
 private Mobipaid $gateway;

 protected function setUp(): void
 {
  self::load_subscriptions();
  parent::setUp();
  $this->set_settings();
  $this->gateway = new Mobipaid();
 }

 private function subscription_order(int $id = 42, string $status = 'processing'): WC_Order
 {
  $order                 = Mobipaid_Test_WC::add_order(new WC_Order($id));
  $order->status         = $status;
  $order->transaction_id = 'PAY123';
  Mobipaid_Test_WCS::$contains[] = $id;

  return $order;
 }

 private function render_admin(WC_Order $order): string
 {
  return $this->capture(fn() => $this->gateway->render_cancel_subscription_admin($order));
 }

 private function render_account(WC_Order $order): string
 {
  return $this->capture(fn() => $this->gateway->render_cancel_subscription_account($order));
 }

 /** Turn the rendered link into the request a click would send. */
 private function click(string $html): void
 {
  $this->assertSame(1, preg_match('/href="([^"]+)"/', $html, $match), 'The box contains a link.');
  $query = (string) parse_url(html_entity_decode($match[1]), PHP_URL_QUERY);
  parse_str($query, $_GET);
 }

 private function handle(): Throwable
 {
  try {
   $this->gateway->handle_cancel_subscription_request();
  } catch (Mobipaid_Test_Redirect | Mobipaid_Test_Die $stop) {
   return $stop;
  }

  $this->fail('The handler must always redirect or die.');
 }

 // --- rendering -----------------------------------------------------------

 public function test_admin_box_links_to_nonce_protected_cancel_url(): void
 {
  Mobipaid_Test_State::$caps = array('edit_shop_orders');
  $order                     = $this->subscription_order();

  $html = $this->render_admin($order);

  $this->assertStringContainsString('class="button button-primary"', $html);
  $this->assertStringContainsString('Stop Mobipaid subscription', $html);
  $this->assertStringContainsString('mobipaid_action=cancel_subscription', $html);
  $this->assertStringContainsString('order_id=42', $html);
  $this->assertStringContainsString('mobipaid_nonce=' . wp_create_nonce('mobipaid_cancel_subscription_42'), $html);
  $this->assertStringStartsWith('https://shop.test/wp-admin/admin.php?page=wc-orders', html_entity_decode((string) preg_replace('/.*href="([^"]+)".*/s', '$1', $html)));
 }

 public function test_admin_box_requires_edit_shop_orders(): void
 {
  $this->assertSame('', $this->render_admin($this->subscription_order()));
 }

 public function test_account_box_only_on_view_order_endpoint_for_the_owner(): void
 {
  $order                                = $this->subscription_order();
  Mobipaid_Test_State::$view_order_ids = array(42);

  $this->assertSame('', $this->render_account($order), 'Not on the view-order endpoint (e.g. thank-you page).');

  Mobipaid_Test_WC::$endpoint = 'view-order';
  $html                       = $this->render_account($order);
  $this->assertStringContainsString('class="button"', $html);
  $this->assertStringContainsString('https://shop.test/my-account/view-order/42/?', html_entity_decode($html));

  Mobipaid_Test_State::$view_order_ids = array();
  $this->assertSame('', $this->render_account($order), 'Another customer cannot see it.');
 }

 public function test_cancelled_subscription_shows_notice_instead_of_button(): void
 {
  Mobipaid_Test_State::$caps            = array('edit_shop_orders');
  Mobipaid_Test_State::$view_order_ids = array(42, 43);
  Mobipaid_Test_WC::$endpoint           = 'view-order';

  $new_flag = $this->subscription_order(42);
  $new_flag->update_meta_data('_mobipaid_subscription_cancelled', 'yes');
  $legacy_flag              = $this->subscription_order(43, 'completed');
  $legacy_flag->created_via = 'subscription-cancelled';

  $admin   = $this->render_admin($new_flag);
  $account = $this->render_account($legacy_flag);

  $this->assertStringContainsString('notice notice-warning inline', $admin);
  $this->assertStringContainsString('has been cancelled', $admin);
  $this->assertStringNotContainsString('href=', $admin);
  $this->assertStringContainsString('woocommerce-info', $account);
 }

 public function test_box_is_not_rendered_for_other_orders(): void
 {
  Mobipaid_Test_State::$caps = array('edit_shop_orders');

  $other_gateway                 = $this->subscription_order(42);
  $other_gateway->payment_method = 'bacs';
  $not_subscription              = Mobipaid_Test_WC::add_order(new WC_Order(43));
  $not_subscription->status      = 'processing';
  $completed                     = $this->subscription_order(44, 'completed');

  $this->assertSame('', $this->render_admin($other_gateway));
  $this->assertSame('', $this->render_admin($not_subscription));
  $this->assertSame('', $this->render_admin($completed), 'Only processing subscriptions can be cancelled.');
  $this->assertSame('', $this->capture(fn() => $this->gateway->render_cancel_subscription_admin(null)));
 }

 // --- request handling: CSRF and authorization ----------------------------

 public function test_request_without_valid_nonce_is_refused(): void
 {
  $this->subscription_order();
  Mobipaid_Test_State::$caps = array('edit_shop_orders');
  $_GET                      = array('order_id' => '42', 'mobipaid_nonce' => 'forged');

  $stop = $this->handle();

  $this->assertInstanceOf(Mobipaid_Test_Die::class, $stop);
  $this->assertSame(403, $stop->args['response']);
  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);
 }

 public function test_request_without_nonce_is_refused(): void
 {
  $this->subscription_order();
  Mobipaid_Test_State::$caps = array('edit_shop_orders');
  $_GET                      = array('order_id' => '42');

  $this->assertSame('This link has expired. Please go back and try again.', $this->handle()->getMessage());
 }

 public function test_request_without_order_or_login_is_refused(): void
 {
  $_GET = array('mobipaid_nonce' => wp_create_nonce('mobipaid_cancel_subscription_0'));
  $this->assertInstanceOf(Mobipaid_Test_Die::class, $this->handle());

  Mobipaid_Test_State::$logged_in = false;
  $_GET                           = array('order_id' => '42', 'mobipaid_nonce' => wp_create_nonce('mobipaid_cancel_subscription_42'));
  $this->assertInstanceOf(Mobipaid_Test_Die::class, $this->handle());
 }

 public function test_valid_nonce_without_permission_is_refused(): void
 {
  $order = $this->subscription_order();
  $_GET  = array('order_id' => '42', 'mobipaid_nonce' => wp_create_nonce('mobipaid_cancel_subscription_42'));

  Mobipaid_Test_State::$is_admin = true; // Admin screen without edit_shop_orders.
  $this->assertSame('You are not allowed to cancel this subscription.', $this->handle()->getMessage());

  Mobipaid_Test_State::$is_admin = false; // Customer who does not own the order.
  $this->assertSame('You are not allowed to cancel this subscription.', $this->handle()->getMessage());

  $_GET = array('order_id' => '999', 'mobipaid_nonce' => wp_create_nonce('mobipaid_cancel_subscription_999'));
  $this->assertSame('You are not allowed to cancel this subscription.', $this->handle()->getMessage());

  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);
  $this->assertSame('processing', $order->status);
 }

 // --- request handling: outcome -------------------------------------------

 public function test_admin_cancellation_calls_api_marks_order_and_expires_subscription(): void
 {
  Mobipaid_Test_State::$caps     = array('edit_shop_orders');
  Mobipaid_Test_State::$is_admin = true;
  $order                         = $this->subscription_order();
  $this->click($this->render_admin($order));
  $this->queue_http(200, array('status' => 'subscription_ended'));

  $stop = $this->handle();

  $this->assertInstanceOf(Mobipaid_Test_Redirect::class, $stop);
  $this->assertSame($order->get_edit_order_url(), $stop->location);
  $this->assertSame('https://test.mobipaid.io/v2/payments/subscription/PAY123', Mobipaid_Test_State::$http_calls[0]['url']);
  $this->assertSame('DELETE', Mobipaid_Test_State::$http_calls[0]['args']['method']);
  $this->assertSame('yes', $order->get_meta('_mobipaid_subscription_cancelled'));
  $this->assertSame(array('Mobipaid subscription cancelled.'), $order->notes);
  $this->assertSame(array(42), Mobipaid_Test_WCS::$expired);
  $this->assertSame(array(), Mobipaid_Test_WC::$meta_box_errors);
 }

 public function test_admin_cancellation_failure_shows_error(): void
 {
  Mobipaid_Test_State::$caps     = array('edit_shop_orders');
  Mobipaid_Test_State::$is_admin = true;
  $order                         = $this->subscription_order();
  $this->click($this->render_admin($order));
  $this->queue_http(400, array('status' => 'error'));

  $this->assertInstanceOf(Mobipaid_Test_Redirect::class, $this->handle());
  $this->assertSame(array('Subscription can not be Cancelled'), Mobipaid_Test_WC::$meta_box_errors);
  $this->assertSame('', $order->get_meta('_mobipaid_subscription_cancelled'));
  $this->assertSame(array(), Mobipaid_Test_WCS::$expired);
 }

 public function test_customer_cancellation_shows_success_notice(): void
 {
  Mobipaid_Test_State::$view_order_ids = array(42);
  Mobipaid_Test_WC::$endpoint           = 'view-order';
  $order                                = $this->subscription_order();
  $this->click($this->render_account($order));
  $this->queue_http(200, array('status' => 'subscription_ended'));

  $stop = $this->handle();

  $this->assertSame($order->get_view_order_url(), $stop->location);
  $this->assertSame(array(array('success', 'Your Mobipaid subscription has been cancelled.')), Mobipaid_Test_WC::$notices);
 }

 public function test_customer_cannot_cancel_twice(): void
 {
  Mobipaid_Test_State::$view_order_ids = array(42);
  $order                                = $this->subscription_order();
  $order->update_meta_data('_mobipaid_subscription_cancelled', 'yes');
  $_GET = array('order_id' => '42', 'mobipaid_nonce' => wp_create_nonce('mobipaid_cancel_subscription_42'));

  $this->assertInstanceOf(Mobipaid_Test_Redirect::class, $this->handle());
  $this->assertSame(array(array('error', 'Subscription can not be Cancelled')), Mobipaid_Test_WC::$notices);
  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);
 }
}
