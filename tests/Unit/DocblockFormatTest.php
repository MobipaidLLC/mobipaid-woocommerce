<?php

/**
 * Enforces one docblock format across the plugin source.
 *
 * Classes and named functions (methods, JS functions): a one-line summary,
 * a blank line, exactly two description lines, a blank line, then tags only.
 * Functions need @return and one @param per parameter; classes need @since.
 * Inline functions (closure arguments, JS object properties) may skip the docblock;
 * one that is written must follow the same format.
 * Constants and properties: one or two description lines; the only tag allowed is @var.
 *
 * @package Mobipaid\Tests
 */

use PHPUnit\Framework\Attributes\DataProvider;

final class DocblockFormatTest extends Mobipaid_TestCase
{
 /** PHP files whose docblocks are checked, relative to the plugin folder. */
 private const PHP_FILES = array(
  'mobipaid.php',
  'index.php',
  'includes/class-mobipaid.php',
  'includes/class-mobipaid-api.php',
  'includes/class-mobipaid-blocks-support.php',
  'includes/class-mobipaid-pos-link.php',
  'includes/class-mobipaid-security.php',
  'templates/admin/order/cancel-recurring.php',
 );

 /** Tokens that may sit between a docblock and the declaration it documents. */
 private const MODIFIERS = array(T_WHITESPACE, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_FINAL, T_ABSTRACT, T_READONLY);

 public static function php_files(): array
 {
  return array_combine(self::PHP_FILES, array_map(static fn($file) => array($file), self::PHP_FILES));
 }

 #[DataProvider('php_files')]
 public function test_php_docblocks_follow_the_format(string $file): void
 {
  $errors = $this->check_php(MOBIPAID_PLUGIN_DIR . '/' . $file);

  $this->assertSame(array(), $errors, $file . ":\n" . implode("\n", $errors));
 }

 public function test_js_docblocks_follow_the_format(): void
 {
  $errors = $this->check_js(MOBIPAID_PLUGIN_DIR . '/assets/js/mobipaid-block.js');

  $this->assertSame(array(), $errors, implode("\n", $errors));
 }

 public function test_checker_rejects_badly_formatted_docblocks(): void
 {
  $bad = "<?php\n"
   . "/**\n * Summary.\n *\n * Only one description line.\n *\n * @return void\n */\nfunction a() {}\n"
   . "function b() {}\n"
   . "/**\n * Summary.\n *\n * Line one.\n * Line two.\n *\n * @return void\n */\nfunction c(\$x) {}\n"
   . "/**\n * Summary.\n *\n * Line one.\n * Line two.\n *\n * @return void\n */\nclass D {\n"
   . " /**\n  * Line one.\n  * Line two.\n  * Line three.\n  */\n public const X = 1;\n"
   . " /**\n  * Text.\n  *\n  * @since 1.0.0\n  */\n private \$y = 1;\n"
   . " /**\n  * Typed in the docblock only.\n  * @var int\n  */\n private \$z = 1;\n}\n"
   . "array_map(static function (\$v) { return \$v; }, array());\n";
  $path = tempnam(sys_get_temp_dir(), 'mpdoc');
  file_put_contents($path, $bad);

  $errors = implode("\n", $this->check_php($path));
  unlink($path);

  $this->assertStringContainsString('a(): description must be exactly 2 lines', $errors);
  $this->assertStringContainsString('b(): missing docblock', $errors);
  $this->assertStringContainsString('c(): 1 parameter(s) but 0 @param tag(s)', $errors);
  $this->assertStringContainsString('class D: missing @since', $errors);
  $this->assertStringContainsString('X: must be 1 or 2 description lines', $errors);
  $this->assertStringContainsString('$y: only @var is allowed', $errors);
  $this->assertStringNotContainsString('$z:', $errors);
  $this->assertStringNotContainsString('closure', $errors);
 }

