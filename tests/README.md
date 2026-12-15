# Tests

Unit tests for the plugin in `../mobipaid`. They run without WordPress, a database or network access: `stubs/` holds small doubles for the WordPress, WooCommerce, WooCommerce Subscriptions and WooCommerce Blocks APIs the plugin uses.

| Folder / file                     | What it covers                                                                                   |
| --------------------------------- | ------------------------------------------------------------------------------------------------ |
| `Unit/SecurityTest.php`           | Webhook tokens, ID and key validation, amount comparison, log redaction, rate limiter, client IP |
| `Unit/ApiTest.php`                | Mobipaid API client: allowed hosts, TLS, no redirects, timeouts, GET-only retries, error shape   |
| `Unit/GatewaySettingsTest.php`    | Gateway construction, settings validation, availability, logging                                 |
| `Unit/GatewayPaymentTest.php`     | Checkout: payment links for one-time and subscription orders                                     |
| `Unit/GatewayRefundTest.php`      | Partial and full refunds, restocking, tax/tip note                                               |
| `Unit/WebhookTest.php`            | Webhook authentication, validation, idempotency, rate limiting, renewals                         |
| `Unit/CancelSubscriptionTest.php` | Subscription cancellation: CSRF, authorization, outcome, rendering                               |
| `Unit/TemplateTest.php`           | `cancel-recurring.php` output escaping                                                           |
| `Unit/BlocksSupportTest.php`      | WooCommerce Blocks checkout integration                                                          |
| `Unit/PluginBootstrapTest.php`    | `mobipaid.php`: headers, lifecycle, hooks, REST route                                            |
| `Unit/DocblockFormatTest.php`     | One docblock format across the plugin PHP and JS source                                          |
| `Unit/WithoutExtensionsTest.php`  | Behaviour without WooCommerce, Blocks or Subscriptions (separate processes)                      |
| `js/mobipaid-block.test.cjs`      | `assets/js/mobipaid-block.js`                                                                    |

## Run

```bash
composer install
composer test                 # PHP unit tests
npm run test:js               # JavaScript tests (Node 22.8+, no npm install needed)
```

## Coverage (target: 100%)

```bash
composer test:coverage      # PHP: fails below 100% lines/methods
npm run test:js:coverage    # JS: fails below 100% lines/branches/functions
```

`composer test:coverage` runs `tests/run-coverage.php`, which needs no setup when PHP already has PCOV or Xdebug, or when Laravel Herd is installed (it loads Herd's bundled Xdebug for the running PHP version, also in PHPUnit's child processes). Anywhere else, point it at an Xdebug binary:

```bash
MOBIPAID_XDEBUG="/path/to/xdebug.so" composer test:coverage
```

Reports are written to `coverage/php/` (HTML and Clover). Add `--path-coverage` to the PHPUnit command for branch coverage.

Two `exit;` statements that follow `wp_safe_redirect()` are marked `// @codeCoverageIgnore`: ending the PHP process cannot be executed inside PHPUnit. The tests stop at the redirect, which `wp_safe_redirect()` raises as `Mobipaid_Test_Redirect`.
