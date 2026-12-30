<?php

/**
 * Mobipaid security helpers.
 *
 * Token signing, input validation, amount checks, secret masking, log redaction
 * and a failure rate limiter, kept in one class so they are easy to review and test.
 *
 * @package Mobipaid
 * @since   1.1.5
 */

defined('ABSPATH') || exit; // Exit if accessed directly.

/**
 * Framework-free security functions used by every Mobipaid security decision.
 *
 * All methods are static and side-effect free, except the rate limiter,
 * which stores failure counts in WordPress transients.
 *
 * @since 1.1.5
 */
final class Mobipaid_Security
{

 /**
  * Text written in place of a redacted value.
  */
 public const REDACTED = '[REDACTED]';

 /**
  * Webhook token version stored on new orders (HMAC-SHA256).
  * Orders without it were created by 1.1.4 or earlier and use the MD5 token.
  */
 public const TOKEN_VERSION = 2;

 /**
  * Normalised key names whose values are always redacted.
  * Keys are lower-cased and stripped of non-alphanumerics before matching.
  */
 private const SENSITIVE_KEYS_EXACT = array(
  'pan',
  'pin',
  'accesskey',
  'apikey',
  'expiry',
  'expirydate',
  'expmonth',
  'expyear',
  'trackdata',
  'telephone',
  'fax',
 );

 /**
  * Key fragments that mark a key as sensitive wherever they appear in it.
  */
 private const SENSITIVE_KEY_FRAGMENTS = array(
  'token',
  'secret',
  'password',
  'authorization',
  'cookie',
  'cardnumber',
  'cvv',
  'cvc',
  'email',
  'phone',
  'address',
  'firstname',
  'lastname',
 );

 /**
  * Build the webhook token sent to Mobipaid in the response URL.
  *
  * HMAC-SHA256 keyed with the per-order secret, so the token cannot be forged
  * without the secret and is not open to length-extension attacks.
  *
  * @param int    $order_id       Order ID.
  * @param string $currency       Order currency (ISO 4217).
  * @param string $transaction_id Mobipaid reference stored on the order.
  * @param string $secret_key     Per-order random secret.
  *
  * @return string 64 character lowercase hex digest.
  */
 public static function webhook_token(int $order_id, string $currency, string $transaction_id, string $secret_key): string
 {
  return hash_hmac('sha256', $order_id . '|' . $currency . '|' . $transaction_id, $secret_key);
 }

 /**
  * Build the MD5 webhook token used by version 1.1.4 and earlier.
  *
  * Only used to verify webhooks for orders created before the upgrade,
  * whose payment links already carry this token.
  *
  * @param int    $order_id       Order ID.
  * @param string $currency       Order currency (ISO 4217).
  * @param string $transaction_id Mobipaid reference stored on the order.
  * @param string $secret_key     Per-order random secret.
  *
  * @return string 32 character lowercase hex digest.
  */
 public static function legacy_webhook_token(int $order_id, string $currency, string $transaction_id, string $secret_key): string
 {
  return md5($order_id . $currency . $transaction_id . $secret_key);
 }

 /**
  * Compare a received token with the expected tokens in constant time.
  *
  * Every candidate is compared, so the response time does not reveal
  * which candidate matched or how many characters were correct.
  *
  * @param string   $provided   Token received in the request.
  * @param string[] $candidates Expected tokens; empty values never match.
  *
  * @return bool True when the token matches one candidate.
  */
 public static function verify_webhook_token(string $provided, array $candidates): bool
 {
  if ('' === $provided) {
   return false;
  }

  $is_valid = false;
  foreach ($candidates as $candidate) {
   if (is_string($candidate) && '' !== $candidate && hash_equals($candidate, $provided)) {
    $is_valid = true;
   }
  }

  return $is_valid;
 }

 /**
  * Check the shape of a webhook token.
  *
  * Accepts a 32 character (legacy MD5) or 64 character (HMAC-SHA256)
  * lowercase hex string and nothing else.
  *
  * @param mixed $token Token value.
  *
  * @return bool True when the token is well formed.
  */
 public static function is_well_formed_token(mixed $token): bool
 {
  return is_string($token) && 1 === preg_match('/^(?:[a-f0-9]{32}|[a-f0-9]{64})$/D', $token);
 }

