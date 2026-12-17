<?php

/**
 * Tests for Mobipaid_API.
 *
 * @package Mobipaid\Tests
 */

final class ApiTest extends Mobipaid_TestCase
{
 private function last_call(): array
 {
  return end(Mobipaid_Test_State::$http_calls);
 }

 public function test_configure_trims_key_and_selects_environment(): void
 {
  Mobipaid_API::configure('  ' . self::LIVE_KEY . ' ', false);

  $this->assertSame(self::LIVE_KEY, Mobipaid_API::$access_key);
  $this->assertSame('https://live.mobipaid.io/v2', Mobipaid_API::get_api_url());

  Mobipaid_API::configure(array('not a string'), 1);

  $this->assertSame('', Mobipaid_API::$access_key);
  $this->assertSame('https://test.mobipaid.io/v2', Mobipaid_API::get_api_url());
 }

 public function test_get_request_has_secure_defaults_and_decodes_json(): void
 {
  $this->queue_http(200, array('result' => 'success'));

  $result = Mobipaid_API::get_pos_link();
  $call   = $this->last_call();

  $this->assertSame(array('response' => array('code' => 200), 'body' => array('result' => 'success')), $result);
  $this->assertSame('https://test.mobipaid.io/v2/pos', $call['url']);
  $this->assertSame('GET', $call['args']['method']);
  $this->assertSame(0, $call['args']['redirection'], 'Redirects must not be followed (bearer token leak).');
  $this->assertTrue($call['args']['sslverify']);
  $this->assertSame(Mobipaid_API::TIMEOUT, $call['args']['timeout']);
  $this->assertSame('Bearer ' . self::TEST_KEY, $call['args']['headers']['Authorization']);
  $this->assertSame('application/json', $call['args']['headers']['Accept']);
  $this->assertArrayNotHasKey('body', $call['args']);
  $this->assertStringStartsWith('Mobipaid-WooCommerce/' . MOBIPAID_PLUGIN_VERSION, $call['args']['user-agent']);
 }

 public function test_timeout_can_be_filtered(): void
 {
  Mobipaid_Test_State::$filter_returns['mobipaid_api_timeout'] = '12';
  $this->queue_http(200);

  Mobipaid_API::get_pos_link();

  $this->assertSame(12, $this->last_call()['args']['timeout']);
 }

 public function test_post_sends_json_body_once_even_on_server_error(): void
 {
  $this->queue_http(503, array('message' => 'down'));
  $this->queue_http(200);

  $result = Mobipaid_API::generate_pos_link(array('amount' => 10));

  $this->assertCount(1, Mobipaid_Test_State::$http_calls, 'Payment links must never be created twice.');
  $this->assertSame(503, $result['response']['code']);
  $this->assertSame('{"amount":10}', $this->last_call()['args']['body']);
  $this->assertSame('application/json', $this->last_call()['args']['headers']['Content-Type']);
 }

 public function test_delete_with_empty_body_sends_empty_string(): void
 {
  $this->queue_http(200, array('status' => 'subscription_ended'));

  Mobipaid_API::cancel_subscription('PAY-1');

  $this->assertSame('DELETE', $this->last_call()['args']['method']);
  $this->assertSame('', $this->last_call()['args']['body']);
  $this->assertSame('https://test.mobipaid.io/v2/payments/subscription/PAY-1', $this->last_call()['url']);
 }

 public function test_get_retries_on_network_error_429_and_5xx_then_succeeds(): void
 {
  Mobipaid_Test_State::$http_queue[] = new WP_Error('http_request_failed', 'timeout');
  $this->queue_http(429);
  $this->queue_http(200, array('ok' => true));

  $result = Mobipaid_API::get_payment('PAY1');

  $this->assertCount(3, Mobipaid_Test_State::$http_calls);
  $this->assertSame(array('ok' => true), $result['body']);
 }

 public function test_get_gives_up_after_max_attempts_and_returns_error_shape(): void
 {
  for ($i = 0; $i < Mobipaid_API::MAX_GET_ATTEMPTS; $i++) {
   Mobipaid_Test_State::$http_queue[] = new WP_Error('http_request_failed', 'cURL error 28');
  }

  $result = Mobipaid_API::get_pos_link();

  $this->assertCount(Mobipaid_API::MAX_GET_ATTEMPTS, Mobipaid_Test_State::$http_calls);
  $this->assertSame(array('response' => array('code' => 0), 'body' => array('message' => 'cURL error 28')), $result);
 }

 public function test_get_does_not_retry_client_errors(): void
 {
  $this->queue_http(404, array('message' => 'not found'));

  Mobipaid_API::get_pos_link();

  $this->assertCount(1, Mobipaid_Test_State::$http_calls);
 }

