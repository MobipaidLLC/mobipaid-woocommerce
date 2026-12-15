<?php

/**
 * Plugin Name:          Mobipaid
 * Plugin URI:           https://github.com/MobipaidLLC/mobipaid-woocommerce
 * Description:          Receive payments using Mobipaid.
 * Version:              1.1.5
 * Requires at least:    6.5
 * Tested up to:         7.2
 * Requires PHP:         8.0
 * Requires Plugins:     woocommerce
 * WC requires at least: 7.1.0
 * WC tested up to:      10.3.5
 * Author:               Mobipaid
 * Author URI:           https://mobipaid.com
 * License:              GPL v3 or later
 * License URI:          https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:          mobipaid
 * Domain Path:          /languages
 *
 * @package Mobipaid
 */

defined('ABSPATH') || exit; // Exit if accessed directly.

/**
 * Plugin version, stored in the database on activation.
 */
define('MOBIPAID_PLUGIN_VERSION', '1.1.5');

/**
 * Absolute path of this main plugin file, used to build asset URLs.
 */
define('MOBIPAID_PLUGIN_FILE', __FILE__);

/**
 * REST namespace of the Mobipaid webhook endpoint.
 */
define('MOBIPAID_REST_NAMESPACE', 'woocommerce_mobipaid_api');

/**
 * REST route of the Mobipaid webhook endpoint, without the leading slash.
 */
define('MOBIPAID_REST_ROUTE', 'response_url');

register_activation_hook(__FILE__, 'mobipaid_activate_plugin');
register_uninstall_hook(__FILE__, 'mobipaid_uninstall_plugin');

add_action('before_woocommerce_init', 'mobipaid_declare_wc_compatibility');
add_action('plugins_loaded', 'mobipaid_init', 0);
add_action('init', 'mobipaid_load_textdomain');
add_action('rest_api_init', 'mobipaid_register_rest_routes');
add_action('woocommerce_blocks_loaded', 'mobipaid_gateway_block_support');
add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'mobipaid_plugin_links');

/**
 * Declare compatibility with WooCommerce features.
 *
 * Tells WooCommerce that the plugin supports High-Performance Order Storage
 * (custom order tables) and the Cart and Checkout blocks.
 *
 * @return void
 */
function mobipaid_declare_wc_compatibility()
{
 if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
  \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
  \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
 }
}

/**
 * Store the plugin version when the plugin is activated.
 *
 * update_option() creates the option when it is missing; autoload is off
 * because the version is only read during activation and upgrades.
 *
 * @return void
 */
function mobipaid_activate_plugin()
{
 update_option('mobipaid_plugin_version', MOBIPAID_PLUGIN_VERSION, false);
}

/**
 * Delete the plugin options when the plugin is uninstalled.
 *
 * Removes the stored version and the gateway settings, including the access key;
 * order meta is kept so past payments stay traceable.
 *
 * @return void
 */
function mobipaid_uninstall_plugin()
{
 delete_option('mobipaid_plugin_version');
 delete_option('woocommerce_mobipaid_settings');
}

/**
 * Load the gateway and add its WooCommerce hooks.
 *
 * Runs on plugins_loaded and does nothing without WooCommerce; hooks are added
 * here once, because WooCommerce may build the gateway more than once per request.
 *
 * @return void
 */
function mobipaid_init()
{
 if (! class_exists('WC_Payment_Gateway')) {
  return;
 }

 require_once __DIR__ . '/includes/class-mobipaid.php';
 add_filter('woocommerce_payment_gateways', 'mobipaid_add_gateway');

 add_action('woocommerce_order_edit_status', 'mobipaid_process_full_refund', 10, 2);
 add_action('woocommerce_order_status_changed', 'mobipaid_add_full_refund_notes', 10, 3);
 add_action('woocommerce_admin_order_data_after_order_details', 'mobipaid_render_cancel_subscription_admin');
 add_action('woocommerce_order_details_after_order_table', 'mobipaid_render_cancel_subscription_account');
 add_action('wp_loaded', 'mobipaid_maybe_cancel_subscription');
 add_action('http_api_curl', array('Mobipaid_API', 'enforce_tls'), 10, 3);
}

