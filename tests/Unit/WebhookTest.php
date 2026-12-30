<?php

/**
 * Payment result webhook: authentication, validation, idempotency,
 * rate limiting and subscription renewals.
 *
 * @package Mobipaid\Tests
 */

use PHPUnit\Framework\Attributes\DataProvider;

final class WebhookTest extends Mobipaid_TestCase
{
 private const SECRET = 'per-order-secret';

 private Mobipaid $gateway;

 protected function setUp(): void
 {
  self::load_subscriptions();
  parent::setUp();
  $this->set_settings();
  $this->gateway = new Mobipaid();
 }

 private function make_order(int $id = 42, string $total = '25.50', bool $legacy = false, bool $virtual = false): WC_Order
 {
  $order = new WC_Order($id, $total, 'USD', array(1 => new WC_Order_Item_Product('Item', 1, new WC_Product('S', $virtual))));
  $order->update_meta_data('_mobipaid_transaction_id', 'wc-' . $id);
  $order->update_meta_data('_mobipaid_secret_key', self::SECRET);
  if (! $legacy) {
   $order->update_meta_data('_mobipaid_token_version', Mobipaid_Security::TOKEN_VERSION);
  }

  return Mobipaid_Test_WC::add_order($order);
 }

 private function token(WC_Order $order, bool $legacy = false): string
 {
  $id = $order->get_id();

  return $legacy
   ? Mobipaid_Security::legacy_webhook_token($id, 'USD', 'wc-' . $id, self::SECRET)
   : Mobipaid_Security::webhook_token($id, 'USD', 'wc-' . $id, self::SECRET);
 }

 private function send(WC_Order $order, string $token, array $result): WP_REST_Response
 {
  $request = new WP_REST_Request(
   array(
    'order_id' => $order->get_id(),
    'mp_token' => $token,
    'response' => json_encode($result),
   ),
   '{}'
  );

  return $this->gateway->handle_webhook($request);
 }

 private function ack(array $overrides = array()): array
 {
  return array_merge(array('result' => 'ACK', 'payment_id' => 'PAY123', 'currency' => 'USD', 'amount' => '25.50'), $overrides);
 }

 private function scheduled(array $overrides = array()): array
 {
  return $this->ack(array_merge(array('transaction_type' => 'scheduled', 'payment_id' => 'REC1', 'amount' => '9.99'), $overrides));
 }

 private function active_subscription(string $currency = 'USD'): WC_Subscription
 {
  $subscription                   = new WC_Subscription(77, '9.99', $currency);
  Mobipaid_Test_WCS::$subscriptions = array($subscription);

  return $subscription;
 }

 // one-time payments

 public function test_valid_ack_marks_physical_order_processing(): void
 {
  $order    = $this->make_order();
  $response = $this->send($order, $this->token($order), $this->ack());

  $this->assertSame(200, $response->get_status());
  $this->assertSame(array('message' => 'OK'), $response->get_data());
  $this->assertSame('processing', $order->status);
  $this->assertSame('PAY123', $order->get_transaction_id());
  $this->assertSame('PAY123', $order->get_meta('_mobipaid_payment_id'));
  $this->assertSame('succes', $order->get_meta('_mobipaid_payment_result'));
  $this->assertSame(array('Mobipaid payment successful (payment ID: PAY123).'), $order->notes);
 }

 public function test_valid_ack_marks_virtual_order_completed(): void
 {
  $order = $this->make_order(43, '25.50', false, true);
  $this->send($order, $this->token($order), $this->ack());

  $this->assertSame('completed', $order->status);
 }

 public function test_gift_cards_and_fee_lines_do_not_need_shipping(): void
 {
  $order = $this->make_order(45);
  $order->items = array(
   1 => new WC_Order_Item_Product('Gift', 1, new WC_Product('G', false, 'pw-gift-card')),
   2 => new WC_Order_Item_Fee(),
   3 => new WC_Order_Item_Product('Deleted product', 1, false),
  );

  $this->send($order, $this->token($order), $this->ack());

  $this->assertSame('completed', $order->status);
 }

 public function test_product_helpers_handle_missing_inputs(): void
 {
  $this->assertFalse($this->gateway->is_gift_card(false));
  $this->assertFalse($this->gateway->is_gift_card(new stdClass()));
  $this->assertTrue($this->gateway->is_gift_card(new WC_Product('G', false, 'gift-card')));
  $this->assertFalse($this->gateway->is_gift_card(new WC_Product('G', false, 'giftbox')));
  $this->assertFalse($this->gateway->is_product_contain_physical(false));
 }