 /**
  * Check a Mobipaid payment ID before it is used in an API URL path.
  *
  * Allows letters, digits, dot, underscore and dash only, which blocks path
  * traversal and request smuggling to the API host when the ID comes from a webhook.
  *
  * @param mixed $payment_id Payment ID.
  *
  * @return bool True when the payment ID is safe to use.
  */
 public static function is_valid_payment_id(mixed $payment_id): bool
 {
  if (is_int($payment_id)) {
   $payment_id = (string) $payment_id;
  }

  return is_string($payment_id) && 1 === preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $payment_id);
 }

 /**
  * Compare two monetary amounts in minor units.
  *
  * Both amounts are rounded to the currency precision first,
  * so float noise such as 25.499999 still matches 25.50.
  *
  * @param mixed $amount_a First amount.
  * @param mixed $amount_b Second amount.
  * @param int   $decimals Currency decimals, e.g. 2 for USD and 0 for JPY.
  *
  * @return bool True when both amounts are numeric and equal.
  */
 public static function amounts_match(mixed $amount_a, mixed $amount_b, int $decimals = 2): bool
 {
  if (! is_numeric($amount_a) || ! is_numeric($amount_b)) {
   return false;
  }

  $factor = 10 ** max(0, $decimals);

  return (int) round((float) $amount_a * $factor) === (int) round((float) $amount_b * $factor);
 }

 /**
  * Check that an access key is safe to send in an HTTP header.
  *
  * Allows 8 to 512 letters, digits, dots, underscores and dashes,
  * which rules out header injection through line breaks.
  *
  * @param mixed $access_key Access key.
  *
  * @return bool True when the access key is well formed.
  */
 public static function is_valid_access_key(mixed $access_key): bool
 {
  return is_string($access_key) && 1 === preg_match('/^[A-Za-z0-9._-]{8,512}$/D', $access_key);
 }

 /**
  * Read the environment from the access key prefix.
  *
  * Mobipaid prefixes sandbox keys with mp_test_ and production keys
  * with mp_live_; any other prefix is reported as unknown.
  *
  * @param string $access_key Access key.
  *
  * @return string|null 'test', 'live', or null when the prefix is unknown.
  */
 public static function access_key_mode(string $access_key): ?string
 {
  if (str_starts_with($access_key, 'mp_test_')) {
   return 'test';
  }

  if (str_starts_with($access_key, 'mp_live_')) {
   return 'live';
  }

  return null;
 }

 /**
  * Tell whether a URL is a safe https address to send a customer to.
  *
  * Requires https and a host, and refuses login details in the URL,
  * which could disguise the real destination.
  *
  * @param mixed $url URL returned by the Mobipaid API.
  *
  * @return bool True when the customer may be redirected to it.
  */
 public static function is_https_url(mixed $url): bool
 {
  if (! is_string($url) || strlen($url) > 2048) {
   return false;
  }

  $parts = wp_parse_url($url);

  return is_array($parts)
   && 'https' === strtolower($parts['scheme'] ?? '')
   && '' !== ($parts['host'] ?? '')
   && ! isset($parts['user']);
 }

 /**
  * Turn a message from Mobipaid into short plain text.
  *
  * Removes HTML and line breaks and keeps at most 255 characters,
  * so the text is safe in order notes, notices and logs.
  *
  * @param mixed $message Message from the API or a webhook.
  *
  * @return string Plain text; empty when the value is not a string or number.
  */
 public static function plain_text(mixed $message): string
 {
  return is_scalar($message) ? mb_substr(sanitize_text_field((string) $message), 0, 255) : '';
 }

 /**
  * Mask a secret for display or logging.
  *
  * Keeps the known mp_test_ or mp_live_ prefix and the last 4 characters;
  * secrets of 8 characters or fewer are masked completely.
  *
  * @param string $secret Secret value.
  *
  * @return string Masked secret, or an empty string for an empty secret.
  */
 public static function mask_secret(string $secret): string
 {
  if ('' === $secret) {
   return '';
  }

  if (strlen($secret) <= 8) {
   return '****';
  }

  $mode   = self::access_key_mode($secret);
  $prefix = null === $mode ? '' : 'mp_' . $mode . '_';

  return $prefix . '****' . substr($secret, -4);
 }

 /**
  * Remove secrets, personal data and cardholder data before logging.
  *
  * Arrays, objects and JSON strings are walked recursively and sensitive keys replaced;
  * in free text, card numbers keep their last 4 digits and tokens are removed.
  *
  * @param mixed $data Data to redact.
  *
  * @return mixed Redacted copy; objects are returned as arrays.
  */
 public static function redact(mixed $data): mixed
 {
  if (is_object($data)) {
   $data = get_object_vars($data);
  }

  if (is_array($data)) {
   $clean = array();
   foreach ($data as $key => $value) {
    $clean[$key] = (is_string($key) && self::is_sensitive_key($key)) ? self::REDACTED : self::redact($value);
   }
   return $clean;
  }

  if (! is_string($data)) {
   return $data;
  }

  $trimmed = ltrim($data);
  if ('' !== $trimmed && ('{' === $trimmed[0] || '[' === $trimmed[0])) {
   $decoded = json_decode($data, true);
   if (is_array($decoded)) {
    return self::redact($decoded);
   }
  }

  return self::redact_text($data);
 }

 /**
  * Tell whether a bucket has reached its failure limit.
  *
  * Used to slow down token guessing and credential stuffing
  * against the public webhook endpoint.
  *
  * @param string $bucket       Bucket name, e.g. 'webhook:' plus the client IP address.
  * @param int    $max_failures Failures allowed inside the window.
  *
  * @return bool True when the request must be refused.
  */
 public static function is_rate_limited(string $bucket, int $max_failures): bool
 {
  return (int) get_transient(self::rate_limit_key($bucket)) >= $max_failures;
 }

 /**
  * Record one failure for a bucket.
  *
  * Stored as a transient, so it uses the persistent object cache (Redis,
  * Memcached) when the site has one, and the options table otherwise.
  *
  * @param string $bucket         Bucket name.
  * @param int    $window_seconds Window length in seconds.
  *
  * @return void
  */
 public static function record_failure(string $bucket, int $window_seconds): void
 {
  $key = self::rate_limit_key($bucket);
  set_transient($key, (int) get_transient($key) + 1, $window_seconds);
 }

 /**
  * Get the client IP address from the TCP connection.
  *
  * Forwarded-for headers are ignored because clients can forge them; sites behind
  * a trusted proxy can map the real address with the `mobipaid_client_ip` filter.
  *
  * @return string Valid IP address, or 'unknown'.
  */
 public static function client_ip(): string
 {
  $remote_addr = isset($_SERVER['REMOTE_ADDR']) ? (string) wp_unslash($_SERVER['REMOTE_ADDR']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by filter_var below.
  $ip          = filter_var($remote_addr, FILTER_VALIDATE_IP) ? $remote_addr : 'unknown';

  $filtered = apply_filters('mobipaid_client_ip', $ip);

  return (is_string($filtered) && filter_var($filtered, FILTER_VALIDATE_IP)) ? $filtered : $ip;
 }

 /**
  * Build the transient key for a rate limit bucket.
  *
  * The bucket name is hashed so any input gives a short key
  * that fits the 172 character transient name limit.
  *
  * @param string $bucket Bucket name.
  *
  * @return string Transient key.
  */
 private static function rate_limit_key(string $bucket): string
 {
  return 'mobipaid_rl_' . md5($bucket);
 }

 /**
  * Tell whether an array key names a sensitive value.
  *
  * The key is lower-cased and stripped of non-alphanumerics, so
  * access_key, Access-Key and accessKey are all matched.
  *
  * @param string $key Array key.
  *
  * @return bool True when the value must be redacted.
  */
 private static function is_sensitive_key(string $key): bool
 {
  $normalised = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $key));

  if (in_array($normalised, self::SENSITIVE_KEYS_EXACT, true)) {
   return true;
  }

  foreach (self::SENSITIVE_KEY_FRAGMENTS as $fragment) {
   if (str_contains($normalised, $fragment)) {
    return true;
   }
  }

  return false;
 }

 /**
  * Redact secrets and card numbers inside free text.
  *
  * Card numbers (13 to 19 digits) keep their last 4 digits; webhook tokens,
  * Mobipaid access keys and bearer tokens are replaced completely.
  *
  * @param string $text Text to redact.
  *
  * @return string Redacted text.
  */
 private static function redact_text(string $text): string
 {
  $text = (string) preg_replace_callback(
   '/(?<!\d)(?:\d[ -]?){12,18}\d(?!\d)/',
   static function (array $match): string {
    $digits = (string) preg_replace('/\D/', '', $match[0]);
    return '[PAN ****' . substr($digits, -4) . ']';
   },
   $text
  );

  $patterns = array(
   '#(mp_token[=/])[^&/\s"\'<>]+#i'            => '$1' . self::REDACTED,
   '/\bmp_(live|test)_[A-Za-z0-9._-]+/'         => 'mp_$1_' . self::REDACTED,
   '/(Bearer\s+)[A-Za-z0-9._~+\/=-]+/i'         => '$1' . self::REDACTED,
  );

  return (string) preg_replace(array_keys($patterns), array_values($patterns), $text);
 }
}
