<?php

/**
 * Mobipaid POS link helpers.
 *
 * Work out which store currencies the merchant's POS link is missing and
 * build the PUT /pos body that adds them.
 *
 * @package Mobipaid
 * @since   1.1.5
 */

defined('ABSPATH') || exit; // Exit if accessed directly.

/**
 * Pure functions for the POS link settings returned by GET /pos.
 *
 * PUT /pos replaces every setting and resets the ones left out, so the
 * update body always repeats the current settings.
 *
 * @since 1.1.5
 */
class Mobipaid_Pos_Link
{

 /**
  * Settings copied from GET /pos into the PUT /pos body, as the API names them.
  */
 public const KEPT_FIELDS = array(
  'redirect_url',
  'response_url',
  'cancel_url',
  'tax_id',
  'payment_methods',
  'tip_enabled',
  'moto_enabled',
  'share_button_enabled',
  'auto_generate_ref_number',
  'ref_number_prefix',
  'ref_number_suffix',
  'repeat_payment',
 );

 /**
  * Custom checkout fields; GET /pos returns them in a shape PUT cannot take back.
  */
 public const CUSTOM_FIELDS = array('additional_info', 'additional_info_text', 'additional_info_dropdown');

 /**
  * Turn a currency list into unique ISO 4217 codes.
  *
  * Accepts arrays and comma-separated strings ("ZAR,EUR"); anything that
  * is not a three-letter code is dropped.
  *
  * @param mixed $currencies Currency codes.
  *
  * @return string[] Upper-case codes in their original order.
  */
 public static function normalize_currencies($currencies)
 {
  $codes = array();

  foreach ((array) $currencies as $item) {
   if (! is_string($item)) {
    continue;
   }

   foreach (explode(',', $item) as $code) {
    $code = strtoupper(trim($code));
    if (1 === preg_match('/^[A-Z]{3}$/D', $code)) {
     $codes[$code] = $code;
    }
   }
  }

  return array_values($codes);
 }

 /**
  * List the store currencies the POS link does not accept yet.
  *
  * Both lists are normalised first, so "ZAR,EUR" and ["ZAR", "EUR"]
  * count as the same currencies.
  *
  * @param array $pos_link   GET /pos response body.
  * @param array $currencies Store currencies.
  *
  * @return string[] Missing codes, empty when the POS link accepts them all.
  */
 public static function missing_currencies(array $pos_link, array $currencies)
 {
  $accepted = self::normalize_currencies($pos_link['currency'] ?? array());

  return array_values(array_diff(self::normalize_currencies($currencies), $accepted));
 }

 /**
  * Tell whether the POS link has custom checkout fields.
  *
  * Updating such a link could drop the fields' "required" flag, so the
  * merchant has to add the currency in Mobipaid instead.
  *
  * @param array $pos_link GET /pos response body.
  *
  * @return bool True when any custom field is set.
  */
 public static function has_custom_fields(array $pos_link)
 {
  foreach (self::CUSTOM_FIELDS as $field) {
   if (! empty($pos_link[$field])) {
    return true;
   }
  }

  return false;
 }

 /**
  * Build the PUT /pos body: the current settings plus the missing currencies.
  *
  * Settings that GET /pos returned as null are left out; the API then
  * stores its default for them.
  *
  * @param array $pos_link GET /pos response body.
  * @param array $missing  Currencies to add.
  *
  * @return array Request body.
  */
 public static function update_body(array $pos_link, array $missing)
 {
  $body = array();

  foreach (self::KEPT_FIELDS as $field) {
   if (isset($pos_link[$field])) {
    $body[$field] = $pos_link[$field];
   }
  }

  $body['currency'] = self::normalize_currencies(array_merge(
   self::normalize_currencies($pos_link['currency'] ?? array()),
   $missing
  ));

  return $body;
 }
}
