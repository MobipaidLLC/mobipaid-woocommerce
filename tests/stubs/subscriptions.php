<?php

/**
 * WooCommerce Subscriptions test doubles.
 *
 * Loaded only by tests that need the extension active, so other tests can
 * run in a separate process without it.
 *
 * @package Mobipaid\Tests
 */

// phpcs:ignoreFile

final class Mobipaid_Test_WCS
{
 public static array $subscriptions      = array();
 public static array $contains           = array();
 public static array $renewal_orders     = array();
 public static array $expired            = array();
 public static array $created_renewals   = array();
 public static $renewal_factory          = null;

 public static function reset(): void
 {
  self::$subscriptions    = array();
  self::$contains         = array();
  self::$renewal_orders   = array();
  self::$expired          = array();
  self::$created_renewals = array();
  self::$renewal_factory  = null;
 }
}

class WC_Subscription extends WC_Order
{
 public string $status    = 'active';
 public string $period    = 'month';
 public int $interval     = 1;
 public int $end_time     = 0;

 public function get_billing_period()
 {
  return $this->period;
 }
 public function get_billing_interval()
 {
  return $this->interval;
 }
 public function get_time($type)
 {
  return 'end' === $type ? $this->end_time : 0;
 }
}

final class WC_Subscriptions_Manager
{
 public static function expire_subscriptions_for_order($order)
 {
  Mobipaid_Test_WCS::$expired[] = $order->get_id();
 }
}

function wcs_order_contains_subscription($order_id)
{
 return in_array((int) $order_id, Mobipaid_Test_WCS::$contains, true);
}
function wcs_order_contains_renewal($order_id)
{
 return in_array((int) $order_id, Mobipaid_Test_WCS::$renewal_orders, true);
}

function wcs_is_subscription($order)
{
 return $order instanceof WC_Subscription
  || (is_numeric($order) && wc_get_order($order) instanceof WC_Subscription);
}

function wcs_get_subscriptions_for_order($order, $args = array())
{
 return Mobipaid_Test_WCS::$subscriptions;
}

function wcs_create_renewal_order($subscription)
{
 if (null !== Mobipaid_Test_WCS::$renewal_factory) {
  return (Mobipaid_Test_WCS::$renewal_factory)($subscription);
 }

 $order = new WC_Order(1000 + count(Mobipaid_Test_WCS::$created_renewals), $subscription->get_total(), $subscription->get_currency());
 Mobipaid_Test_WC::add_order($order);
 Mobipaid_Test_WCS::$created_renewals[] = $order;

 return $order;
}