 /**
  * Check every declaration in one PHP file.
  *
  * @return string[] Error messages.
  */
 private function check_php(string $path): array
 {
  $tokens = token_get_all((string) file_get_contents($path));
  $errors = array();
  $depth  = 0;
  $class  = null; // Brace depth of the current class body.

  foreach ($tokens as $i => $token) {
   if ('{' === $token || (is_array($token) && in_array($token[0], array(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES), true))) {
    $depth++;
    continue;
   }
   if ('}' === $token) {
    $depth--;
    if (null !== $class && $depth < $class) {
     $class = null;
    }
    continue;
   }
   if (! is_array($token)) {
    continue;
   }

   switch ($token[0]) {
    case T_CLASS:
     $name   = $this->next_string($tokens, $i);
     $errors = array_merge($errors, $this->check_callable_doc($this->doc_before($tokens, $i), 'class ' . $name, null));
     $class  = $depth + 1;
     break;

    case T_FUNCTION:
     $is_closure = $this->is_closure($tokens, $i);
     $doc        = $this->doc_before($tokens, $i);
     if ($is_closure && null === $doc) {
      break; // Inline closures may skip the docblock.
     }
     $name   = $is_closure ? 'closure on line ' . $token[2] : $this->next_string($tokens, $i) . '()';
     $errors = array_merge($errors, $this->check_callable_doc($doc, $name, $this->count_params($tokens, $i)));
     break;

    case T_CONST:
     $errors = array_merge($errors, $this->check_value_doc($this->doc_before($tokens, $i), $this->next_string($tokens, $i)));
     break;

    case T_VARIABLE:
     if (null !== $class && $depth === $class && $this->is_property($tokens, $i)) {
      $errors = array_merge($errors, $this->check_value_doc($this->doc_before($tokens, $i, true), $token[1]));
     }
     break;

    case T_STRING:
     if ('define' === strtolower($token[1]) && 0 === $depth) {
      $errors = array_merge($errors, $this->check_value_doc($this->doc_before($tokens, $i), 'define() on line ' . $token[2]));
     }
     break;
   }
  }

  return $errors;
 }

 /**
  * Check the docblocks of the block checkout script.
  *
  * @return string[] Error messages.
  */
 private function check_js(string $path): array
 {
  $lines  = explode("\n", str_replace("\r\n", "\n", (string) file_get_contents($path)));
  $errors = array();

  foreach ($lines as $n => $line) {
   $is_function = 1 === preg_match('/^\s*(?:\(function\b|const \w+ = \([^)]*\) =>|\w+: \([^)]*\) =>)/', $line);
   $is_value    = ! $is_function && 1 === preg_match('/^ const /', $line);
   if (! $is_function && ! $is_value) {
    continue;
   }

   $doc  = $this->js_doc_ending_at($lines, $n - 1);
   $name = 'line ' . ($n + 1);
   if (null === $doc && 1 === preg_match('/^\s*\w+: \(/', $line)) {
    continue; // Inline object-property functions may skip the docblock.
   }
   if ($is_function) {
    $params = preg_match('/(?:function\s*|= |: )\(([^)]*)\)/', $line, $m) ? count(array_filter(array_map('trim', explode(',', $m[1])))) : 0;
    $errors = array_merge($errors, $this->check_callable_doc($doc, $name, $params));
   } else {
    $errors = array_merge($errors, $this->check_value_doc($doc, $name));
   }
  }

  return $errors;
 }

 /**
  * Check a class or function docblock.
  *
  * @return string[] Error messages.
  */
 private function check_callable_doc(?string $doc, string $name, ?int $params): array
 {
  if (null === $doc) {
   return array($name . ': missing docblock');
  }

  $lines  = $this->doc_lines($doc);
  $errors = array();

  if (count($lines) < 3 || '' === $lines[0] || '@' === $lines[0][0] || '' !== $lines[1]) {
   return array($name . ': must start with a one-line summary and a blank line');
  }
  if (! str_ends_with($lines[0], '.')) {
   $errors[] = $name . ': summary must end with a full stop';
  }

  $description = array();
  $index       = 2;
  while (isset($lines[$index]) && '' !== $lines[$index] && '@' !== $lines[$index][0]) {
   $description[] = $lines[$index++];
  }
  if (2 !== count($description)) {
   $errors[] = $name . ': description must be exactly 2 lines, found ' . count($description);
  }
  if (! isset($lines[$index]) || '' !== $lines[$index]) {
   $errors[] = $name . ': description must be followed by a blank line and the tags';
  }

  $tags = array_values(array_filter(array_slice($lines, $index), static fn($line) => '' !== $line));
  foreach ($tags as $line) {
   if ('@' !== $line[0]) {
    $errors[] = $name . ': only tags may follow the description, found "' . $line . '"';
   }
  }

  $count = static fn(string $tag) => count(array_filter($tags, static fn($line) => str_starts_with($line, $tag . ' ') || $line === $tag));

  if (null === $params) {
   if (0 === $count('@since')) {
    $errors[] = $name . ': missing @since';
   }
   return $errors;
  }

  if (1 !== $count('@return')) {
   $errors[] = $name . ': needs exactly one @return';
  }
  if ($params !== $count('@param')) {
   $errors[] = sprintf('%s: %d parameter(s) but %d @param tag(s)', $name, $params, $count('@param'));
  }

  return $errors;
 }