/**
 * Load the bundled translations.
 *
 * Hooked to `init`, because since WordPress 6.7 loading translations
 * earlier triggers a _doing_it_wrong() notice.
 *
 * @return void
 */
function mobipaid_load_textdomain()
{
 load_plugin_textdomain('mobipaid', false, dirname(plugin_basename(__FILE__)) . '/languages'); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Ships its own translations.
}

/**
 * Get the Mobipaid gateway instance.
 *
 * Reuses the instance registered with WooCommerce, so its settings are loaded
 * once per request; a new instance is created only when none is registered.
 *
 * @return Mobipaid|null Gateway, or null when WooCommerce or the gateway class is not loaded.
 */
function mobipaid_get_gateway()
{
 if (! class_exists('Mobipaid') || ! function_exists('WC')) {
  return null;
 }

 $gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();

 return (isset($gateways[Mobipaid::ID]) && $gateways[Mobipaid::ID] instanceof Mobipaid) ? $gateways[Mobipaid::ID] : new Mobipaid();
}

/**
 * Add Mobipaid to the WooCommerce payment gateways.
 *
 * Hooked to `woocommerce_payment_gateways`; WooCommerce builds the gateway
 * from the class name when it loads the payment gateways.
 *
 * @param string[] $methods Payment gateway class names.
 *
 * @return string[] Payment gateway class names, including Mobipaid.
 */
function mobipaid_add_gateway($methods)
{
 $methods[] = 'Mobipaid';
 return $methods;
}

/**
 * Refund the remaining amount when an admin sets an order to Refunded.
 *
 * Hooked to `woocommerce_order_edit_status`; the gateway checks the capability,
 * the payment method and the amount still refundable.
 *
 * @param int    $order_id  Order ID.
 * @param string $status_to New order status.
 *
 * @return void
 */
function mobipaid_process_full_refund($order_id, $status_to)
{
 $gateway = mobipaid_get_gateway();
 if ($gateway) {
  $gateway->process_full_refund($order_id, $status_to);
 }
}

/**
 * Add a note when the Mobipaid payment was larger than the refunded order.
 *
 * Hooked to `woocommerce_order_status_changed`; only status changes to
 * Refunded load the gateway, so other status changes stay cheap.
 *
 * @param int    $order_id    Order ID.
 * @param string $status_from Old order status.
 * @param string $status_to   New order status.
 *
 * @return void
 */
function mobipaid_add_full_refund_notes($order_id, $status_from, $status_to)
{
 if ('refunded' !== $status_to) {
  return;
 }

 $gateway = mobipaid_get_gateway();
 if ($gateway) {
  $gateway->add_full_refund_notes($order_id, $status_from, $status_to);
 }
}

/**
 * Render the cancel-subscription box on the admin order screen.
 *
 * Hooked to `woocommerce_admin_order_data_after_order_details`;
 * only orders paid with Mobipaid load the gateway.
 *
 * @param WC_Order $order Order being edited.
 *
 * @return void
 */
function mobipaid_render_cancel_subscription_admin($order)
{
 if ($order instanceof WC_Order && Mobipaid::ID === $order->get_payment_method()) {
  $gateway = mobipaid_get_gateway();
  if ($gateway) {
   $gateway->render_cancel_subscription_admin($order);
  }
 }
}

/**
 * Render the cancel-subscription box on My Account > View order.
 *
 * Hooked to `woocommerce_order_details_after_order_table`;
 * only orders paid with Mobipaid load the gateway.
 *
 * @param WC_Order $order Order being viewed.
 *
 * @return void
 */
function mobipaid_render_cancel_subscription_account($order)
{
 if ($order instanceof WC_Order && Mobipaid::ID === $order->get_payment_method()) {
  $gateway = mobipaid_get_gateway();
  if ($gateway) {
   $gateway->render_cancel_subscription_account($order);
  }
 }
}

/**
 * Handle the cancel-subscription link before any output is sent.
 *
 * Hooked to `wp_loaded`; a cheap query argument check comes first, so normal
 * requests never load the gateway, and the handler verifies nonce and capability.
 *
 * @return void
 */
