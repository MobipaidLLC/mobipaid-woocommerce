<?php

/**
 * Partial refunds, full refund on status change, and the tax/tip note.
 *
 * @package Mobipaid\Tests
 */

final class GatewayRefundTest extends Mobipaid_TestCase
{
 private Mobipaid $gateway;

 protected function setUp(): void
 {
  self::load_woocommerce();
  parent::setUp();
  $this->set_settings();
  $this->gateway = new Mobipaid();
 }

 private function paid_order(int $id = 42, string $status = 'processing'): WC_Order
 {
  $order         = Mobipaid_Test_WC::add_order(new WC_Order($id, '25.50'));
  $order->status = $status;
  $order->update_meta_data('_mobipaid_payment_id', 'PAY123');

  return $order;
 }

 // process_refund

 public function test_partial_refund_success_adds_note(): void
 {
  $order = $this->paid_order();
  $this->queue_http(200, array('status' => 'refund'));

  $this->assertTrue($this->gateway->process_refund(42, '5.25', 'damaged'));

  $call = Mobipaid_Test_State::$http_calls[0];
  $this->assertSame('https://test.mobipaid.io/v2/refunds/PAY123', $call['url']);
  $this->assertSame(array('email' => 'buyer@example.test', 'amount' => 5.25), json_decode($call['args']['body'], true));
  $this->assertSame(array('Mobipaid partial refund successfull.'), $order->notes);
 }

