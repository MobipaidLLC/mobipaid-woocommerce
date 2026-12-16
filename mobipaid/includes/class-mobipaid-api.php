<?php

/**
 * Mobipaid REST API client.
 *
 * Sends payment link, payment, refund and subscription requests to the
 * Mobipaid API over the WordPress HTTP API.
 *
 * @package Mobipaid
 * @since   1.0.0
 */

defined('ABSPATH') || exit; // Exit if accessed directly.

/**
 * Static client for the Mobipaid REST API.
 *
 * Calls only the fixed Mobipaid hosts over verified TLS 1.2+, never follows redirects,
 * and retries only idempotent GET requests; every call returns the same array shape.
 *
 * @since 1.0.0
 */
class Mobipaid_API
{

 /**
  * Hosts this client is allowed to call; any other host is refused (SSRF protection).
  */
 public const ALLOWED_HOSTS = array('live.mobipaid.io', 'test.mobipaid.io');

 /**
  * Request timeout in seconds, kept below the usual PHP max_execution_time
  * so a slow upstream cannot tie up PHP workers.
  */
 public const TIMEOUT = 30;

 /**
  * Maximum attempts for idempotent GET requests; other methods are sent once.
  */
 public const MAX_GET_ATTEMPTS = 3;

 /**
  * Bearer access key used by the next requests, set by configure().
  */
 public static string $access_key = '';

 /**
  * Whether requests go to the sandbox host instead of the live host.
  */
 public static bool $is_test_mode = false;

 /**
  * Base URL of the live (production) API.
  */
 public static string $api_live_url = 'https://live.mobipaid.io/v2';

 /**
  * Base URL of the sandbox API.
  */
 public static string $api_test_url = 'https://test.mobipaid.io/v2';

 /**
  * Set the access key and environment used by the next requests.
  *
  * Non-string keys are stored as an empty string, which send_request()
  * then refuses, so a missing setting can never reach the API.
  *
  * @param mixed $access_key   Access key.
  * @param mixed $is_test_mode Whether to use the sandbox environment.
  *
  * @return void
  */
 public static function configure($access_key, $is_test_mode)
 {
  self::$access_key   = is_string($access_key) ? trim($access_key) : '';
  self::$is_test_mode = (bool) $is_test_mode;
 }

 /**
  * Get the API base URL for the configured environment.
  *
  * Returns the sandbox URL in test mode and the live URL otherwise;
  * endpoint paths are appended by the caller.
  *
  * @return string API base URL without a trailing slash.
  */
 public static function get_api_url()
 {
  return self::$is_test_mode ? self::$api_test_url : self::$api_live_url;
 }

 /**
  * Require TLS 1.2 or later for cURL requests to the Mobipaid API.
  *
  * Hooked to `http_api_curl` (PCI DSS 4.2.1: strong cryptography in transit);
  * requests to any other host are left untouched.
  *
  * @param resource|\CurlHandle $handle cURL handle.
  * @param array                $args   Request arguments.
  * @param string               $url    Request URL.
  *
  * @return void
  */
 public static function enforce_tls($handle, $args, $url)
 {
  if (! self::is_allowed_url((string) $url) || ! defined('CURL_SSLVERSION_TLSv1_2')) {
   return;
  }

  // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Only way to set a minimum TLS version through the WP HTTP API.
  curl_setopt($handle, CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_2);
 }

