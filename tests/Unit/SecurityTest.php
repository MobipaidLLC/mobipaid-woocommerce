<?php

/**
 * Tests for Mobipaid_Security.
 *
 * @package Mobipaid\Tests
 */

use PHPUnit\Framework\Attributes\DataProvider;

final class SecurityTest extends Mobipaid_TestCase
{
 // Webhook token.

 public function test_webhook_token_is_hmac_sha256_hex(): void
 {
  $token = Mobipaid_Security::webhook_token(42, 'USD', 'wc-42', 'secret');

  $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
  $this->assertSame(hash_hmac('sha256', '42|USD|wc-42', 'secret'), $token);
 }

 public function test_webhook_token_changes_when_any_input_changes(): void
 {
  $base = Mobipaid_Security::webhook_token(42, 'USD', 'wc-42', 'secret');

  $this->assertNotSame($base, Mobipaid_Security::webhook_token(43, 'USD', 'wc-42', 'secret'));
  $this->assertNotSame($base, Mobipaid_Security::webhook_token(42, 'EUR', 'wc-42', 'secret'));
  $this->assertNotSame($base, Mobipaid_Security::webhook_token(42, 'USD', 'wc-43', 'secret'));
  $this->assertNotSame($base, Mobipaid_Security::webhook_token(42, 'USD', 'wc-42', 'other'));
 }

 public function test_legacy_token_matches_v1_1_4_algorithm(): void
 {
  $this->assertSame(
   md5('42USDwc-42secret'),
   Mobipaid_Security::legacy_webhook_token(42, 'USD', 'wc-42', 'secret')
  );
 }

 public function test_verify_webhook_token_accepts_any_matching_candidate(): void
 {
  $this->assertTrue(Mobipaid_Security::verify_webhook_token('abc', array('zzz', 'abc')));
 }

 public function test_verify_webhook_token_rejects_mismatch_and_empty_values(): void
 {
  $this->assertFalse(Mobipaid_Security::verify_webhook_token('abc', array('zzz')));
  $this->assertFalse(Mobipaid_Security::verify_webhook_token('', array('')));
  $this->assertFalse(Mobipaid_Security::verify_webhook_token('abc', array()));
 }

 #[DataProvider('token_format_provider')]
 public function test_is_well_formed_token($token, bool $expected): void
 {
  $this->assertSame($expected, Mobipaid_Security::is_well_formed_token($token));
 }

 public static function token_format_provider(): array
 {
  return array(
   'md5 legacy'      => array(str_repeat('a', 32), true),
   'sha256'          => array(str_repeat('f', 64), true),
   'uppercase'       => array(str_repeat('A', 32), false),
   'wrong length'    => array(str_repeat('a', 40), false),
   'injection chars' => array(str_repeat('a', 31) . "'", false),
   'not a string'    => array(array('a'), false),
  );
 }

 // Payment identifier (used in API URL paths: SSRF / path traversal guard).

 #[DataProvider('payment_id_provider')]
 public function test_is_valid_payment_id($payment_id, bool $expected): void
 {
  $this->assertSame($expected, Mobipaid_Security::is_valid_payment_id($payment_id));
 }

 public static function payment_id_provider(): array
 {
  return array(
   'alnum'           => array('PAY123abc', true),
   'uuid'            => array('2f1c7a8e-5b1d-4c3e-9f2a-0e6d1b7c4a55', true),
   'underscore dot'  => array('mp_pay.01', true),
   'empty'           => array('', false),
   'path traversal'  => array('../../admin', false),
   'slash'           => array('a/b', false),
   'query injection' => array('a?x=1', false),
   'url'             => array('http://169.254.169.254/', false),
   'too long'        => array(str_repeat('a', 129), false),
   'integer'         => array(12345, true),
   'array'           => array(array('a'), false),
  );
 }

 // Amount comparison.

 public function test_amounts_match_at_currency_precision(): void
 {
  $this->assertTrue(Mobipaid_Security::amounts_match(10.1 + 0.2, '10.30', 2));
  $this->assertTrue(Mobipaid_Security::amounts_match('100', 100.0, 0));
 }

 public function test_amounts_do_not_match_when_one_minor_unit_differs(): void
 {
  $this->assertFalse(Mobipaid_Security::amounts_match('10.30', '10.31', 2));
  $this->assertFalse(Mobipaid_Security::amounts_match('abc', '0', 2));
 }

