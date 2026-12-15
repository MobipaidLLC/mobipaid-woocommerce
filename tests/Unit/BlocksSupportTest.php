<?php

/**
 * WooCommerce Blocks checkout integration.
 *
 * @package Mobipaid\Tests
 */

final class BlocksSupportTest extends Mobipaid_TestCase
{
 protected function setUp(): void
 {
  self::load_blocks();
  require_once MOBIPAID_PLUGIN_DIR . '/includes/class-mobipaid-blocks-support.php';
  parent::setUp();
 }

 private function integration(): Mobipaid_Blocks_Support
 {
  $integration = new Mobipaid_Blocks_Support();
  $integration->initialize();

  return $integration;
 }

 public function test_is_active_only_when_enabled_with_a_valid_key(): void
 {
  $this->set_settings();
  $this->assertTrue($this->integration()->is_active());
  $this->assertSame('mobipaid', $this->integration()->get_name());

  $this->set_settings(array('enabled' => 'no'));
  $this->assertFalse($this->integration()->is_active());

  $this->set_settings(array('access_key' => 'bad key!'));
  $this->assertFalse($this->integration()->is_active());
 }

 public function test_corrupt_or_missing_settings_are_treated_as_inactive(): void
 {
  Mobipaid_Test_State::$options['woocommerce_mobipaid_settings'] = 'corrupt';
  $this->assertFalse($this->integration()->is_active());

  unset(Mobipaid_Test_State::$options['woocommerce_mobipaid_settings']);
  $this->assertFalse($this->integration()->is_active());
 }

 public function test_registers_script_with_wordpress_dependencies_only(): void
 {
  $this->set_settings();

  $this->assertSame(array('mobipaid-blocks-integration'), $this->integration()->get_payment_method_script_handles());

  $script = Mobipaid_Test_State::$scripts['mobipaid-blocks-integration'];
  $this->assertSame('https://shop.test/wp-content/plugins/mobipaid/assets/js/mobipaid-block.js', $script['src']);
  $this->assertSame(array('wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities'), $script['deps']);
  $this->assertSame(MOBIPAID_PLUGIN_VERSION, $script['ver']);
  $this->assertTrue($script['args']);
 }

 public function test_client_data_is_plain_text_and_never_includes_the_access_key(): void
 {
  $this->set_settings(array('title' => '<img src=x onerror=alert(1)>Mobipaid', 'description' => '<script>x</script>Pay'));

  $data = $this->integration()->get_payment_method_data();

  $this->assertSame('Mobipaid', $data['title']);
  $this->assertSame('xPay', $data['description']);
  $this->assertSame('https://shop.test/wp-content/plugins/mobipaid/assets/img/mp-logo.png', $data['icon']);
  $this->assertSame(array('products', 'subscriptions', 'subscription_cancellation', 'refunds'), $data['supports']);
  $this->assertStringNotContainsString(self::TEST_KEY, json_encode($data));
 }
}
