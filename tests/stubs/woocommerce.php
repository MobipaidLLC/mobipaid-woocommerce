<?php

/**
 * WooCommerce test doubles: gateway base class, orders, products, logger,
 * notices and the helper functions the plugin calls.
 *
 * @package Mobipaid\Tests
 */

// phpcs:ignoreFile

namespace Automattic\WooCommerce\Utilities {
 final class FeaturesUtil
 {
  public static array $declared = array();

  public static function declare_compatibility($feature, $file, $positive = true)
  {
   self::$declared[$feature] = $positive;
   return true;
  }
 }
}

namespace {

 final class Mobipaid_Test_WC
 {
  public static array $orders          = array();
  public static array $logs            = array();
  public static array $notices         = array();
  public static array $settings_errors = array();
  public static array $meta_box_errors = array();
  public static array $restocks        = array();
  public static ?string $endpoint      = null;
  public static array $gateways        = array();
  public static bool $has_gateways     = true;
  public static int $logger_instances  = 0;

  public static function reset(): void
  {
   self::$orders           = array();
   self::$logs             = array();
   self::$notices          = array();
   self::$settings_errors  = array();
   self::$meta_box_errors  = array();
   self::$restocks         = array();
   self::$endpoint         = null;
   self::$gateways         = array();
   self::$has_gateways     = true;
   self::$logger_instances = 0;
  }

  public static function add_order(WC_Order $order): WC_Order
  {
   self::$orders[$order->get_id()] = $order;
   return $order;
  }

  public static function log_text(): string
  {
   return implode("\n", array_column(self::$logs, 1));
  }
 }

 final class Mobipaid_Test_Logger
 {
  public function __construct()
  {
   Mobipaid_Test_WC::$logger_instances++;
  }

  public function log($level, $message, $context = array())
  {
   Mobipaid_Test_WC::$logs[] = array($level, $message, $context);
  }
 }

 final class Mobipaid_Test_Gateway_Registry
 {
  public function payment_gateways()
  {
   return Mobipaid_Test_WC::$gateways;
  }
 }

 final class Mobipaid_Test_WooCommerce
 {
  public function payment_gateways()
  {
   return Mobipaid_Test_WC::$has_gateways ? new Mobipaid_Test_Gateway_Registry() : null;
  }
 }

 function WC()
 {
  return new Mobipaid_Test_WooCommerce();
 }

 class WC_Payment_Gateway
 {
  public $id;
  public $title;
  public $description;
  public $method_title;
  public $method_description;
  public $icon;
  public $supports    = array('products');
  public $form_fields = array();
  public $settings    = array();
  public $enabled     = 'no';

  public function init_settings()
  {
   $this->settings = (array) get_option('woocommerce_' . $this->id . '_settings', array());
   $this->enabled  = $this->settings['enabled'] ?? 'no';
  }

  public function get_option($key, $empty_value = null)
  {
   return $this->settings[$key] ?? ($this->form_fields[$key]['default'] ?? '');
  }
  public function is_available()
  {
   return 'yes' === $this->enabled;
  }
  public function process_admin_options()
  {
   return true;
  }
  public function get_form_fields()
  {
   return $this->form_fields;
  }
  public function get_field_type($field)
  {
   return empty($field['type']) ? 'text' : $field['type'];
  }
  // The real method prints the saved value and the placeholder the same way.
  public function generate_password_html($key, $data)
  {
   return '<input type="password" value="' . esc_attr($this->get_option($key)) . '" placeholder="' . esc_attr($data['placeholder'] ?? '') . '">';
  }
  public function get_option_key()
  {
   return 'woocommerce_' . $this->id . '_settings';
  }
  public function get_post_data()
  {
   return $_POST;
  }
  // Same lookup order as WC_Settings_API: validate_{key}_field, then the field type.
  public function get_field_value($key, $field, $post_data = array())
  {
   $value = $post_data['woocommerce_' . $this->id . '_' . $key] ?? null;
   if (method_exists($this, 'validate_' . $key . '_field')) {
    return $this->{'validate_' . $key . '_field'}($key, $value);
   }
   if ('checkbox' === $this->get_field_type($field)) {
    return null === $value ? 'no' : 'yes';
   }
   return null === $value ? '' : sanitize_text_field(wp_unslash($value));
  }
  public function get_return_url($order = null)
  {
   return 'https://shop.test/checkout/order-received/' . ($order ? $order->get_id() : 0) . '/';
  }
 }

 final class WC_Admin_Settings
 {
  public static function add_error($text)
  {
   Mobipaid_Test_WC::$settings_errors[] = $text;
  }
 }

 final class WC_Admin_Meta_Boxes
 {
  public static function add_error($text)
  {
   Mobipaid_Test_WC::$meta_box_errors[] = $text;
  }
 }

 class WC_Product
 {
  public string $sku;
  public bool $virtual;
  public string $type;

  public function __construct(string $sku = 'SKU-1', bool $virtual = false, string $type = 'simple')
  {
   $this->sku     = $sku;
   $this->virtual = $virtual;
   $this->type    = $type;
  }

  public function get_sku()
  {
   return $this->sku;
  }
  public function is_virtual()
  {
   return $this->virtual;
  }
  public function get_type()
  {
   return $this->type;
  }
 }

 class WC_Order_Item_Product
 {
  public string $name;
  public int $quantity;
  public $product;
  public float $total;
  public float $tax;