function mobipaid_maybe_cancel_subscription()
{
 // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing only; the handler verifies the nonce and capability.
 $action = isset($_GET[Mobipaid::CANCEL_ACTION_ARG]) ? sanitize_key(wp_unslash($_GET[Mobipaid::CANCEL_ACTION_ARG])) : '';

 if (Mobipaid::CANCEL_ACTION === $action) {
  $gateway = mobipaid_get_gateway();
  if ($gateway) {
   $gateway->handle_cancel_subscription_request();
  }
 }
}

/**
 * Add a Settings link to the plugin row on the Plugins screen.
 *
 * The link opens WooCommerce > Settings > Payments > Mobipaid;
 * its URL and label are escaped on output.
 *
 * @param string[] $links Plugin action links.
 *
 * @return string[] Plugin action links, starting with Settings.
 */
function mobipaid_plugin_links($links)
{
 $settings_url = add_query_arg(
  array(
   'page'    => 'wc-settings',
   'tab'     => 'checkout',
   'section' => 'mobipaid',
  ),
  admin_url('admin.php')
 );

 $plugin_links = array(
  '<a href="' . esc_url($settings_url) . '">' . esc_html__('Settings', 'mobipaid') . '</a>',
 );

 return array_merge($plugin_links, $links);
}

/**
 * Register the Mobipaid webhook REST route.
 *
 * Public by design because Mobipaid calls it, so the per-order token is checked in
 * Mobipaid::handle_webhook(); the schema rejects malformed IDs and tokens first.
 *
 * @return void
 */
function mobipaid_register_rest_routes()
{
 register_rest_route(
  MOBIPAID_REST_NAMESPACE,
  '/' . MOBIPAID_REST_ROUTE,
  array(
   'methods'             => WP_REST_Server::CREATABLE,
   'callback'            => 'mobipaid_handle_response_url',
   'permission_callback' => '__return_true',
   'args'                => array(
    'order_id' => array(
     'description'       => 'WooCommerce order ID.',
     'type'              => 'integer',
     'minimum'           => 1,
     'required'          => true,
     'sanitize_callback' => 'absint',
    ),
    'mp_token' => array(
     'description' => 'Per-order webhook token.',
     'type'        => 'string',
     'pattern'     => '^(?:[a-f0-9]{32}|[a-f0-9]{64})$',
     'required'    => true,
    ),
   ),
  )
 );
}

/**
 * Handle the payment result webhook sent by Mobipaid.
 *
 * Passes the request to the gateway, which authenticates and processes it;
 * answers 503 when WooCommerce is not loaded, so Mobipaid retries later.
 *
 * @param WP_REST_Request $request REST request.
 *
 * @return WP_REST_Response|WP_Error Webhook response, or a 503 error without the gateway.
 */
function mobipaid_handle_response_url($request)
{
 $gateway = mobipaid_get_gateway();
 if (! $gateway) {
  return new WP_Error('mobipaid_unavailable', 'Service Unavailable', array('status' => 503));
 }

 return $gateway->handle_webhook($request);
}

/**
 * Load the WooCommerce Blocks checkout integration.
 *
 * Hooked to `woocommerce_blocks_loaded`; does nothing when WooCommerce Blocks
 * is not available, so the classic checkout keeps working on its own.
 *
 * @return void
 */
function mobipaid_gateway_block_support()
{
 if (! class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
  return;
 }

 require_once __DIR__ . '/includes/class-mobipaid-blocks-support.php';
 add_action('woocommerce_blocks_payment_method_type_registration', 'mobipaid_register_payment_method_type');
}

/**
 * Register the Mobipaid payment method type with WooCommerce Blocks.
 *
 * Hooked to `woocommerce_blocks_payment_method_type_registration`,
 * which runs only after mobipaid_gateway_block_support() loaded the class.
 *
 * @param Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $payment_method_registry Payment method registry.
 *
 * @return void
 */
function mobipaid_register_payment_method_type(Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $payment_method_registry)
{
 $payment_method_registry->register(new Mobipaid_Blocks_Support());
}