 public function test_paid_status_filter_is_honoured_only_for_allowed_statuses(): void
 {
  Mobipaid_Test_State::$filter_returns['mobipaid_paid_order_status'] = 'on-hold';
  $held = $this->make_order(60);
  $this->send($held, $this->token($held), $this->ack());

  Mobipaid_Test_State::$filter_returns['mobipaid_paid_order_status'] = 'refunded';
  $safe = $this->make_order(61);
  $this->send($safe, $this->token($safe), $this->ack());

  $this->assertSame('on-hold', $held->status);
  $this->assertSame('processing', $safe->status);
 }

 public function test_legacy_md5_token_still_accepted_for_orders_created_before_upgrade(): void
 {
  $order = $this->make_order(44, '25.50', true);

  $this->assertSame(200, $this->send($order, $this->token($order, true), $this->ack())->get_status());
  $this->assertSame('processing', $order->status);
 }

 public function test_legacy_md5_token_rejected_once_order_uses_hmac(): void
 {
  $order = $this->make_order();

  $this->assertSame(403, $this->send($order, $this->token($order, true), $this->ack())->get_status());
  $this->assertSame('pending', $order->status);
 }

 public function test_forged_token_is_rejected_and_logged_even_when_logging_disabled(): void
 {
  $order    = $this->make_order();
  $response = $this->send($order, str_repeat('0', 64), $this->ack());

  $this->assertSame(403, $response->get_status());
  $this->assertSame('pending', $order->status);
  $this->assertSame('warning', Mobipaid_Test_WC::$logs[0][0]);
 }

 public function test_order_without_secret_is_rejected(): void
 {
  $order = Mobipaid_Test_WC::add_order(new WC_Order(70));

  $this->assertSame(403, $this->send($order, str_repeat('a', 64), $this->ack())->get_status());
 }

 public function test_token_of_another_order_is_rejected(): void
 {
  $victim   = $this->make_order(50);
  $attacker = $this->make_order(51);

  $this->assertSame(403, $this->send($victim, $this->token($attacker), $this->ack())->get_status());
  $this->assertSame('pending', $victim->status);
 }

 public function test_unknown_order_and_other_gateway_are_rejected(): void
 {
  $order                 = $this->make_order();
  $order->payment_method = 'bacs';
  $ghost                 = new WC_Order(999);

  $this->assertSame(403, $this->send($order, $this->token($order), $this->ack())->get_status());
  $this->assertSame(403, $this->send($ghost, str_repeat('a', 64), $this->ack())->get_status());
 }

 public function test_amount_mismatch_is_rejected(): void
 {
  $order = $this->make_order();

  $this->assertSame(422, $this->send($order, $this->token($order), $this->ack(array('amount' => '0.01')))->get_status());
  $this->assertSame('pending', $order->status);
 }

 public function test_currency_mismatch_is_rejected(): void
 {
  $order = $this->make_order();

  $this->assertSame(422, $this->send($order, $this->token($order), $this->ack(array('currency' => 'ZAR')))->get_status());
 }

 public function test_malformed_payment_id_is_rejected(): void
 {
  $order = $this->make_order();

  $this->assertSame(422, $this->send($order, $this->token($order), $this->ack(array('payment_id' => '../../refunds/x')))->get_status());
  $this->assertSame('pending', $order->status);
 }

 public function test_replayed_ack_does_not_change_a_paid_order_again(): void
 {
  $order = $this->make_order();
  $this->send($order, $this->token($order), $this->ack());
  $order->status = 'completed';
  $notes         = count($order->notes);

  $response = $this->send($order, $this->token($order), $this->ack(array('payment_id' => 'PAY999')));

  $this->assertSame(200, $response->get_status());
  $this->assertSame('completed', $order->status);
  $this->assertSame('PAY123', $order->get_transaction_id());
  $this->assertCount($notes, $order->notes);
 }

 public function test_late_failure_does_not_downgrade_a_paid_order(): void
 {
  $order = $this->make_order();
  $this->send($order, $this->token($order), $this->ack());

  $this->assertSame(200, $this->send($order, $this->token($order), $this->ack(array('result' => 'NOK')))->get_status());
  $this->assertSame('processing', $order->status);
 }

 public function test_failure_marks_pending_order_failed(): void
 {
  $order = $this->make_order();
  $this->send($order, $this->token($order), $this->ack(array('result' => 'NOK')));

  $this->assertSame('failed', $order->status);
  $this->assertSame('failed', $order->get_meta('_mobipaid_payment_result'));
 }

 public static function closed_statuses(): array
 {
  return array('refunded' => array('refunded'), 'cancelled' => array('cancelled'), 'on-hold' => array('on-hold'));
 }

 #[DataProvider('closed_statuses')]
 public function test_replayed_webhook_never_reopens_an_order_that_was_paid_before(string $status): void
 {
  $order = $this->make_order();
  $this->send($order, $this->token($order), $this->ack());
  $order->status = $status;

  $this->assertSame(200, $this->send($order, $this->token($order), $this->ack())->get_status());
  $this->assertSame(200, $this->send($order, $this->token($order), $this->ack(array('result' => 'NOK')))->get_status());
  $this->assertSame($status, $order->status);
 }