  public function __construct(string $name = 'Item', int $quantity = 1, $product = null, float $total = 10.0, float $tax = 0.0)
  {
   $this->name     = $name;
   $this->quantity = $quantity;
   $this->product  = $product;
   $this->total    = $total;
   $this->tax      = $tax;
  }

  public function get_name()
  {
   return $this->name;
  }
  public function get_quantity()
  {
   return $this->quantity;
  }
  public function get_product()
  {
   return $this->product;
  }
 }

 /** An order item without get_product(), such as a fee line. */
 class WC_Order_Item_Fee
 {
  public float $total = 2.0;
  public float $tax   = 0.0;

  public function get_name()
  {
   return 'Fee';
  }
  public function get_quantity()
  {
   return 1;
  }
 }

 class WC_Order
 {
  public string $status         = 'pending';
  public array $meta            = array();
  public array $notes           = array();
  public array $items           = array();
  public array $refunded_qty    = array();
  public string $payment_method = 'mobipaid';
  public string $transaction_id = '';
  public string $created_via    = 'checkout';
  public float $remaining_refund;
  public $paid_with;
  public int $saves = 0;
  public bool $fail_updates = false;
  private int $id;
  private $total;
  private string $currency;

  public function __construct(int $id = 42, $total = '25.50', string $currency = 'USD', ?array $items = null)
  {
   $this->id               = $id;
   $this->total            = $total;
   $this->currency         = $currency;
   $this->items            = $items ?? array(1 => new WC_Order_Item_Product('Item', 1, new WC_Product()));
   $this->remaining_refund = (float) $total;
  }

  public function get_id()
  {
   return $this->id;
  }
  public function get_order_number()
  {
   return (string) $this->id;
  }
  public function get_total()
  {
   return $this->total;
  }
  public function get_currency()
  {
   return $this->currency;
  }
  public function get_billing_email()
  {
   return 'buyer@example.test';
  }
  public function get_payment_method()
  {
   return $this->payment_method;
  }
  public function set_payment_method($method)
  {
   $this->payment_method = $method;
  }
  public function get_transaction_id()
  {
   return $this->transaction_id;
  }
  public function set_transaction_id($id)
  {
   $this->transaction_id = $id;
  }
  public function get_created_via()
  {
   return $this->created_via;
  }
  public function get_meta($key, $single = true)
  {
   return $this->meta[$key] ?? '';
  }
  public function update_meta_data($key, $value)
  {
   $this->meta[$key] = $value;
  }
  public function save()
  {
   $this->saves++;
   return $this->id;
  }
  public function get_status()
  {
   return $this->status;
  }
  public function has_status($status)
  {
   return in_array($this->status, (array) $status, true);
  }
  public function is_paid()
  {
   return $this->has_status(array('processing', 'completed'));
  }
  // Like WooCommerce 11.4: false when the order could not be saved.
  public function update_status($status, $note = '')
  {
   if ($this->fail_updates) {
    return false;
   }
   $this->status = $status;
   $this->notes[] = $note;
   return true;
  }
  public function add_order_note($note)
  {
   $this->notes[] = $note;
  }
  public function payment_complete($transaction_id = '')
  {
   $this->status = 'processing';
   $this->paid_with = $transaction_id;
  }
  public function get_items()
  {
   return $this->items;
  }
  public function get_item_total($item, $inc_tax = false)
  {
   return $item->total + ($inc_tax ? $item->tax : 0.0);
  }
  public function get_remaining_refund_amount()
  {
   return $this->remaining_refund;
  }
  public function get_qty_refunded_for_item($item_id)
  {
   return $this->refunded_qty[$item_id] ?? 0;
  }
  public function get_edit_order_url()
  {
   return 'https://shop.test/wp-admin/admin.php?page=wc-orders&action=edit&id=' . $this->id;
  }
  public function get_view_order_url()
  {
   return 'https://shop.test/my-account/view-order/' . $this->id . '/';
  }
 }

 function wc_get_order($id)
 {
  return Mobipaid_Test_WC::$orders[(int) $id] ?? false;
 }

 function wc_get_orders($args)
 {
  $ids = array();
  foreach (Mobipaid_Test_WC::$orders as $order) {
   if ($order->get_transaction_id() === ($args['transaction_id'] ?? null)) {
    $ids[] = $order->get_id();
   }
  }

  return array_slice($ids, 0, $args['limit'] ?? 10);
 }

 function wc_get_logger()
 {
  return new Mobipaid_Test_Logger();
 }
 function wc_get_price_decimals()
 {
  return 2;
 }
 function wc_get_checkout_url()
 {
  return 'https://shop.test/checkout/';
 }
 function wc_add_notice($message, $type = 'success')
 {
  Mobipaid_Test_WC::$notices[] = array($type, $message);
 }
 function is_wc_endpoint_url($endpoint = false)
 {
  return $endpoint === Mobipaid_Test_WC::$endpoint;
 }

 function wc_restock_refunded_items($order, $items)
 {
  Mobipaid_Test_WC::$restocks[] = array($order->get_id(), $items);
 }

 function wc_get_template($template_name, $args = array(), $template_path = '', $default_path = '')
 {
  extract($args); // phpcs:ignore
  include $default_path . $template_name;
 }

 /** Store currency, set per test through Mobipaid_Test_State::$currency. */
 function get_woocommerce_currency()
 {
  return Mobipaid_Test_State::$currency;
 }
}
