<?php

/**
 * Fail the build when line or method coverage of the plugin drops below 100%.
 *
 * Usage: php tests/coverage-check.php coverage/php/clover.xml [minimum-percent]
 *
 * @package Mobipaid\Tests
 */

// phpcs:ignoreFile

$clover  = $argv[1] ?? 'coverage/php/clover.xml';
$minimum = (float) ($argv[2] ?? 100);

if (! is_readable($clover)) {
 fwrite(STDERR, "Coverage file not found: {$clover}. Run PHPUnit with Xdebug or PCOV first.\n");
 exit(1);
}

$xml     = simplexml_load_file($clover);
$metrics = $xml->project->metrics;
$failed  = false;

foreach (array('statements' => 'Lines', 'methods' => 'Methods') as $key => $label) {
 $total   = (int) $metrics[$key];
 $covered = (int) $metrics['covered' . $key];
 $percent = 0 === $total ? 100.0 : $covered / $total * 100;

 printf("%-8s %6.2f%% (%d/%d)\n", $label . ':', $percent, $covered, $total);
 $failed = $failed || $percent < $minimum;
}

foreach ($xml->project->xpath('.//file') as $file) {
 foreach ($file->line as $line) {
  if ('stmt' === (string) $line['type'] && 0 === (int) $line['count']) {
   printf("  uncovered: %s:%d\n", $file['name'], $line['num']);
  }
 }
}

if ($failed) {
 fwrite(STDERR, sprintf("Coverage is below the required %.2f%%.\n", $minimum));
 exit(1);
}

echo "Coverage OK.\n";
