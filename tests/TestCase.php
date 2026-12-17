<?php

/**
 * Base test case: resets every double before each test.
 *
 * @package Mobipaid\Tests
 */

use PHPUnit\Framework\TestCase;

abstract class Mobipaid_TestCase extends TestCase
{
 /** Access key accepted by Mobipaid_Security::is_valid_access_key(). */
 protected const TEST_KEY = 'mp_test_abcdefgh1234';
 protected const LIVE_KEY = 'mp_live_abcdefgh1234';

 protected function setUp(): void
 {
  parent::setUp();
  Mobipaid_Test_State::reset();
  Mobipaid_API::configure(self::TEST_KEY, true);

  if (class_exists('Mobipaid_Test_WC', false)) {
   Mobipaid_Test_WC::reset();
   \Automattic\WooCommerce\Utilities\FeaturesUtil::$declared = array();
  }

  if (class_exists('Mobipaid_Test_WCS', false)) {
   Mobipaid_Test_WCS::reset();
  }
 }

 /** Load the WooCommerce doubles and the gateway class. */
 protected static function load_woocommerce(): void
 {
  require_once MOBIPAID_TESTS_DIR . '/stubs/woocommerce.php';
  require_once MOBIPAID_PLUGIN_DIR . '/includes/class-mobipaid.php';
 }

 /** Load the WooCommerce Subscriptions doubles. */
 protected static function load_subscriptions(): void
 {
  self::load_woocommerce();
  require_once MOBIPAID_TESTS_DIR . '/stubs/subscriptions.php';
 }

 /** Load the WooCommerce Blocks doubles. */
 protected static function load_blocks(): void
 {
  self::load_woocommerce();
  require_once MOBIPAID_TESTS_DIR . '/stubs/blocks.php';
 }

 /**
  * Save gateway settings the way WooCommerce stores them.
  *
  * @param array $settings Settings merged over enabled defaults.
  */
 protected function set_settings(array $settings = array()): void
 {
  Mobipaid_Test_State::$options['woocommerce_mobipaid_settings'] = array_merge(
   array(
    'enabled'        => 'yes',
    'sandbox'        => 'yes',
    'title'          => 'Mobipaid',
    'description'    => 'Pay with Mobipaid',
    'access_key'     => self::TEST_KEY,
    'enable_logging' => 'no',
   ),
   $settings
  );
 }

 /**
  * Queue an HTTP response for the next wp_remote_request() call.
  *
  * @param int   $code HTTP status.
  * @param mixed $body Array (JSON encoded) or raw string.
  */
 protected function queue_http(int $code, $body = array()): void
 {
  Mobipaid_Test_State::$http_queue[] = array(
   'response' => array('code' => $code),
   'body'     => is_string($body) ? $body : json_encode($body),
  );
 }

 /** Call a private or protected method. */
 protected function call(object $object, string $method, ...$args)
 {
  $reflection = new ReflectionMethod($object, $method);
  return $reflection->invoke($object, ...$args);
 }

 /** Capture what a callable prints. */
 protected function capture(callable $callable): string
 {
  ob_start();
  try {
   $callable();
  } finally {
   $output = (string) ob_get_clean();
  }
  return $output;
 }
}