 /**
  * Send an HTTP request to the Mobipaid API.
  *
  * Refuses non-Mobipaid URLs and invalid keys, sends JSON with a bearer token,
  * and retries GET requests on network errors, 429 and 5xx with exponential backoff.
  *
  * @param string $url    API endpoint URL. Must be on an allowed Mobipaid host.
  * @param mixed  $body   Request body data.
  * @param string $method HTTP method (GET, POST, PUT, DELETE).
  *
  * @return array{response: array{code: int}, body: array} Status code (0 when the request did not complete) and decoded JSON body.
  */
 public static function send_request($url, $body = '', $method = 'GET')
 {
  $method = strtoupper((string) $method);

  if (! self::is_allowed_url((string) $url)) {
   return self::error_response('Refused to call a non-Mobipaid URL.');
  }

  if (! Mobipaid_Security::is_valid_access_key(self::$access_key)) {
   return self::error_response('Mobipaid access key is missing or invalid.');
  }

  $args = array(
   'method'      => $method,
   'timeout'     => (int) apply_filters('mobipaid_api_timeout', self::TIMEOUT),
   'redirection' => 0,
   'sslverify'   => true,
   'user-agent'  => 'Mobipaid-WooCommerce/' . MOBIPAID_PLUGIN_VERSION . '; ' . home_url('/'),
   'headers'     => array(
    'Authorization' => 'Bearer ' . self::$access_key,
    'Accept'        => 'application/json',
   ),
  );

  if ('GET' !== $method) {
   $args['headers']['Content-Type'] = 'application/json';
   $args['body']                    = ('' === $body) ? '' : wp_json_encode($body);
  }

  $attempts = ('GET' === $method) ? self::MAX_GET_ATTEMPTS : 1;
  $result   = null;

  for ($attempt = 1; $attempt <= $attempts; $attempt++) {
   $result = wp_remote_request($url, $args);

   if (! self::is_retryable($result) || $attempt === $attempts) {
    break;
   }

   // Exponential backoff: 0.25s, 0.5s.
   usleep((int) (250000 * (2 ** ($attempt - 1))));
  }

  if (is_wp_error($result)) {
   return self::error_response($result->get_error_message());
  }

  $decoded = json_decode((string) wp_remote_retrieve_body($result), true);

  return array(
   'response' => array('code' => (int) wp_remote_retrieve_response_code($result)),
   'body'     => is_array($decoded) ? $decoded : array(),
  );
 }

 /**
  * Create a hosted payment link for a one-time payment.
  *
  * Sent once (POST is never retried), so a slow response can never
  * create a second payment link for the same order.
  *
  * @param array $body Payment link request body.
  *
  * @return array{response: array{code: int}, body: array} Normalised response.
  */
 public static function generate_pos_link($body)
 {
  return self::send_request(self::get_api_url() . '/pos/generate-link', $body, 'POST');
 }

 /**
  * Get the merchant's POS link settings.
  *
  * Used when settings are saved to check that the access key works
  * and that a POS link exists for the account.
  *
  * @return array{response: array{code: int}, body: array} Normalised response.
  */
 public static function get_pos_link()
 {
  return self::send_request(self::get_api_url() . '/pos');
 }

 /**
  * Create the default POS link for the merchant account.
  *
  * Called when no POS link exists yet; accepts the given currencies
  * with tips, MOTO and the share button turned off.
  *
  * @param string[] $currencies Currencies the POS link accepts.
  *
  * @return array{response: array{code: int}, body: array} Normalised response.
  */
 public static function create_default_pos_link($currencies = array('ZAR', 'USD', 'EUR'))
 {
  $body = array(
   'currency'                 => array_values((array) $currencies),
   'auto_generate_ref_number' => 0,
   'ref_number_suffix'        => 1,
   'ref_number_prefix'        => 'MP',
   'tip_enabled'              => false,
   'moto_enabled'             => false,
   'share_button_enabled'     => false,
  );

  return self::send_request(self::get_api_url() . '/pos', $body, 'POST');
 }

 /**
  * Replace the merchant's POS link settings.
  *
  * PUT /pos resets every setting left out of the body, so build the
  * body with Mobipaid_Pos_Link::update_body().
  *
  * @param array $body Complete POS link settings.
  *
  * @return array{response: array{code: int}, body: array} Normalised response.
  */
 public static function update_pos_link($body)
 {
  return self::send_request(self::get_api_url() . '/pos', $body, 'PUT');
 }

