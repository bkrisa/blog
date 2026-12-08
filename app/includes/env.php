<?php
/**
 * Loads the settings that must not live in the web root.
 *
 * Two files are read, both OUTSIDE app/ (next to it):
 *   config.php  written by the web installer:  <?php return ['DB_PATH' => '...', 'ADMIN_EMAILS' => '...', ...];
 *   .env        KEY=value lines, for people who prefer to edit by hand. Values in .env win over config.php.
 * Real environment variables win over both.
 */
function loadEnv($path) {
  if (!is_readable($path)) {
    throw new Exception(".env file not found or not readable at: $path");
  }

  // Read file content safely
  $content = file_get_contents($path);
  if ($content === false) {
    throw new Exception("Failed to read .env file at: $path");
  }

  $lines = preg_split('/\\r\\n|\\r|\\n/', $content);

  foreach ($lines as $line) {
    $line = trim($line);

    // Skip empty lines and comments
    if (empty($line) || strpos($line, '#') === 0) {
      continue;
    }

    // Parse key-value pairs
    if (strpos($line, '=') !== false) {
      list($key, $value) = array_map('trim', explode('=', $line, 2));

      // Validate key format
      if (!preg_match('/^[A-Za-z0-9_]+$/', $key)) {
        error_log("Warning: Invalid environment variable key format: $key");
        continue;
      }

      // Remove quotes if present
      $value = preg_replace('/^[\'"](.*)[\'"]\z/', '$1', $value);

      // Set in $_ENV and $_SERVER
      $_ENV[$key] = $value;
      $_SERVER[$key] = $value;
    }
  }
}

/** Values of a config.php file (a PHP file that returns an array of strings). */
function loadConfigFile($path) {
  if (!is_readable($path)) {
    return;
  }
  $values = require $path;
  if (!is_array($values)) {
    error_log('config.php must return an array: ' . $path);
    return;
  }
  foreach ($values as $key => $value) {
    if (is_string($key) && preg_match('/^[A-Za-z0-9_]+$/', $key) && is_scalar($value)) {
      $_ENV[$key] = (string)$value;
      $_SERVER[$key] = (string)$value;
    }
  }
}

$openblogRoot = dirname(__DIR__, 2);   // the folder that holds app/, data/, config.php and .env

loadConfigFile($openblogRoot . '/config.php');

if (is_file($openblogRoot . '/.env')) {
  try {
    loadEnv($openblogRoot . '/.env');
  } catch (Exception $e) {
    error_log('Error loading .env file: ' . $e->getMessage());
  }
}