 public function test_refunded_order_without_stored_result_is_not_reopened(): void
 {
  $order         = $this->make_order();
  $order->status = 'refunded';

  $this->assertSame(200, $this->send($order, $this->token($order), $this->ack())->get_status());
  $this->assertSame('refunded', $order->status);
 }

 public function test_failed_order_update_answers_500_and_the_retry_succeeds(): void
 {
  $order               = $this->make_order();
  $order->fail_updates = true;

  $this->assertSame(500, $this->send($order, $this->token($order), $this->ack())->get_status());
  $this->assertSame('', $order->get_meta('_mobipaid_payment_result'));
  $this->assertSame('error', Mobipaid_Test_WC::$logs[0][0]);

  $order->fail_updates = false;
  $this->assertSame(200, $this->send($order, $this->token($order), $this->ack())->get_status());
  $this->assertSame('processing', $order->status);
 }

 public function test_failed_update_of_a_failed_payment_answers_500(): void
 {
  $order               = $this->make_order();
  $order->fail_updates = true;

  $this->assertSame(500, $this->send($order, $this->token($order), $this->ack(array('result' => 'NOK')))->get_status());
 }

 public function test_failure_reason_is_added_to_the_order_note_as_plain_text(): void
 {
  $order = $this->make_order();
  $this->send($order, $this->token($order), $this->ack(array('result' => 'NOK', 'message' => '<b>Card</b> declined')));

  $this->assertSame(array('Mobipaid payment failed. Card declined'), $order->notes);
 }

 public function test_failure_on_cancelled_order_changes_nothing(): void
 {
  $order         = $this->make_order();
  $order->status = 'cancelled';
  $this->send($order, $this->token($order), $this->ack(array('result' => 'NOK')));

  $this->assertSame('cancelled', $order->status);
 }

 public function test_status_and_nested_response_fields_are_understood(): void
 {
  $order   = $this->make_order();
  $payload = array(
   'status'   => ' ack ',
   'response' => array('id' => 'NESTED1', 'currency' => 'usd', 'amount' => 25.5),
  );

  $this->assertSame(200, $this->send($order, $this->token($order), $payload)->get_status());
  $this->assertSame('NESTED1', $order->get_transaction_id());
 }

 public function test_non_scalar_fields_are_treated_as_missing(): void
 {
  $order   = $this->make_order();
  $payload = array('result' => array('ACK'), 'payment_id' => array(), 'currency' => array(), 'amount' => array());

  $this->assertSame(422, $this->send($order, $this->token($order), $payload)->get_status());
 }

 public function test_raw_json_body_without_response_field_is_accepted(): void
 {
  $order   = $this->make_order();
  $request = new WP_REST_Request(array('order_id' => 42, 'mp_token' => $this->token($order)), json_encode($this->ack()));

  $this->assertSame(200, $this->gateway->handle_webhook($request)->get_status());
 }

 public function test_response_field_already_decoded_as_array_is_accepted(): void
 {
  $order   = $this->make_order();
  $request = new WP_REST_Request(array('order_id' => 42, 'mp_token' => $this->token($order), 'response' => $this->ack()), '');

  $this->assertSame(200, $this->gateway->handle_webhook($request)->get_status());
 }

 public function test_invalid_json_payload_is_rejected(): void
 {
  $order   = $this->make_order();
  $request = new WP_REST_Request(array('order_id' => 42, 'mp_token' => $this->token($order), 'response' => '{not json'), '');

  $this->assertSame(400, $this->gateway->handle_webhook($request)->get_status());
 }

 public function test_oversized_body_is_rejected(): void
 {
  $order   = $this->make_order();
  $request = new WP_REST_Request(array('order_id' => 42, 'mp_token' => $this->token($order)), str_repeat('a', 65537));

  $this->assertSame(413, $this->gateway->handle_webhook($request)->get_status());
 }

 public function test_ip_is_rate_limited_after_repeated_forged_tokens(): void
 {
  $order = $this->make_order();
  for ($i = 0; $i < 20; $i++) {
   $this->send($order, str_repeat('0', 64), $this->ack());
  }

  $this->assertSame(429, $this->send($order, $this->token($order), $this->ack())->get_status(), 'Even a valid token is refused while the IP is blocked.');

  $_SERVER['REMOTE_ADDR'] = '198.51.100.7';
  $this->assertSame(200, $this->send($order, $this->token($order), $this->ack())->get_status(), 'Other IPs are not affected.');
 }