 // Access key.

 public function test_access_key_mode(): void
 {
  $this->assertSame('test', Mobipaid_Security::access_key_mode('mp_test_AbC123'));
  $this->assertSame('live', Mobipaid_Security::access_key_mode('mp_live_AbC123'));
  $this->assertNull(Mobipaid_Security::access_key_mode('sk_live_AbC123'));
 }

 public function test_is_valid_access_key_rejects_unsafe_characters(): void
 {
  $this->assertTrue(Mobipaid_Security::is_valid_access_key('mp_live_AbC-123.x_y'));
  $this->assertFalse(Mobipaid_Security::is_valid_access_key("mp_live_abc\r\nX-Injected: 1"));
  $this->assertFalse(Mobipaid_Security::is_valid_access_key('mp_live_<script>'));
  $this->assertFalse(Mobipaid_Security::is_valid_access_key(''));
  $this->assertFalse(Mobipaid_Security::is_valid_access_key(str_repeat('a', 513)));
 }

 public function test_mask_secret_keeps_only_prefix_and_last_four(): void
 {
  $this->assertSame('mp_live_****WXYZ', Mobipaid_Security::mask_secret('mp_live_ABCDEFGHWXYZ'));
  $this->assertSame('****', Mobipaid_Security::mask_secret('abc'));
  $this->assertSame('', Mobipaid_Security::mask_secret(''));
 }

 // Log redaction (PCI DSS 3.3 / 3.4, OWASP A09).

 public function test_redact_masks_sensitive_keys_recursively(): void
 {
  $redacted = Mobipaid_Security::redact(
   array(
    'amount'   => 10,
    'token'    => 'access-token-value',
    'headers'  => array('Authorization' => 'Bearer mp_live_x'),
    'customer' => array('email' => 'a@b.co', 'cvv' => '123', 'card_number' => '4111111111111111'),
   )
  );

  $this->assertSame(10, $redacted['amount']);
  $this->assertSame('[REDACTED]', $redacted['token']);
  $this->assertSame('[REDACTED]', $redacted['headers']['Authorization']);
  $this->assertSame('[REDACTED]', $redacted['customer']['email']);
  $this->assertSame('[REDACTED]', $redacted['customer']['cvv']);
  $this->assertSame('[REDACTED]', $redacted['customer']['card_number']);
 }

 public function test_redact_masks_pan_and_tokens_inside_free_text(): void
 {
  $text = 'card 4111 1111 1111 1111 url https://x.test/?order_id=1&mp_token=deadbeef key mp_live_SECRET123';
  $out  = Mobipaid_Security::redact($text);

  $this->assertStringNotContainsString('4111 1111 1111 1111', $out);
  $this->assertStringContainsString('1111', $out);
  $this->assertStringNotContainsString('deadbeef', $out);
  $this->assertStringNotContainsString('SECRET123', $out);
  $this->assertStringContainsString('order_id=1', $out);
 }

 public function test_redact_decodes_json_strings_so_nested_secrets_are_masked(): void
 {
  $out = Mobipaid_Security::redact('{"result":"ACK","token":"abc"}');

  $this->assertSame(array('result' => 'ACK', 'token' => '[REDACTED]'), $out);
 }

 // Failure rate limiter (brute force / credential stuffing on the token).

 public function test_rate_limiter_blocks_after_max_failures(): void
 {
  for ($i = 0; $i < 3; $i++) {
   $this->assertFalse(Mobipaid_Security::is_rate_limited('ip-1', 3));
   Mobipaid_Security::record_failure('ip-1', 600);
  }

  $this->assertTrue(Mobipaid_Security::is_rate_limited('ip-1', 3));
  $this->assertFalse(Mobipaid_Security::is_rate_limited('ip-2', 3), 'Buckets are isolated.');
 }

 // Remaining branches.

 public function test_mask_secret_without_known_prefix_keeps_last_four(): void
 {
  $this->assertSame('****WXYZ', Mobipaid_Security::mask_secret('sk_ABCDEFGHWXYZ'));
  $this->assertSame('****', Mobipaid_Security::mask_secret('12345678'));
 }

