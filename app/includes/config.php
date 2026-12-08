<?php
// Load environment variables (config.php / .env outside the web root) and functions
require_once __DIR__ . '/env.php';
require_once __DIR__ . '/breadcrumbs.php';

/** True once the web installer (or you, by hand) has made config.php or .env. Until then, index.php runs the installer. */
function openblogInstalled(): bool {
  $root = dirname(__DIR__, 2);
  return is_file($root . '/config.php') || is_file($root . '/.env');
}

// Site settings
$config = [
  'database' => [
    'path' => $_ENV['DB_PATH'] ?? dirname(__DIR__, 2) . '/data/blog.db',
  ],
];

// Global configuration
$GLOBALS['config'] = $config;

// Character encoding
ini_set('default_charset', 'UTF-8');

// The public pages use no PHP session (no cookie for visitors).
// The dashboard login keeps its own sessions in the database (see admin_auth.php).