 public function test_refund_is_refused_for_orders_paid_another_way_or_unknown(): void
 {
  $order                 = $this->paid_order();
  $order->payment_method = 'bacs';

  $this->assertInstanceOf(WP_Error::class, $this->gateway->process_refund(42, 5));
  $this->assertSame('mobipaid_refund_invalid_order', $this->gateway->process_refund(999, 5)->get_error_code());
  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);
 }

 public function test_refund_amount_must_be_positive_number(): void
 {
  $this->paid_order();

  foreach (array(null, 0, '-1', 'abc') as $amount) {
   $this->assertSame('mobipaid_refund_invalid_amount', $this->gateway->process_refund(42, $amount)->get_error_code());
  }
  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);
 }

 public function test_refund_failure_returns_sanitized_api_message(): void
 {
  $this->paid_order();
  $this->queue_http(400, array('message' => '<script>x</script>Too late'));

  $error = $this->gateway->process_refund(42, 5);

  $this->assertSame('mobipaid_refund_failed', $error->get_error_code());
  $this->assertSame('Refund Failed: xToo late', $error->get_error_message());
 }

 public function test_refund_failure_without_message_uses_generic_text(): void
 {
  $this->paid_order();
  $this->queue_http(500);

  $this->assertStringContainsString('Unknown error from Mobipaid', $this->gateway->process_refund(42, 5)->get_error_message());
 }

 public function test_refund_without_valid_payment_id_does_not_call_the_api(): void
 {
  $order = $this->paid_order();
  $order->update_meta_data('_mobipaid_payment_id', '../x');

  $this->assertSame('Refund Failed: No successful Mobipaid payment was found to refund for this order.', $this->gateway->process_refund(42, 5)->get_error_message());
  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);
 }

 // process_full_refund

 public function test_full_refund_sends_only_the_remaining_amount_and_restocks(): void
 {
  Mobipaid_Test_State::$caps = array('edit_shop_orders');
  $order                     = $this->paid_order();
  $order->remaining_refund   = 20.5;
  $order->items              = array(
   1 => new WC_Order_Item_Product('A', 2, new WC_Product()),
   2 => new WC_Order_Item_Product('B', 1, new WC_Product()),
  );
  $order->refunded_qty       = array(2 => -1);
  $this->queue_http(200, array('status' => 'refund'));

  $this->gateway->process_full_refund(42, 'refunded');

  $this->assertSame(20.5, json_decode(Mobipaid_Test_State::$http_calls[0]['args']['body'], true)['amount']);
  $this->assertSame(array(array(42, array(1 => array('qty' => 2)))), Mobipaid_Test_WC::$restocks, 'Item 2 was already restocked.');
  $this->assertSame(array('Mobipaid full refund successfull.'), $order->notes);
 }

 public function test_full_refund_does_not_restock_when_everything_was_restocked(): void
 {
  Mobipaid_Test_State::$caps = array('edit_shop_orders');
  $order                     = $this->paid_order(42, 'completed');
  $order->refunded_qty       = array(1 => -1);
  $this->queue_http(200, array('status' => 'refund'));

  $this->gateway->process_full_refund(42, 'refunded');

  $this->assertSame(array(), Mobipaid_Test_WC::$restocks);
 }

 public function test_full_refund_failure_blocks_status_change_and_reports_error(): void
 {
  Mobipaid_Test_State::$caps = array('edit_shop_orders');
  $this->paid_order();
  $this->queue_http(400, array('message' => 'Insufficient balance'));

  try {
   $this->gateway->process_full_refund(42, 'refunded');
   $this->fail('Expected a redirect.');
  } catch (Mobipaid_Test_Redirect $redirect) {
   $this->assertSame('https://shop.test/wp-admin/admin.php?page=wc-orders&action=edit&id=42', $redirect->location);
  }

  $this->assertSame(array('Refund Failed: Insufficient balance'), Mobipaid_Test_WC::$meta_box_errors);
 }

 public function test_full_refund_is_skipped_when_not_applicable(): void
 {
  $this->paid_order(42);
  $other                 = $this->paid_order(44);
  $other->payment_method = 'bacs';
  $done                  = $this->paid_order(45);
  $done->remaining_refund = 0.0;

  $this->gateway->process_full_refund(42, 'refunded'); // No capability.
  Mobipaid_Test_State::$caps = array('edit_shop_orders');
  $this->gateway->process_full_refund(42, 'completed'); // Other target status.
  $this->gateway->process_full_refund(44, 'refunded'); // Other gateway.
  $this->gateway->process_full_refund(45, 'refunded'); // Already fully refunded.
  $this->gateway->process_full_refund(999, 'refunded'); // Unknown order.

  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);
 }

 // add_full_refund_notes

 public function test_note_is_added_when_payment_was_larger_than_order(): void
 {
  $order = $this->paid_order();
  $this->queue_http(200, array('payment' => array('amount' => '30.00')));

  $this->gateway->add_full_refund_notes(42, 'processing', 'refunded');

  $this->assertSame('https://test.mobipaid.io/v2/payments/PAY123', Mobipaid_Test_State::$http_calls[0]['url']);
  $this->assertStringContainsString('tax/tip', $order->notes[0]);
 }

 public function test_no_note_when_payment_equals_order_or_api_fails(): void
 {
  $order = $this->paid_order();
  $this->queue_http(200, array('payment' => array('amount' => '25.50')));
  $this->queue_http(404, array('payment' => array('amount' => '99')));
  $this->queue_http(200, array('payment' => array('amount' => 'n/a')));

  $this->gateway->add_full_refund_notes(42, 'completed', 'refunded');
  $this->gateway->add_full_refund_notes(42, 'completed', 'refunded');
  $this->gateway->add_full_refund_notes(42, 'completed', 'refunded');

  $this->assertSame(array(), $order->notes);
 }

 public function test_notes_are_skipped_for_other_transitions_and_orders(): void
 {
  $other                 = $this->paid_order(44);
  $other->payment_method = 'bacs';

  $this->gateway->add_full_refund_notes(42, 'pending', 'refunded');
  $this->gateway->add_full_refund_notes(42, 'processing', 'completed');
  $this->gateway->add_full_refund_notes(44, 'processing', 'refunded');
  $this->gateway->add_full_refund_notes(999, 'processing', 'refunded');

  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);
 }

 public function test_unpaid_order_cannot_be_set_to_refunded(): void
 {
  Mobipaid_Test_State::$caps = array('edit_shop_orders');
  $this->paid_order(42, 'pending')->update_meta_data('_mobipaid_payment_id', '');

  try {
   $this->gateway->process_full_refund(42, 'refunded');
   $this->fail('Expected a redirect.');
  } catch (Mobipaid_Test_Redirect $redirect) {
   $this->assertStringContainsString('id=42', $redirect->location);
  }

  $this->assertSame(array('Refund Failed: No successful Mobipaid payment was found to refund for this order.'), Mobipaid_Test_WC::$meta_box_errors);
  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);
 }

 public function test_paid_order_is_refunded_from_any_status(): void
 {
  Mobipaid_Test_State::$caps = array('edit_shop_orders');
  foreach (array('on-hold', 'cancelled') as $index => $status) {
   $order = $this->paid_order(50 + $index, $status);
   $this->queue_http(200, array('status' => 'refund'));

   $this->gateway->process_full_refund(50 + $index, 'refunded');

   $this->assertCount($index + 1, Mobipaid_Test_State::$http_calls, $status);
   $this->assertSame(array('Mobipaid full refund successfull.'), $order->notes);
  }
 }

 public function test_failed_refunds_are_logged_even_when_logging_is_disabled(): void
 {
  $this->paid_order();
  $this->queue_http(400, array('error_message' => 'Too late'));

  $this->assertSame('Refund Failed: Too late', $this->gateway->process_refund(42, 5)->get_error_message());
  $this->assertSame('warning', Mobipaid_Test_WC::$logs[0][0]);
 }

 public function test_no_payment_lookup_for_an_order_without_payment(): void
 {
  $this->paid_order()->update_meta_data('_mobipaid_payment_id', '');

  $this->gateway->add_full_refund_notes(42, 'pending', 'refunded');

  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);
 }
}
