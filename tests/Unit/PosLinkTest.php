<?php

/**
 * Tests for Mobipaid_Pos_Link.
 *
 * @package Mobipaid\Tests
 */

final class PosLinkTest extends Mobipaid_TestCase
{
 public function test_normalize_currencies_accepts_arrays_and_comma_lists(): void
 {
  $this->assertSame(
   array('ZAR', 'EUR', 'NAD', 'USD'),
   Mobipaid_Pos_Link::normalize_currencies(array('ZAR,EUR', ' nad ', 'ZAR', 'USD', 'RAND', '', 12, null))
  );
  $this->assertSame(array('ZAR'), Mobipaid_Pos_Link::normalize_currencies('zar'));
  $this->assertSame(array(), Mobipaid_Pos_Link::normalize_currencies(null));
 }

 public function test_missing_currencies_compares_normalised_codes(): void
 {
  $pos_link = array('currency' => array('ZAR,EUR', 'NAD'));

  $this->assertSame(array(), Mobipaid_Pos_Link::missing_currencies($pos_link, array('eur', 'ZAR')));
  $this->assertSame(array('USD'), Mobipaid_Pos_Link::missing_currencies($pos_link, array('ZAR', 'USD')));
  $this->assertSame(array('ZAR'), Mobipaid_Pos_Link::missing_currencies(array(), array('ZAR')));
 }

 public function test_has_custom_fields_ignores_empty_values(): void
 {
  $this->assertFalse(Mobipaid_Pos_Link::has_custom_fields(array('additional_info' => null, 'additional_info_text' => array(), 'additional_info_dropdown' => '')));
  $this->assertTrue(Mobipaid_Pos_Link::has_custom_fields(array('additional_info_dropdown' => array('size' => 'S, M'))));
 }

 public function test_update_body_keeps_known_settings_only(): void
 {
  $pos_link = array(
   'result'               => 'success',
   'currency'             => array('ZAR'),
   'redirect_url'         => 'https://mobipaid.com',
   'tax_id'               => '',
   'moto_enabled'         => false,
   'ref_number_prefix'    => null,
   'additional_info'      => array('Product' => 'Shirt'),
   'pa_payment_url'       => 'https://pay.example/x',
  );

  $this->assertSame(
   array(
    'redirect_url' => 'https://mobipaid.com',
    'tax_id'       => '',
    'moto_enabled' => false,
    'currency'     => array('ZAR', 'EUR'),
   ),
   Mobipaid_Pos_Link::update_body($pos_link, array('EUR'))
  );
 }
}
