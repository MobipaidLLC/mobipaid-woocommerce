<?php

/**
 * WooCommerce Blocks test doubles.
 *
 * @package Mobipaid\Tests
 */

// phpcs:ignoreFile

namespace Automattic\WooCommerce\Blocks\Payments\Integrations {
 abstract class AbstractPaymentMethodType
 {
  protected $name = '';
  protected $settings = array();

  abstract public function initialize();

  public function get_name()
  {
   return $this->name;
  }
  public function get_setting($name, $default = '')
  {
   return $this->settings[$name] ?? $default;
  }
 }
}

namespace Automattic\WooCommerce\Blocks\Payments {
 final class PaymentMethodRegistry
 {
  public array $registered = array();

  public function register($integration)
  {
   $this->registered[] = $integration;
   return true;
  }
 }
}
