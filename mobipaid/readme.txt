=== Mobipaid ===

Contributors: mobipaid
Tags: credit card, mobipaid, google pay, apple pay, nedbank
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.1.6
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Payments over multiple channels

== Description ==

= Because you want more than just a shopping cart experience =

* Take payments online and offline
* Use your preferred merchant service provider
* Promote directly on Facebook, LinkedIn and Twitter

= Changing the way you take card-not-present payments. =

Mobipaid is a single card-not-present payment platform that allows you to accept payments in a variety of ways: SEPA, Paypal, Credit/Debit Card, Nedbank EFT, google pay, apple pay and more. Add Mobipaid to your shopping cart for easy and secure payments during checkout, or use your Mobipaid portal to deliver payment requests to your customers using text messaging (SMS), email, social media, and QR codes.

Mobipaid is the best payment solution available for merchants who need payment flexibility, or if your business has grown beyond just eCommerce and the service you offer requires you to take payments anywhere, anytime.

== Features ==

* Accept payments via Mobipaid.
* Partial / Full refund.
* Subscription payments.

== Localization ==

* English (default) - always included.
* Arabic (ar)
* Danish (da_DK)
* German (de_DE)
* English(US) (en_US)
* Spanish(Spain) (es_ES)
* Finnish (fi)
* French (fr_FR)
* Indonesian (id_ID)
* Italian (it_IT)
* Japanese (ja)
* Korean (ko_KR)
* Dutch (nl_NL)
* Polish (pl_PL)
* Portuguese(Portugal) (pt_PT)
* Russian (ru_RU)
* Swedish (sv_SE)
* Turkish (tr_TR)
* Chinese(China) (zh_CN)

== Installation ==

Note: WooCommerce must be installed for this plugin to work.

= Automatic installation =

Automatic installation is the easiest option as WordPress handles the file transfers itself and you don’t need to leave your web browser. To do an automatic install of the Mobipaid plugin, log in to your WordPress dashboard, navigate to the Plugins menu and click Add New.

In the search field type “Mobipaid” and click Search Plugins. Once you’ve found our plugin you can view details about it such as the point release, rating, and description. Most importantly, of course, you can install it by simply clicking "Install Now", then "Activate".

= Manual installation =

The manual installation method involves downloading our plugin and uploading it to your web server via your favorite FTP application. The WordPress documentation contains [instructions on how to do this here](https://wordpress.org/documentation/article/manage-plugins/#manual-plugin-installation-1).

1. Upload the entire `mobipaid` folder to the `/wp-content/plugins/` directory.
2. Activate the plugin through the 'Plugins' menu in WordPress.
3. Configure the plugin in WooCommerce > Settings > Payments > Mobipaid.

= Setup =

1. Go to WooCommerce > Settings > Payments > Mobipaid.
2. Enter the access key from the Mobipaid developer portal. A saved key is never shown; leave the field blank to keep it.
3. Enable Sandbox for mp_test_ keys, disable it for mp_live_ keys.
4. Make sure your POS link uses Reference number type Customer Input and accepts your store currency.

== Frequently Asked Questions ==

= Does this require an SSL certificate? =

Yes! In Live Mode, an SSL certificate must be installed on your site to use Mobipaid.

= Does this support both production mode and sandbox mode for testing? =

Yes, use a mp_test_ key with Sandbox enabled for testing, and a mp_live_ key for production.

= Does the plugin store card details? =

No, customers pay on the Mobipaid payment page, so card details never reach your site.

= Which subscription billing periods are supported? =

Weekly, monthly and yearly, billed once per period.

= Where can I get support? =

You can contact developer with this [link](https://mobipaid.com?open_enquiry_form=true#contact).

== Screenshots ==

1. Mobipaid banner.
2. The settings panel used to configure Mobipaid.
3. Checkout with Mobipaid.
4. Mobipaid payment page.

== Changelog ==

= 1.0.0 - 2020-04-06 =
* Initial release

= 1.0.1 - 2020-05-11 =
* change the way of get payment status.

= 1.0.2 - 2020-06-03 =
* change logo size.
* add readme for setup.
* change the way of get payment status.

= 1.0.3 - 2020-07-03 =
* add sku and unit price to payment page.

= 1.0.4 - 2020-12-30 =
* support compatibility wordpress 5.6 and woocommerce 4.8.0.

= 1.0.5 - 2021-06-24 =
* support compatibility wordpress 5.7.2 and woocommerce 5.4.1.
* support with woocommerce subscription plugin

= 1.0.6 - 2022-01-20 =
* fix order status for virtual product and download product

= 1.0.7 - 2022-03-26 =
* fix order status for gift card product

= 1.0.8 - 2022-11-05 =
* add sandbox development mode
* add auto create default pos link if not available
* support compatibility wordpress 6.1 and woocommerce 7.0.1.

= 1.0.9 - 2023-09-02 =
* support compatibility wordpress 6.3.1 and woocommerce 8.0.3.

= 1.1.0 - 2024-09-08 =
* support HPOS
* support woocommerce checkout block
* support compatibility wordpress 6.6.2 and woocommerce 9.2.3

= 1.1.1 - 2025-05-28 =
* refactor response handling logic to support api v2
* support compatibility wordpress 6.8.0 and woocommerce 9.8.0

= 1.1.2 - 2025-11-28 =
* update compatibility with wordpress 6.8.3 and woocommerce 10.3.5
* improve code quality and best practices
* enhance security and compatibility declarations

= 1.1.3 - 2026-06-17 =
* update compatibility with wordpress 7.0
* remove outdated passing variables by reference for best practice
* clean up code artifacts for Mobipaid

= 1.1.4 - 2026-10-21 =
* fix fatal error on non-existent or invalid orders during webhook processing
* enhance webhook validation with timing-safe token comparison and idempotency checks
* improve error handling and WP_Error normalization in API requests
* modernize WooCommerce order getters for full HPOS compatibility
* standardize method documentation and inline PHPDoc comments

= 1.1.5 - 2026-12-15 =
* update compatibility with wordpress 7.2 (minimum wordpress 6.5)
* sign webhook tokens with HMAC-SHA256 and verify amount, currency and payment id
* add rate limiting and request size limit on webhook endpoint
* add nonce and capability checks on subscription cancellation
* redact access keys, tokens and card data from logs
* enforce TLS 1.2 and host allowlist for API requests
* fix duplicate renewal orders on repeated webhooks
* fix full refund to only refund the remaining amount
* fix webhook url with plain permalinks
* check the access key and add missing store currencies to the POS link before saving
* send cart item prices including tax, like the order total
* replace deprecated woocommerce subscriptions functions
* add unit tests and phpcs checks

= 1.1.6 - 2026-12-30 =
* update compatibility with woocommerce 11.4.2 and wordpress 7.2
* fix repeated webhooks reopening orders that were refunded or cancelled after payment
* fix paid orders staying unpaid when the order update failed and mobipaid sent the webhook again
* fix orders without a mobipaid payment being set to refunded while no money moved
* refund paid orders from any order status when they are set to refunded
* never show the saved access key in the settings, leave the field blank to keep it
* show clear messages when the access key cannot be checked or a currency cannot be added
* add the reason of a failed payment to the order notes
* always log failed refunds and payment links, and redact names and addresses from logs

== Upgrade Notice ==

= 1.1.6 =
Fixes refunded orders being reopened by repeated webhooks. Compatible with WooCommerce 11.4.2. No settings to change.

= 1.1.5 =
Security release, recommended for all stores. Requires WordPress 6.5 or later. Payments started before the update keep working.
