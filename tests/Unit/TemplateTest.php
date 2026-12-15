<?php

/**
 * The cancel-recurring template, rendered on its own the way a theme
 * override or another caller might include it.
 *
 * @package Mobipaid\Tests
 */

final class TemplateTest extends Mobipaid_TestCase
{
 private function render(array $vars): string
 {
  return $this->capture(
   static function () use ($vars) {
    extract($vars); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract
    include MOBIPAID_PLUGIN_DIR . '/templates/admin/order/cancel-recurring.php';
   }
  );
 }

 public function test_missing_context_falls_back_to_the_customer_markup(): void
 {
  $this->assertStringContainsString('woocommerce-info', $this->render(array('is_cancelled' => true)));
  $this->assertStringContainsString('class="button"', $this->render(array('cancel_url' => 'https://shop.test/x')));
 }

 public function test_cancel_url_is_escaped(): void
 {
  $html = $this->render(array('context' => 'admin', 'cancel_url' => 'https://shop.test/?a=1&b="><script>alert(1)</script>'));

  $this->assertStringNotContainsString('<script>', $html);
  $this->assertStringContainsString('&amp;b=&quot;&gt;&lt;script&gt;', $html);
 }

 public function test_non_http_urls_are_dropped(): void
 {
  $this->assertStringContainsString('href=""', $this->render(array('context' => 'account', 'cancel_url' => 'javascript:alert(1)')));
 }

 public function test_nothing_is_rendered_without_url_or_cancelled_flag(): void
 {
  $this->assertSame('', trim($this->render(array('context' => 'admin'))));
 }
}
