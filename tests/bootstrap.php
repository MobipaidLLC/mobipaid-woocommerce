<?php

/**
 * PHPUnit bootstrap.
 *
 * Loads the WordPress core doubles and the plugin's main file, exactly as
 * WordPress would include it. WooCommerce, WooCommerce Subscriptions and
 * WooCommerce Blocks doubles are loaded on demand by the tests that need
 * them (see Mobipaid_TestCase), so other tests can run in a separate process
 * without them and cover the "extension not active" paths.
 *
 * @package Mobipaid\Tests
 */

define('ABSPATH', __DIR__ . '/');
define('MOBIPAID_TESTS_DIR', __DIR__);
define('MOBIPAID_PLUGIN_DIR', dirname(__DIR__) . '/mobipaid');

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/stubs/wordpress.php';

require_once MOBIPAID_PLUGIN_DIR . '/mobipaid.php';
Mobipaid_Test_State::$boot_hooks = Mobipaid_Test_State::$hooks;

require_once MOBIPAID_PLUGIN_DIR . '/includes/class-mobipaid-security.php';
require_once MOBIPAID_PLUGIN_DIR . '/includes/class-mobipaid-api.php';

require_once __DIR__ . '/TestCase.php';
