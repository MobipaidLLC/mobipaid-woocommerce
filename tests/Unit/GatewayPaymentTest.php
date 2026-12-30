<?php

/**
 * Checkout: payment link creation for one-time and subscription orders.
 *
 * @package Mobipaid\Tests
 */

use PHPUnit\Framework\Attributes\DataProvider;

final class GatewayPaymentTest extends Mobipaid_TestCase
{
 private const PAY_URL = 'https://pay.mobipaid.io/abc';

 private Mobipaid $gateway;

 protected function setUp(): void
 {
  self::load_subscriptions();
  parent::setUp();
  $this->set_settings();
  $this->gateway = new Mobipaid();
 }

 private function request_body(int $index = 0): array
 {
  return json_decode(Mobipaid_Test_State::$http_calls[$index]['args']['body'], true);
 }

 private function make_subscription(string $period = 'month', int $interval = 1, int $end_time = 0): WC_Subscription
 {
  $subscription           = new WC_Subscription(77, '9.99');
  $subscription->period   = $period;
  $subscription->interval = $interval;
  $subscription->end_time = $end_time;

  return $subscription;
 }

 public function test_process_payment_fails_cleanly_for_unknown_order(): void
 {
  $this->assertSame(array('result' => 'failure'), $this->gateway->process_payment(999));
  $this->assertSame(array(array('error', 'Error while Processing Request: please try again.')), Mobipaid_Test_WC::$notices);
 }

 public function test_one_time_payment_creates_pos_link_with_signed_response_url(): void
 {
  $order = Mobipaid_Test_WC::add_order(new WC_Order(42, '25.50'));
  $this->queue_http(200, array('result' => 'success', 'long_url' => self::PAY_URL));

  $result = $this->gateway->process_payment(42);
  $body   = $this->request_body();

  $this->assertSame(array('result' => 'success', 'redirect' => self::PAY_URL), $result);
  $this->assertSame('wc-42', $order->get_meta('_mobipaid_transaction_id'));
  $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $order->get_meta('_mobipaid_secret_key'));
  $this->assertSame(Mobipaid_Security::TOKEN_VERSION, $order->get_meta('_mobipaid_token_version'));