 public function test_logs_never_contain_tokens_access_keys_or_card_numbers(): void
 {
  $this->set_settings(array('enable_logging' => 'yes'));
  $this->gateway = new Mobipaid();
  $order         = $this->make_order();

  $this->send($order, $this->token($order), $this->ack(array('token' => 'mp_live_SUPERSECRET', 'card_number' => '4111111111111111')));

  $logs = Mobipaid_Test_WC::log_text();
  $this->assertStringContainsString('Webhook received for order #42', $logs);
  $this->assertStringNotContainsString('SUPERSECRET', $logs);
  $this->assertStringNotContainsString('4111111111111111', $logs);
  $this->assertStringNotContainsString($this->token($order), $logs);
 }

 public function test_deprecated_response_page_delegates_to_handle_webhook(): void
 {
  $order   = $this->make_order();
  $request = new WP_REST_Request(array('order_id' => 42, 'mp_token' => $this->token($order), 'response' => json_encode($this->ack())));

  $this->assertSame(200, $this->gateway->response_page($request)->get_status());
  $this->assertNull($this->gateway->response_page());
 }

 // scheduled subscription payments

 public function test_scheduled_payment_creates_one_renewal_even_when_replayed(): void
 {
  $order = $this->make_order();
  $this->active_subscription();

  $first  = $this->send($order, $this->token($order), $this->scheduled());
  $replay = $this->send($order, $this->token($order), $this->scheduled());

  $this->assertSame(200, $first->get_status());
  $this->assertSame(200, $replay->get_status());
  $this->assertCount(1, Mobipaid_Test_WCS::$created_renewals);

  $renewal = Mobipaid_Test_WCS::$created_renewals[0];
  $this->assertSame('processing', $renewal->status);
  $this->assertSame('REC1', $renewal->get_transaction_id());
  $this->assertSame('REC1', $renewal->paid_with);
  $this->assertSame('REC1', $renewal->get_meta('_mobipaid_payment_id'));
  $this->assertSame('mobipaid', $renewal->get_payment_method());
  $this->assertSame(array('Mobipaid recurring payment approved (payment ID: REC1).'), $renewal->notes);
 }

 public function test_scheduled_payment_requires_a_valid_token(): void
 {
  $order = $this->make_order();
  $this->active_subscription();

  $this->assertSame(403, $this->send($order, str_repeat('0', 64), $this->scheduled())->get_status());
  $this->assertCount(0, Mobipaid_Test_WCS::$created_renewals);
 }

 public function test_other_transaction_types_and_failed_scheduled_payments_are_ignored(): void
 {
  $order = $this->make_order();
  $this->active_subscription();

  $this->assertSame(200, $this->send($order, $this->token($order), $this->scheduled(array('transaction_type' => 'once-off')))->get_status());
  $this->assertSame(200, $this->send($order, $this->token($order), $this->scheduled(array('result' => 'NOK')))->get_status());
  $this->assertCount(0, Mobipaid_Test_WCS::$created_renewals);
  $this->assertSame('pending', $order->status, 'The parent order is never touched by a scheduled payment.');
 }

 public function test_scheduled_payment_with_malformed_id_is_rejected(): void
 {
  $order = $this->make_order();
  $this->active_subscription();

  $this->assertSame(422, $this->send($order, $this->token($order), $this->scheduled(array('payment_id' => '')))->get_status());
 }

 public function test_scheduled_payment_without_active_subscription_is_ignored(): void
 {
  $order = $this->make_order();
  $this->assertSame(200, $this->send($order, $this->token($order), $this->scheduled())->get_status());

  $this->active_subscription()->status = 'cancelled';
  $this->assertSame(200, $this->send($order, $this->token($order), $this->scheduled(array('payment_id' => 'REC2')))->get_status());

  $this->assertCount(0, Mobipaid_Test_WCS::$created_renewals);
 }

 public function test_scheduled_payment_with_wrong_amount_or_currency_is_rejected(): void
 {
  $order = $this->make_order();
  $this->active_subscription();

  $this->assertSame(422, $this->send($order, $this->token($order), $this->scheduled(array('amount' => '0.01')))->get_status());
  $this->assertSame(422, $this->send($order, $this->token($order), $this->scheduled(array('currency' => 'EUR')))->get_status());
  $this->assertCount(0, Mobipaid_Test_WCS::$created_renewals);
 }

 public function test_renewal_creation_failure_returns_500_and_logs_error(): void
 {
  $order = $this->make_order();
  $this->active_subscription();
  Mobipaid_Test_WCS::$renewal_factory = static fn() => new WP_Error('renewal', 'Could not create');

  $this->assertSame(500, $this->send($order, $this->token($order), $this->scheduled())->get_status());
  $this->assertSame('error', end(Mobipaid_Test_WC::$logs)[0]);
 }
}
