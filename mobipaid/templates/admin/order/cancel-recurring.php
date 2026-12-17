<?php

/**
 * Mobipaid subscription cancellation box.
 *
 * Shown on the admin order screen and on My Account > View order; themes can
 * override it by copying it to yourtheme/mobipaid/cancel-recurring.php.
 *
 * @package Mobipaid\Templates
 * @version 1.1.5
 *
 * @var string $context      'admin' or 'account'.
 * @var bool   $is_cancelled Whether the subscription is already cancelled.
 * @var string $cancel_url   Nonce-protected cancellation URL (empty when cancelled).
 */

defined('ABSPATH') || exit; // Exit if accessed directly.

/**
 * Whether the box is rendered on the admin order screen rather than My Account.
 */
$mobipaid_is_admin_context = isset($context) && 'admin' === $context;
?>

<?php if (! empty($is_cancelled)) : ?>
 <p class="<?php echo esc_attr($mobipaid_is_admin_context ? 'form-field form-field-wide notice notice-warning inline' : 'woocommerce-info'); ?> mobipaid-subscription-cancelled">
  <?php esc_html_e('The Mobipaid subscription for this order has been cancelled.', 'mobipaid'); ?>
 </p>
<?php elseif (! empty($cancel_url)) : ?>
 <p class="form-field form-field-wide mobipaid-cancel-subscription">
  <a href="<?php echo esc_url($cancel_url); ?>" class="button<?php echo $mobipaid_is_admin_context ? ' button-primary' : ''; ?>">
   <?php esc_html_e('Stop Mobipaid subscription', 'mobipaid'); ?>
  </a>
 </p>
<?php endif; ?>