 /**
  * Get the details of one payment.
  *
  * The payment ID is validated and URL-encoded before it is placed in the path;
  * an invalid ID is refused without calling the API.
  *
  * @param string $payment_id Mobipaid payment ID.
  *
  * @return array{response: array{code: int}, body: array} Normalised response.
  */
 public static function get_payment($payment_id)
 {
  if (! Mobipaid_Security::is_valid_payment_id($payment_id)) {
   return self::error_response('Invalid payment ID.');
  }

  return self::send_request(self::get_api_url() . '/payments/' . rawurlencode((string) $payment_id));
 }

 /**
  * Create a recurring payment request for a subscription order.
  *
  * Sent once (POST is never retried), so a slow response can never
  * create a second subscription for the same order.
  *
  * @param array $body Payment request body.
  *
  * @return array{response: array{code: int}, body: array} Normalised response.
  */
 public static function create_payment_request($body)
 {
  return self::send_request(self::get_api_url() . '/payment-requests', $body, 'POST');
 }

 /**
  * Cancel a recurring payment at Mobipaid.
  *
  * The payment ID is validated and URL-encoded before it is placed in the path;
  * an invalid ID is refused without calling the API.
  *
  * @param string $payment_id Mobipaid payment ID of the subscription.
  *
  * @return array{response: array{code: int}, body: array} Normalised response.
  */
 public static function cancel_subscription($payment_id)
 {
  if (! Mobipaid_Security::is_valid_payment_id($payment_id)) {
   return self::error_response('Invalid payment ID.');
  }

  return self::send_request(self::get_api_url() . '/payments/subscription/' . rawurlencode((string) $payment_id), '', 'DELETE');
 }

 /**
  * Refund all or part of a payment.
  *
  * Sent once (POST is never retried), so a timeout can never refund twice;
  * an invalid payment ID is refused without calling the API.
  *
  * @param string $payment_id Mobipaid payment ID.
  * @param array  $body       Refund request body (email and amount).
  *
  * @return array{response: array{code: int}, body: array} Normalised response.
  */
 public static function do_refund($payment_id, $body)
 {
  if (! Mobipaid_Security::is_valid_payment_id($payment_id)) {
   return self::error_response('Invalid payment ID.');
  }

  return self::send_request(self::get_api_url() . '/refunds/' . rawurlencode((string) $payment_id), $body, 'POST');
 }

 /**
  * Tell whether a URL is an HTTPS URL on an allowed Mobipaid host.
  *
  * URLs with user info or an explicit port are refused too,
  * so the bearer token can only ever be sent to Mobipaid.
  *
  * @param string $url URL to check.
  *
  * @return bool True when the URL may be called.
  */
 private static function is_allowed_url($url)
 {
  $parts = wp_parse_url($url);

  return is_array($parts)
   && isset($parts['scheme'], $parts['host'])
   && 'https' === strtolower($parts['scheme'])
   && in_array(strtolower($parts['host']), self::ALLOWED_HOSTS, true)
   && ! isset($parts['user'])
   && ! isset($parts['pass'])
   && ! isset($parts['port']);
 }

 /**
  * Tell whether a GET result is worth retrying.
  *
  * Network errors, 429 Too Many Requests and 5xx server errors are retried;
  * any other response is final.
  *
  * @param array|WP_Error $result Result of wp_remote_request().
  *
  * @return bool True when the request should be sent again.
  */
 private static function is_retryable($result)
 {
  if (is_wp_error($result)) {
   return true;
  }

  $code = (int) wp_remote_retrieve_response_code($result);

  return 429 === $code || $code >= 500;
 }

 /**
  * Build a normalised error response.
  *
  * Uses status code 0, so callers can tell a request that never
  * completed from an HTTP error returned by Mobipaid.
  *
  * @param string $message Error message.
  *
  * @return array{response: array{code: int}, body: array{message: string}}
  */
 private static function error_response($message)
 {
  return array(
   'response' => array('code' => 0),
   'body'     => array('message' => (string) $message),
  );
 }
}