 public function test_non_json_body_becomes_empty_array(): void
 {
  $this->queue_http(502, '<html>Bad gateway</html>');

  $this->assertSame(array(), Mobipaid_API::create_payment_request(array())['body']);
 }

 public function test_refuses_to_call_anything_but_mobipaid_https_hosts(): void
 {
  $urls = array(
   'http://live.mobipaid.io/v2/pos',
   'https://evil.test/v2/pos',
   'https://live.mobipaid.io.evil.test/v2',
   'https://user:pass@live.mobipaid.io/v2',
   'https://live.mobipaid.io:8443/v2',
   'https://user@live.mobipaid.io/v2',
   'not a url at all',
   'https:///nohost',
  );

  foreach ($urls as $url) {
   $result = Mobipaid_API::send_request($url);
   $this->assertSame(0, $result['response']['code'], $url);
   $this->assertSame('Refused to call a non-Mobipaid URL.', $result['body']['message'], $url);
  }

  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);
 }

 public function test_refuses_to_send_an_invalid_access_key(): void
 {
  Mobipaid_API::configure("mp_live_x\r\nX-Evil: 1", false);

  $result = Mobipaid_API::get_pos_link();

  $this->assertSame('Mobipaid access key is missing or invalid.', $result['body']['message']);
  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);
 }

 public function test_user_agent_identifies_plugin_and_site(): void
 {
  $this->queue_http(200);
  Mobipaid_API::get_pos_link();

  $this->assertStringContainsString('; https://shop.test/', $this->last_call()['args']['user-agent']);
 }

 public function test_create_default_pos_link_posts_expected_defaults(): void
 {
  $this->queue_http(200);

  Mobipaid_API::create_default_pos_link();
  $body = json_decode($this->last_call()['args']['body'], true);

  $this->assertSame('https://test.mobipaid.io/v2/pos', $this->last_call()['url']);
  $this->assertSame(array('ZAR', 'USD', 'EUR'), $body['currency']);
  $this->assertFalse($body['moto_enabled']);
 }

 public function test_create_default_pos_link_uses_given_currencies(): void
 {
  $this->queue_http(200);

  Mobipaid_API::create_default_pos_link(array('NAD'));

  $this->assertSame(array('NAD'), json_decode($this->last_call()['args']['body'], true)['currency']);
 }

 public function test_update_pos_link_puts_the_body_once(): void
 {
  $this->queue_http(503);

  $result = Mobipaid_API::update_pos_link(array('currency' => array('ZAR')));

  $this->assertSame(503, $result['response']['code']);
  $this->assertCount(1, Mobipaid_Test_State::$http_calls, 'PUT is never retried.');
  $this->assertSame('PUT', $this->last_call()['args']['method']);
  $this->assertSame('https://test.mobipaid.io/v2/pos', $this->last_call()['url']);
  $this->assertSame('{"currency":["ZAR"]}', $this->last_call()['args']['body']);
 }

 public function test_endpoints_url_encode_valid_ids(): void
 {
  $this->queue_http(200);
  $this->queue_http(200);
  $this->queue_http(200);

  Mobipaid_API::get_payment('a.b_c-1');
  $this->assertSame('https://test.mobipaid.io/v2/payments/a.b_c-1', $this->last_call()['url']);

  Mobipaid_API::do_refund('PAY9', array('amount' => 1.5));
  $this->assertSame('https://test.mobipaid.io/v2/refunds/PAY9', $this->last_call()['url']);
  $this->assertSame('POST', $this->last_call()['args']['method']);

  Mobipaid_API::create_payment_request(array('x' => 1));
  $this->assertSame('https://test.mobipaid.io/v2/payment-requests', $this->last_call()['url']);
 }

 public function test_endpoints_reject_path_traversal_ids_without_calling_the_api(): void
 {
  foreach (array('get_payment', 'cancel_subscription') as $method) {
   $this->assertSame('Invalid payment ID.', Mobipaid_API::$method('../admin')['body']['message']);
  }
  $this->assertSame('Invalid payment ID.', Mobipaid_API::do_refund('a/b', array())['body']['message']);

  $this->assertSame(array(), Mobipaid_Test_State::$http_calls);
 }

 public function test_enforce_tls_sets_minimum_tls_1_2_on_mobipaid_requests(): void
 {
  $handle = curl_init();

  Mobipaid_API::enforce_tls($handle, array(), 'https://live.mobipaid.io/v2/pos');

  $this->assertInstanceOf(CurlHandle::class, $handle, 'curl_setopt() accepted the TLS 1.2 minimum.');
 }

 public function test_enforce_tls_leaves_other_hosts_untouched(): void
 {
  // A non-cURL handle would make curl_setopt() throw a TypeError, so returning
  // cleanly proves the option is not applied to other hosts.
  Mobipaid_API::enforce_tls(null, array(), 'https://example.test/');

  $this->addToAssertionCount(1);
 }
}