  $token = Mobipaid_Security::webhook_token(42, 'USD', 'wc-42', $order->get_meta('_mobipaid_secret_key'));
  $this->assertSame('https://shop.test/wp-json/woocommerce_mobipaid_api/response_url?order_id=42&mp_token=' . $token, $body['response_url']);
  $this->assertSame('https://test.mobipaid.io/v2/pos/generate-link', Mobipaid_Test_State::$http_calls[0]['url']);
  $this->assertSame('DB', $body['payment_type']);
  $this->assertSame('USD', $body['currency']);
  $this->assertSame('https://shop.test/checkout/', $body['cancel_url']);
  $this->assertSame('https://shop.test/checkout/order-received/42/', $body['return_url']);
  $this->assertSame('wc-42', $body['reference']);
  $this->assertSame(25.5, $body['amount']);
  $this->assertSame(array(array('sku' => 'SKU-1', 'name' => 'Item', 'qty' => 1, 'unit_price' => 10)), $body['cart_items']);
 }

 public function test_each_payment_attempt_rotates_the_secret(): void
 {
  $order = Mobipaid_Test_WC::add_order(new WC_Order(42));
  $this->queue_http(200, array('result' => 'success', 'long_url' => self::PAY_URL));
  $this->queue_http(200, array('result' => 'success', 'long_url' => self::PAY_URL));

  $this->gateway->process_payment(42);
  $first = $order->get_meta('_mobipaid_secret_key');
  $this->gateway->process_payment(42);

  $this->assertNotSame($first, $order->get_meta('_mobipaid_secret_key'));
 }

 public function test_logs_of_payment_request_never_contain_the_token(): void
 {
  $this->set_settings(array('enable_logging' => 'yes'));
  $gateway = new Mobipaid();
  Mobipaid_Test_WC::add_order(new WC_Order(42));
  $this->queue_http(200, array('result' => 'success', 'long_url' => self::PAY_URL));

  $gateway->process_payment(42);

  $this->assertStringNotContainsString(Mobipaid_Test_WC::$orders[42]->get_meta('_mobipaid_secret_key'), Mobipaid_Test_WC::log_text());
  $this->assertStringContainsString('mp_token=[REDACTED]', Mobipaid_Test_WC::log_text());
 }

 public function test_unsupported_currency_shows_specific_error(): void
 {
  Mobipaid_Test_WC::add_order(new WC_Order(42));
  $this->queue_http(422, array('error_field' => 'currency'));

  $this->assertSame(array('result' => 'failure'), $this->gateway->process_payment(42));
  $this->assertSame('We are sorry, currency is not supported. Please contact us.', Mobipaid_Test_WC::$notices[0][1]);
  $this->assertSame(array('warning', 'error'), array_column(Mobipaid_Test_WC::$logs, 0));
 }

 public function test_api_error_shows_generic_message(): void
 {
  Mobipaid_Test_WC::add_order(new WC_Order(42));
  $this->queue_http(422, array('error_field' => 'amount'));

  $this->gateway->process_payment(42);

  $this->assertSame('Error while Processing Request: please try again.', Mobipaid_Test_WC::$notices[0][1]);
 }

 public function test_non_https_payment_url_is_refused(): void
 {
  Mobipaid_Test_WC::add_order(new WC_Order(42));
  $this->queue_http(200, array('result' => 'success', 'long_url' => 'http://pay.mobipaid.io/abc'));

  $this->assertSame(array('result' => 'failure'), $this->gateway->process_payment(42));
 }

 public function test_get_payment_url_throws_for_unknown_order(): void
 {
  $this->expectException(Exception::class);

  $this->call($this->gateway, 'get_payment_url', 404, 'wc-404');
 }

 public static function period_provider(): array
 {
  return array(
   'weekly'  => array('week', 'WEEKLY', '+1 week'),
   'monthly' => array('month', 'MONTHLY', '+1 month'),
   'yearly'  => array('year', 'YEARLY', '+1 year'),
  );
 }

 #[DataProvider('period_provider')]
 public function test_subscription_payment_request_uses_billing_period(string $period, string $frequency, string $modifier): void
 {
  $end   = (int) strtotime('2030-06-15 00:00:00 UTC');
  $order = Mobipaid_Test_WC::add_order(new WC_Order(42, '19.99'));
  Mobipaid_Test_WCS::$contains      = array(42);
  Mobipaid_Test_WCS::$subscriptions = array($this->make_subscription($period, 1, $end));
  $this->queue_http(200, array('result' => 'success', 'long_url' => self::PAY_URL));

  $this->assertSame('success', $this->gateway->process_payment(42)['result']);
  $body  = $this->request_body();
  $today = (int) strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC');

  $this->assertSame('https://test.mobipaid.io/v2/payment-requests', Mobipaid_Test_State::$http_calls[0]['url']);
  $this->assertSame($frequency, $body['payment_frequency']);
  $this->assertSame(gmdate('Y-m-d\TH:i:s.000\Z', (int) strtotime($modifier, $today)), $body['payment_start_date']);
  $this->assertSame(gmdate('Y-m-d\TH:i:s.000\Z', (int) strtotime(str_replace('+', '-', $modifier), $end)), $body['payment_end_date']);
  $this->assertSame(19.99, $body['initial_payment_amount']);
  $this->assertSame(9.99, $body['amount']);
  $this->assertSame('wc-42', $body['reference_number']);
  $this->assertSame(array('WEB'), $body['request_methods']);
  $this->assertSame('https://shop.test/checkout/order-received/42/', $body['redirect_url']);
  $this->assertSame($order->get_meta('_mobipaid_transaction_id'), $body['reference_number']);
 }

 public function test_subscription_without_end_date_has_no_payment_end_date(): void
 {
  Mobipaid_Test_WC::add_order(new WC_Order(42));
  Mobipaid_Test_WCS::$contains      = array(42);
  Mobipaid_Test_WCS::$subscriptions = array($this->make_subscription());
  $this->queue_http(200, array('result' => 'success', 'long_url' => self::PAY_URL));

  $this->gateway->process_payment(42);

  $this->assertArrayNotHasKey('payment_end_date', $this->request_body());
 }

 public static function unsupported_interval_provider(): array
 {
  return array(
   'daily'          => array('day', 1),
   'every 2 months' => array('month', 2),
  );
 }

 #[DataProvider('unsupported_interval_provider')]
 public function test_unsupported_subscription_intervals_are_refused(string $period, int $interval): void
 {
  Mobipaid_Test_WC::add_order(new WC_Order(42));
  Mobipaid_Test_WCS::$contains      = array(42);
  Mobipaid_Test_WCS::$subscriptions = array($this->make_subscription($period, $interval));

  $this->assertSame(array('result' => 'failure'), $this->gateway->process_payment(42));
  $this->assertStringContainsString('only support weekly, monthly and yearly', Mobipaid_Test_WC::$notices[0][1]);
  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);
 }

 public function test_subscription_order_without_subscription_object_is_refused(): void
 {
  Mobipaid_Test_WC::add_order(new WC_Order(42));
  Mobipaid_Test_WCS::$contains = array(42);

  $this->assertSame(array('result' => 'failure'), $this->gateway->process_payment(42));
  $this->assertSame('Error while Processing Request: please try again.', Mobipaid_Test_WC::$notices[0][1]);
 }

 public function test_renewal_and_subscription_objects_count_as_subscriptions(): void
 {
  Mobipaid_Test_WC::add_order($this->make_subscription());
  Mobipaid_Test_WCS::$renewal_orders = array(50);

  $this->assertTrue($this->gateway->is_subscription(77), 'A subscription object itself.');
  $this->assertTrue($this->gateway->is_subscription(50), 'A renewal order.');
  $this->assertFalse($this->gateway->is_subscription(51));
 }

 public function test_paying_a_subscription_object_directly_uses_it(): void
 {
  $subscription = Mobipaid_Test_WC::add_order($this->make_subscription('year'));
  $this->queue_http(200, array('result' => 'success', 'long_url' => self::PAY_URL));

  $this->gateway->process_payment($subscription->get_id());

  $this->assertSame('YEARLY', $this->request_body()['payment_frequency']);
 }

 public function test_cart_items_handle_missing_sku_fee_lines_and_html_names(): void
 {
  $order = Mobipaid_Test_WC::add_order(
   new WC_Order(
    42,
    '12.00',
    'USD',
    array(
     1 => new WC_Order_Item_Product('<b>Hat</b>', 2, new WC_Product(''), 5.0, 0.75),
     2 => new WC_Order_Item_Fee(),
    )
   )
  );

  $this->assertSame(
   array(
    array('sku' => '-', 'name' => 'Hat', 'qty' => 2, 'unit_price' => 5.75),
    array('sku' => '-', 'name' => 'Fee', 'qty' => 1, 'unit_price' => 2.0),
   ),
   $this->gateway->get_cart_items($order->get_id())
  );
  $this->assertSame(array(), $this->gateway->get_cart_items(999));
 }

 public function test_generate_token_accepts_id_and_returns_empty_without_secret(): void
 {
  $order = Mobipaid_Test_WC::add_order(new WC_Order(42));
  $this->assertSame('', $this->call($this->gateway, 'generate_token', 42), 'No secret yet.');
  $this->assertSame('', $this->call($this->gateway, 'generate_token', 999), 'Unknown order.');

  $order->update_meta_data('_mobipaid_transaction_id', 'wc-42');
  $order->update_meta_data('_mobipaid_secret_key', 's');

  $this->assertSame(Mobipaid_Security::legacy_webhook_token(42, 'USD', 'wc-42', 's'), $this->call($this->gateway, 'generate_token', 42));
 }

 public function test_reason_of_a_failed_payment_link_is_logged_but_not_shown(): void
 {
  Mobipaid_Test_WC::add_order(new WC_Order(42));
  $this->queue_http(400, array('message' => 'Reference number type must be Customer Input'));

  $this->gateway->process_payment(42);

  $this->assertStringContainsString('Payment link failed for order #42: {"code":400,"message":"Reference number type must be Customer Input"}', Mobipaid_Test_WC::log_text());
  $this->assertStringNotContainsString('Customer Input', Mobipaid_Test_WC::$notices[0][1]);
 }

 public function test_new_attempt_clears_the_result_of_an_earlier_payment(): void
 {
  $order = Mobipaid_Test_WC::add_order(new WC_Order(42));
  $order->update_meta_data('_mobipaid_payment_result', 'succes');
  $this->queue_http(200, array('result' => 'success', 'long_url' => self::PAY_URL));

  $this->gateway->process_payment(42);

  $this->assertSame('', $order->get_meta('_mobipaid_payment_result'));
 }
}
