<?php

/**
 * Run PHPUnit with a code coverage driver, loading one if PHP has none.
 *
 * Order of preference:
 *   1. PCOV or Xdebug already loaded by php.ini.
 *   2. The Xdebug binary named in the MOBIPAID_XDEBUG environment variable.
 *   3. The Xdebug binary bundled with Laravel Herd for this PHP version.
 *
 * A loaded driver is passed to PHPUnit's child processes (tests that run in
 * a separate process) through PHP_INI_SCAN_DIR, so their coverage counts too.
 *
 * Usage: php tests/run-coverage.php [extra PHPUnit arguments]
 *
 * @package Mobipaid\Tests
 */

// phpcs:ignoreFile

$root    = dirname(__DIR__);
$phpunit = $root . '/vendor/bin/phpunit';
$args    = array_slice($argv, 1);
$env     = getenv();

if (! is_file($phpunit)) {
 fwrite(STDERR, "PHPUnit is not installed. Run `composer install` first.\n");
 exit(1);
}

// Xdebug reads XDEBUG_MODE before php.ini, so coverage works even if xdebug.mode is "debug" or "off".
$env['XDEBUG_MODE'] = 'coverage';

if (! extension_loaded('pcov') && ! extension_loaded('xdebug')) {
 $xdebug = find_xdebug();

 if (null === $xdebug) {
  fwrite(
   STDERR,
   "No code coverage driver found.\n"
    . "Install PCOV or Xdebug for PHP " . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . ", or set MOBIPAID_XDEBUG to the Xdebug binary, e.g.\n"
    . "  MOBIPAID_XDEBUG=\"C:/path/to/php_xdebug.dll\" composer test:coverage\n"
  );
  exit(1);
 }

 $ini_dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mobipaid-coverage-ini-' . PHP_MAJOR_VERSION . PHP_MINOR_VERSION;
 if (! is_dir($ini_dir) && ! mkdir($ini_dir, 0700, true) && ! is_dir($ini_dir)) {
  fwrite(STDERR, "Could not create {$ini_dir}.\n");
  exit(1);
 }
 file_put_contents($ini_dir . DIRECTORY_SEPARATOR . 'xdebug.ini', 'zend_extension="' . str_replace('\\', '/', $xdebug) . "\"\n");

 // A leading empty entry keeps PHP's own scan directory (if any) as well.
 $existing                = getenv('PHP_INI_SCAN_DIR');
 $env['PHP_INI_SCAN_DIR'] = ((false === $existing) ? '' : $existing) . PATH_SEPARATOR . $ini_dir;

 fwrite(STDOUT, "Using Xdebug from {$xdebug}\n");
}

$command = array_merge(array(PHP_BINARY, '-d', 'memory_limit=-1', $phpunit), $args);
$process = proc_open($command, array(STDIN, STDOUT, STDERR), $pipes, $root, $env);

if (! is_resource($process)) {
 fwrite(STDERR, "Could not start PHPUnit.\n");
 exit(1);
}

exit(proc_close($process));

/**
 * Locate an Xdebug binary matching the running PHP version.
 *
 * @return string|null Absolute path, or null when none is found.
 */
function find_xdebug(): ?string
{
 $override = getenv('MOBIPAID_XDEBUG');
 if (is_string($override) && '' !== $override) {
  return is_file($override) ? $override : null;
 }

 $version    = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
 $candidates = array(
  // Laravel Herd for Windows.
  'C:/Program Files/Herd/resources/app.asar.unpacked/resources/bin/xdebug/xdebug-' . $version . '.dll',
  // Laravel Herd for macOS (Apple silicon and Intel).
  '/Applications/Herd.app/Contents/Resources/xdebug/xdebug-' . $version . '-arm64.so',
  '/Applications/Herd.app/Contents/Resources/xdebug/xdebug-' . $version . '-x86.so',
 );

 foreach ($candidates as $candidate) {
  if (is_file($candidate)) {
   return $candidate;
  }
 }

 return null;
}
