<?php

/**
 * WordPress core test doubles.
 *
 * Every function records what the plugin asked for in Mobipaid_Test_State,
 * and returns values a test can set there. Only the WordPress behaviour the
 * plugin relies on is modelled.
 *
 * @package Mobipaid\Tests
 */

// phpcs:ignoreFile

/**
 * Shared, resettable state for the doubles.
 */
final class Mobipaid_Test_State
{
 public static array $hooks          = array();
 public static array $boot_hooks     = array();
 public static array $filter_returns = array();
 public static array $options        = array();
 public static array $transients     = array();
 public static array $http_queue     = array();
 public static array $http_calls     = array();
 public static array $rest_routes    = array();
 public static array $scripts        = array();
 public static array $textdomains    = array();
 public static array $lifecycle      = array();
 public static array $caps           = array();
 public static array $view_order_ids = array();
 public static bool $logged_in       = true;
 public static bool $is_admin        = false;
 public static string $currency       = 'ZAR';

 public static function reset(): void
 {
  self::$hooks          = self::$boot_hooks;
  self::$filter_returns = array();
  self::$options        = array();
  self::$transients     = array();
  self::$http_queue     = array();
  self::$http_calls     = array();
  self::$rest_routes    = array();
  self::$scripts        = array();
  self::$textdomains    = array();
  self::$caps           = array();
  self::$view_order_ids = array();
  self::$logged_in      = true;
  self::$is_admin       = false;
  self::$currency       = 'ZAR';
  $_GET                 = array();
  $_SERVER['REMOTE_ADDR'] = '203.0.113.10';
 }

 /**
  * Callbacks registered for a hook, in registration order.
  *
  * @return array<int, array{0: callable, 1: int, 2: int}>
  */
 public static function callbacks(string $hook): array
 {
  return self::$hooks[$hook] ?? array();
 }
}

/** Thrown by wp_safe_redirect() so tests can stop where the plugin would exit. */
final class Mobipaid_Test_Redirect extends RuntimeException
{
 public string $location;

 public function __construct(string $location)
 {
  parent::__construct('Redirect to ' . $location);
  $this->location = $location;
 }
}

/** Thrown by wp_die(). */
final class Mobipaid_Test_Die extends RuntimeException
{
 public array $args;

 public function __construct(string $message, array $args)
 {
  parent::__construct($message);
  $this->args = $args;
 }
}

class WP_Error
{
 private string $code;
 private string $message;
 private $data;

 public function __construct($code = '', $message = '', $data = '')
 {
  $this->code    = (string) $code;
  $this->message = (string) $message;
  $this->data    = $data;
 }

 public function get_error_code()
 {
  return $this->code;
 }
 public function get_error_message()
 {
  return $this->message;
 }
 public function get_error_data()
 {
  return $this->data;
 }
}

class WP_REST_Server
{
 public const CREATABLE = 'POST';
}

class WP_REST_Request
{
 private array $params;
 private string $body;

 public function __construct(array $params = array(), string $body = '')
 {
  $this->params = $params;
  $this->body   = $body;
 }

 public function get_param($key)
 {
  return $this->params[$key] ?? null;
 }
 public function get_body()
 {
  return $this->body;
 }
}

class WP_REST_Response
{
 public $data;
 public int $status;

 public function __construct($data = null, $status = 200)
 {
  $this->data   = $data;
  $this->status = (int) $status;
 }

 public function get_status()
 {
  return $this->status;
 }
 public function get_data()
 {
  return $this->data;
 }
}

// i18n and escaping

function __($text, $domain = 'default')
{
 return $text;
}
function esc_html($text)
{
 return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}
function esc_attr($text)
{
 return esc_html($text);
}
function esc_html__($text, $domain = 'default')
{
 return esc_html($text);
}
function esc_html_e($text, $domain = 'default')
{
 echo esc_html($text);
}
function esc_url($url)
{
 return esc_html(esc_url_raw($url));
}
function esc_url_raw($url)
{
 return preg_match('#^https?://#i', (string) $url) ? (string) $url : '';
}

// hooks

function add_action($hook, $callback, $priority = 10, $accepted_args = 1)
{
 Mobipaid_Test_State::$hooks[$hook][] = array($callback, $priority, $accepted_args);
 return true;
}

function add_filter($hook, $callback, $priority = 10, $accepted_args = 1)
{
 return add_action($hook, $callback, $priority, $accepted_args);
}

function do_action($hook, ...$args)
{
 // No listeners in the tests.
}

function apply_filters($hook, $value, ...$args)
{
 if (array_key_exists($hook, Mobipaid_Test_State::$filter_returns)) {
  $override = Mobipaid_Test_State::$filter_returns[$hook];
  return is_callable($override) ? $override($value, ...$args) : $override;
 }

 return $value;
}

