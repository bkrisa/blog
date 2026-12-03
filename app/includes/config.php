<?php
// Load environment variables and functions
require_once __DIR__ . '/env.php';
require_once __DIR__ . '/breadcrumbs.php';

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

// The public pages use no PHP session (no cookie for visitors)