 /**
  * Check a constant or property docblock.
  *
  * @return string[] Error messages.
  */
 private function check_value_doc(?string $doc, string $name): array
 {
  if (null === $doc) {
   return array($name . ': missing docblock');
  }

  $lines = $this->doc_lines($doc);

  $tags  = array_values(array_filter($lines, static fn($line) => '' !== $line && '@' === $line[0]));
  $lines = array_values(array_filter($lines, static fn($line) => '' === $line || '@' !== $line[0]));
  while (array() !== $lines && '' === end($lines)) {
   array_pop($lines);
  }

  if (count($tags) > 1 || (1 === count($tags) && ! str_starts_with($tags[0], '@var '))) {
   return array($name . ': only @var is allowed, once');
  }
  if (count($lines) < 1 || count($lines) > 2 || in_array('', $lines, true)) {
   return array($name . ': must be 1 or 2 description lines, found ' . count($lines));
  }

  return array();
 }

 /**
  * Content lines of a docblock, without the comment markers.
  *
  * @return string[]
  */
 private function doc_lines(string $doc): array
 {
  $lines = explode("\n", str_replace("\r\n", "\n", trim($doc)));
  array_shift($lines);
  array_pop($lines);

  return array_map(static fn($line) => trim((string) preg_replace('/^\s*\*\s?/', '', $line)), $lines);
 }

 /** The docblock right before a declaration, skipping modifiers and (for properties) types. */
 private function doc_before(array $tokens, int $i, bool $skip_types = false): ?string
 {
  $skip = self::MODIFIERS;
  if ($skip_types) {
   $skip = array_merge($skip, array(T_STRING, T_ARRAY, T_NS_SEPARATOR, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED));
  }

  for ($j = $i - 1; $j >= 0; $j--) {
   $token = $tokens[$j];
   if (is_array($token) && T_DOC_COMMENT === $token[0]) {
    return $token[1];
   }
   if (is_array($token) && in_array($token[0], $skip, true)) {
    continue;
   }
   if ($skip_types && in_array($token, array('?', '|'), true)) {
    continue;
   }
   return null;
  }

  return null;
 }

 private function next_string(array $tokens, int $i): string
 {
  for ($j = $i + 1; isset($tokens[$j]); $j++) {
   if (is_array($tokens[$j]) && T_STRING === $tokens[$j][0]) {
    return $tokens[$j][1];
   }
  }
  return '?';
 }

 private function is_closure(array $tokens, int $i): bool
 {
  for ($j = $i + 1; isset($tokens[$j]); $j++) {
   if (is_array($tokens[$j]) && T_WHITESPACE === $tokens[$j][0]) {
    continue;
   }
   return '(' === $tokens[$j] || (is_array($tokens[$j]) && '&' === $tokens[$j][1]);
  }
  return false;
 }

 private function count_params(array $tokens, int $i): int
 {
  $depth = 0;
  $count = 0;
  for ($j = $i + 1; isset($tokens[$j]); $j++) {
   if ('(' === $tokens[$j]) {
    $depth++;
   } elseif (')' === $tokens[$j]) {
    if (0 === --$depth) {
     return $count;
    }
   } elseif (1 === $depth && is_array($tokens[$j]) && T_VARIABLE === $tokens[$j][0]) {
    $count++;
   }
  }
  return $count;
 }

 /** A class-body variable is a property when a visibility keyword or "var" precedes it. */
 private function is_property(array $tokens, int $i): bool
 {
  for ($j = $i - 1; $j >= 0; $j--) {
   $token = $tokens[$j];
   if (is_array($token) && in_array($token[0], array(T_PUBLIC, T_PROTECTED, T_PRIVATE, T_VAR), true)) {
    return true;
   }
   if (is_array($token) && in_array($token[0], array(T_WHITESPACE, T_STATIC, T_READONLY, T_STRING, T_ARRAY, T_NS_SEPARATOR, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED), true)) {
    continue;
   }
   if (in_array($token, array('?', '|'), true)) {
    continue;
   }
   return false;
  }
  return false;
 }

 /** The JS docblock whose closing line is $end, or null. */
 private function js_doc_ending_at(array $lines, int $end): ?string
 {
  if ($end < 0 || '*/' !== trim($lines[$end])) {
   return null;
  }
  for ($start = $end; $start >= 0; $start--) {
   if ('/**' === trim($lines[$start])) {
    return implode("\n", array_slice($lines, $start, $end - $start + 1));
   }
  }
  return null;
 }
}