function register_activation_hook($file, $callback)
{
 Mobipaid_Test_State::$lifecycle['activation'] = $callback;
}
function register_uninstall_hook($file, $callback)
{
 Mobipaid_Test_State::$lifecycle['uninstall'] = $callback;
}
function __return_true()
{
 return true;
}

// plugin paths and URLs

function plugin_basename($file)
{
 return 'mobipaid/' . basename((string) $file);
}
function plugin_dir_path($file)
{
 return dirname((string) $file) . '/';
}
function plugins_url($path = '', $plugin = '')
{
 return 'https://shop.test/wp-content/plugins/mobipaid/' . ltrim((string) $path, '/');
}
function home_url($path = '')
{
 return 'https://shop.test' . (string) $path;
}
function admin_url($path = '')
{
 return 'https://shop.test/wp-admin/' . ltrim((string) $path, '/');
}
function rest_url($path = '')
{
 return 'https://shop.test/wp-json/' . ltrim((string) $path, '/');
}
function wp_parse_url($url, $component = -1)
{
 return parse_url((string) $url, $component);
}

function add_query_arg($args, $url)
{
 $parts = explode('?', (string) $url, 2);
 $query = array();
 if (isset($parts[1])) {
  parse_str($parts[1], $query);
 }

 return $parts[0] . '?' . http_build_query(array_merge($query, $args));
}

function load_plugin_textdomain($domain, $deprecated = false, $path = '')
{
 Mobipaid_Test_State::$textdomains[] = array($domain, $path);
 return true;
}

// options and transients

function get_option($key, $default = false)
{
 return Mobipaid_Test_State::$options[$key] ?? $default;
}
function update_option($key, $value, $autoload = null)
{
 Mobipaid_Test_State::$options[$key] = $value;
 return true;
}
function delete_option($key)
{
 unset(Mobipaid_Test_State::$options[$key]);
 return true;
}
function get_transient($key)
{
 return Mobipaid_Test_State::$transients[$key] ?? false;
}
function set_transient($key, $value, $expiration = 0)
{
 Mobipaid_Test_State::$transients[$key] = $value;
 return true;
}

// sanitizing

function wp_unslash($value)
{
 return is_string($value) ? stripslashes($value) : $value;
}
function sanitize_text_field($value)
{
 return trim(preg_replace('/\s+/', ' ', strip_tags((string) $value)));
}
function sanitize_key($value)
{
 return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $value));
}
function absint($value)
{
 return abs((int) $value);
}
function wp_strip_all_tags($value)
{
 return trim(strip_tags((string) $value));
}
function wp_json_encode($data, $options = 0, $depth = 512)
{
 return json_encode($data, $options, $depth);
}

// HTTP API

function is_wp_error($thing)
{
 return $thing instanceof WP_Error;
}

function wp_remote_request($url, $args = array())
{
 Mobipaid_Test_State::$http_calls[] = array('url' => $url, 'args' => $args);

 return array_shift(Mobipaid_Test_State::$http_queue) ?? new WP_Error('http_request_failed', 'No response queued');
}

function wp_remote_retrieve_body($response)
{
 return is_array($response) ? ($response['body'] ?? '') : '';
}
function wp_remote_retrieve_response_code($response)
{
 return is_array($response) ? ($response['response']['code'] ?? '') : '';
}

// REST, scripts, redirects

function register_rest_route($namespace, $route, $args)
{
 Mobipaid_Test_State::$rest_routes[$namespace . $route] = $args;
 return true;
}

function wp_register_script($handle, $src, $deps = array(), $ver = false, $args = array())
{
 Mobipaid_Test_State::$scripts[$handle] = compact('src', 'deps', 'ver', 'args');
 return true;
}

function wp_safe_redirect($location, $status = 302)
{
 throw new Mobipaid_Test_Redirect((string) $location);
}
function wp_die($message = '', $title = '', $args = array())
{
 throw new Mobipaid_Test_Die((string) $message, (array) $args);
}

// users and nonces

function is_admin()
{
 return Mobipaid_Test_State::$is_admin;
}
function is_user_logged_in()
{
 return Mobipaid_Test_State::$logged_in;
}
function wp_create_nonce($action = -1)
{
 return substr(md5('nonce|' . $action), 0, 10);
}
function wp_verify_nonce($nonce, $action = -1)
{
 return hash_equals(wp_create_nonce($action), (string) $nonce) ? 1 : false;
}

function current_user_can($capability, ...$args)
{
 if ('view_order' === $capability) {
  return in_array((int) ($args[0] ?? 0), Mobipaid_Test_State::$view_order_ids, true);
 }

 return in_array($capability, Mobipaid_Test_State::$caps, true);
}
