<?php

/**
 * Mobipaid integration with the WooCommerce Blocks checkout.
 *
 * Registers the payment method script and passes it the public display data
 * it needs; the gateway itself still processes the payment.
 *
 * @package Mobipaid
 * @since   1.1.0
 */

defined('ABSPATH') || exit; // Exit if accessed directly.

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Mobipaid payment method type for the WooCommerce Blocks checkout.
 *
 * Mirrors the classic gateway: the same settings, the same availability rule
 * and the same supported features, exposed to the block checkout script.
 *
 * @since 1.1.0
 */
final class Mobipaid_Blocks_Support extends AbstractPaymentMethodType
{

 /**
  * Payment method ID; must match Mobipaid::ID and the name used in mobipaid-block.js.
  */
 protected $name = 'mobipaid';

 /**
  * Load the gateway settings saved by WooCommerce.
  *
  * Falls back to an empty array when the option is missing or corrupted,
  * so the payment method is then reported as inactive.
  *
  * @return void
  */
 public function initialize()
 {
  $settings       = get_option("woocommerce_{$this->name}_settings", array());
  $this->settings = is_array($settings) ? $settings : array();
 }

 /**
  * Tell whether the payment method can be offered at checkout.
  *
  * Mirrors Mobipaid::is_available(): the gateway must be enabled
  * and configured with a well-formed access key.
  *
  * @return bool True when the payment method is active.
  */
 public function is_active()
 {
  return 'yes' === ($this->settings['enabled'] ?? 'no')
   && class_exists('Mobipaid_Security')
   && Mobipaid_Security::is_valid_access_key((string) ($this->settings['access_key'] ?? ''));
 }

 /**
  * Register the block checkout script and return its handle.
  *
  * The script uses only WordPress and WooCommerce globals and is loaded
  * in the footer, versioned with the plugin version for cache busting.
  *
  * @return string[] Script handles.
  */
 public function get_payment_method_script_handles()
 {
  $handle = 'mobipaid-blocks-integration';

  wp_register_script(
   $handle,
   plugins_url('assets/js/mobipaid-block.js', MOBIPAID_PLUGIN_FILE),
   array(
    'wc-blocks-registry',
    'wc-settings',
    'wp-element',
    'wp-html-entities',
   ),
   MOBIPAID_PLUGIN_VERSION,
   true
  );

  return array($handle);
 }

 /**
  * Get the data passed to the block checkout script.
  *
  * Only public display data is exposed, stripped of HTML; settings such as
  * the access key are never sent to the browser.
  *
  * @return array{title: string, description: string, icon: string, supports: string[]} Script data.
  */
 public function get_payment_method_data()
 {
  return array(
   'title'       => wp_strip_all_tags((string) $this->get_setting('title')),
   'description' => wp_strip_all_tags((string) $this->get_setting('description')),
   'icon'        => esc_url_raw(plugins_url('assets/img/mp-logo.png', MOBIPAID_PLUGIN_FILE)),
   'supports'    => array('products', 'subscriptions', 'subscription_cancellation', 'refunds'),
  );
 }
}
