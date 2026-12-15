/**
 * Tests for mobipaid/assets/js/mobipaid-block.js.
 *
 * The script is a browser IIFE that reads WordPress/WooCommerce globals, so
 * each test installs fake globals on `window`, loads the file fresh, and
 * inspects what it passed to registerPaymentMethod().
 *
 * Run: node --test --experimental-test-coverage tests/js
 */

"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const path = require("node:path");

const SCRIPT = path.resolve(
 __dirname,
 "../../mobipaid/assets/js/mobipaid-block.js",
);

/** Minimal createElement that returns an inspectable tree. */
function createElement(type, props, ...children) {
 return { type, props: props || null, children };
}

/**
 * Load the block script with the given settings.
 *
 * @param {object|undefined} settings Value returned by getSetting( 'mobipaid_data' ).
 * @return {{ config: object, settingsKey: string, fallback: object }} What was registered.
 */
function load(settings) {
 const calls = { config: null, settingsKey: null, fallback: null };

 global.window = {
  wp: {
   element: { createElement },
   htmlEntities: {
    decodeEntities: (text) => String(text).replace(/&amp;/g, "&"),
   },
  },
  wc: {
   wcBlocksRegistry: {
    registerPaymentMethod: (config) => (calls.config = config),
   },
   wcSettings: {
    getSetting: (key, fallback) => {
     calls.settingsKey = key;
     calls.fallback = fallback;
     return settings === undefined ? fallback : settings;
    },
   },
  },
 };

 delete require.cache[SCRIPT];
 require(SCRIPT);

 return calls;
}

/** Render a component element one level deep. */
function render(element) {
 return element.type(element.props);
}

test("registers the mobipaid payment method from server settings", () => {
 const { config, settingsKey, fallback } = load({
  title: "Mobipaid &amp; Cards",
  description: "Pay &amp; go",
  icon: "https://shop.test/mp-logo.png",
  supports: ["products", "subscriptions"],
 });

 assert.equal(settingsKey, "mobipaid_data");
 assert.deepEqual(fallback, {});
 assert.equal(config.name, "mobipaid");
 assert.equal(config.ariaLabel, "Mobipaid & Cards");
 assert.equal(config.canMakePayment(), true);
 assert.deepEqual(config.supports, { features: ["products", "subscriptions"] });

 assert.equal(render(config.content), "Pay & go");
 assert.equal(render(config.edit), "Pay & go");

 const label = render(config.label);
 assert.equal(label.type, "span");
 assert.equal(
  label.props.className,
  "wc-block-components-payment-method-label",
 );
 assert.equal(
  label.props.class,
  undefined,
  "React needs className, not class.",
 );
 assert.deepEqual(label.props.style, { width: "100%" });

 const [icon, text] = label.children;
 assert.equal(icon.type, "img");
 assert.equal(icon.props.src, "https://shop.test/mp-logo.png");
 assert.equal(
  icon.props.alt,
  "",
  "Decorative: the text label already names the method.",
 );
 assert.equal(text, "Mobipaid & Cards");
});

test("falls back to safe defaults when settings are missing", () => {
 const { config } = load(undefined);

 assert.equal(config.ariaLabel, "Mobipaid");
 assert.equal(render(config.content), "");
 assert.deepEqual(config.supports, { features: ["products"] });

 const label = render(config.label);
 assert.equal(label.children[0], null, "No icon element without an icon URL.");
 assert.equal(label.children[1], "Mobipaid");
});

test("an empty title after decoding still shows the brand name", () => {
 const { config } = load({ title: "", supports: "products" });

 assert.equal(config.ariaLabel, "Mobipaid");
 assert.deepEqual(
  config.supports,
  { features: ["products"] },
  "Non-array supports are ignored.",
 );
});

test("markup in settings is passed as text, never parsed as HTML", () => {
 const payload = "<img src=x onerror=alert(1)>";
 const { config } = load({ title: payload, description: payload });

 assert.equal(config.ariaLabel, payload);
 assert.equal(render(config.content), payload);
 assert.equal(typeof render(config.content), "string");
});