 public function test_redact_walks_objects_and_keeps_non_string_scalars(): void
 {
  $object        = new stdClass();
  $object->pan   = '4111111111111111';
  $object->count = 3;
  $object->ok    = true;

  $this->assertSame(array('pan' => '[REDACTED]', 'count' => 3, 'ok' => true), Mobipaid_Security::redact($object));
  $this->assertNull(Mobipaid_Security::redact(null));
  $this->assertSame(array(0 => 'x'), Mobipaid_Security::redact(array(0 => 'x')), 'Numeric keys are never treated as sensitive.');
 }

 public function test_redact_masks_exact_sensitive_keys_and_bearer_tokens(): void
 {
  $out = Mobipaid_Security::redact(array('Exp-Month' => '12', 'note' => 'Authorization: Bearer abc.DEF-123'));

  $this->assertSame('[REDACTED]', $out['Exp-Month']);
  $this->assertSame('Authorization: Bearer [REDACTED]', $out['note']);
 }

 public function test_redact_treats_invalid_json_and_blank_strings_as_text(): void
 {
  $this->assertSame('{not json mp_token=[REDACTED]', Mobipaid_Security::redact('{not json mp_token=abc'));
  $this->assertSame('', Mobipaid_Security::redact(''));
  $this->assertSame('   ', Mobipaid_Security::redact('   '));
 }

 public function test_client_ip_uses_remote_addr_only(): void
 {
  $_SERVER['REMOTE_ADDR']          = '198.51.100.20';
  $_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.1';

  $this->assertSame('198.51.100.20', Mobipaid_Security::client_ip());
  unset($_SERVER['HTTP_X_FORWARDED_FOR']);
 }

 public function test_client_ip_falls_back_when_remote_addr_is_missing_or_invalid(): void
 {
  unset($_SERVER['REMOTE_ADDR']);
  $this->assertSame('unknown', Mobipaid_Security::client_ip());

  $_SERVER['REMOTE_ADDR'] = 'not-an-ip';
  $this->assertSame('unknown', Mobipaid_Security::client_ip());
 }

 public function test_client_ip_filter_accepts_only_valid_addresses(): void
 {
  Mobipaid_Test_State::$filter_returns['mobipaid_client_ip'] = '192.0.2.44';
  $this->assertSame('192.0.2.44', Mobipaid_Security::client_ip());

  Mobipaid_Test_State::$filter_returns['mobipaid_client_ip'] = 'evil';
  $this->assertSame('203.0.113.10', Mobipaid_Security::client_ip());

  Mobipaid_Test_State::$filter_returns['mobipaid_client_ip'] = array('192.0.2.44');
  $this->assertSame('203.0.113.10', Mobipaid_Security::client_ip());
 }

 public function test_amounts_match_treats_negative_decimals_as_zero(): void
 {
  $this->assertTrue(Mobipaid_Security::amounts_match('10.4', '10', -2));
 }

 public function test_is_https_url_accepts_only_plain_https_addresses(): void
 {
  $this->assertTrue(Mobipaid_Security::is_https_url('https://pay.mobipaid.io/abc?x=1'));

  foreach (array('http://pay.mobipaid.io/', 'https://', 'https://user@evil.test/', 'javascript:alert(1)', '', null, array(), 'https://x.test/' . str_repeat('a', 2048)) as $url) {
   $this->assertFalse(Mobipaid_Security::is_https_url($url));
  }
 }

 public function test_plain_text_strips_html_and_limits_length(): void
 {
  $this->assertSame('Card declined', Mobipaid_Security::plain_text("<b>Card</b>\ndeclined"));
  $this->assertSame(255, mb_strlen(Mobipaid_Security::plain_text(str_repeat('é', 300))));
  $this->assertSame('', Mobipaid_Security::plain_text(array('x')));
 }

 public function test_redact_masks_names_addresses_and_tokens_in_paths(): void
 {
  $out = Mobipaid_Security::redact(array('first_name' => 'A', 'billing_address' => 'B', 'telephone' => '1', 'url' => 'https://x.test/mp_token/deadbeef/order_id/1'));

  $this->assertSame(array('[REDACTED]', '[REDACTED]', '[REDACTED]'), array_slice(array_values($out), 0, 3));
  $this->assertSame('https://x.test/mp_token/[REDACTED]/order_id/1', $out['url']);
 }
}
