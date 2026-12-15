<?php

/**
 * Behaviour when WooCommerce, WooCommerce Blocks or WooCommerce
 * Subscriptions is not active.
 *
 * Each test runs in its own PHP process, because a class or function that
 * another test loaded cannot be unloaded.
 *
 * @package Mobipaid\Tests
 */

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WithoutExtensionsTest extends Mobipaid_TestCase
{
 public function test_init_does_nothing_without_woocommerce(): void
 {
  mobipaid_init();

  $this->assertSame(array(), Mobipaid_Test_State::callbacks('woocommerce_payment_gateways'));
  $this->assertFalse(class_exists('Mobipaid', false));
 }

 public function test_gateway_lookup_and_webhook_degrade_without_woocommerce(): void
 {
  $this->assertNull(mobipaid_get_gateway());

  $response = mobipaid_handle_response_url(new WP_REST_Request(array('order_id' => 1)));

  $this->assertInstanceOf(WP_Error::class, $response);
  $this->assertSame(array('status' => 503), $response->get_error_data());
 }

 public function test_compatibility_declaration_is_skipped_without_woocommerce(): void
 {
  $declare = Mobipaid_Test_State::callbacks('before_woocommerce_init')[0][0];
  $declare();

  $this->assertFalse(class_exists('Automattic\WooCommerce\Utilities\FeaturesUtil', false));
 }

 public function test_block_support_is_skipped_without_woocommerce_blocks(): void
 {
  mobipaid_gateway_block_support();

  $this->assertSame(array(), Mobipaid_Test_State::callbacks('woocommerce_blocks_payment_method_type_registration'));
  $this->assertFalse(class_exists('Mobipaid_Blocks_Support', false));
 }

 public function test_orders_are_never_subscriptions_without_woocommerce_subscriptions(): void
 {
  self::load_woocommerce();
  $this->set_settings();

  $this->assertFalse((new Mobipaid())->is_subscription(42));
 }
}
