/**
 * Register Mobipaid as a payment method in the WooCommerce Blocks checkout.
 *
 * Uses only WordPress and WooCommerce globals (no bundled packages, no jQuery),
 * and renders every setting as React text or attributes, never as HTML (XSS safe).
 *
 * @since 1.1.0
 *
 * @return {void}
 */
(function () {
 "use strict";

 /**
  * React element factory provided by WordPress (wp-element).
  */
 const { createElement } = window.wp.element;

 /**
  * Decodes HTML entities such as &amp; into plain text (wp-html-entities).
  */
 const { decodeEntities } = window.wp.htmlEntities;

 /**
  * Adds a payment method to the WooCommerce Blocks checkout (wc-blocks-registry).
  */
 const { registerPaymentMethod } = window.wc.wcBlocksRegistry;

 /**
  * Reads data that PHP passed to the checkout (wc-settings).
  */
 const { getSetting } = window.wc.wcSettings;

 /**
  * Display data from Mobipaid_Blocks_Support::get_payment_method_data().
  */
 const settings = getSetting("mobipaid_data", {});

 /**
  * Payment method title; falls back to "Mobipaid" when the setting is empty.
  */
 const label = decodeEntities(settings.title || "") || "Mobipaid";

 /**
  * Payment method description shown under the title at checkout.
  */
 const description = decodeEntities(settings.description || "");

 /**
  * Render the payment method description.
  *
  * Shown when the customer selects Mobipaid and in the checkout editor;
  * returned as a string, so React renders it as text and never as HTML.
  *
  * @return {string} Description text.
  */
 const Content = () => description;

 /**
  * Render the payment method label with the optional Mobipaid logo.
  *
  * The logo has an empty alt text because the label text already names
  * the payment method for screen readers.
  *
  * @return {Object} React element.
  */
 const Label = () =>
  createElement(
   "span",
   {
    className: "wc-block-components-payment-method-label",
    style: { width: "100%" },
   },
   settings.icon
    ? createElement("img", {
       src: settings.icon,
       alt: "",
       style: { float: "right" },
      })
    : null,
   label,
  );

 registerPaymentMethod({
  name: "mobipaid",
  label: createElement(Label),
  content: createElement(Content),
  edit: createElement(Content),
  canMakePayment: () => true,
  ariaLabel: label,
  supports: {
   features: Array.isArray(settings.supports)
    ? settings.supports
    : ["products"],
  },
 });
})();
