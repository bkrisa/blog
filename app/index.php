<?php
/**
 * Front controller: every page of the blog starts here.
 * The web server only has to send requests for files that don't exist to this script.
 */

// OpenBlog needs PHP 8.1+. Say so plainly instead of failing with a syntax error.
if (PHP_VERSION_ID < 80100) {
  http_response_code(500);
  echo 'OpenBlog needs PHP 8.1 or newer. This server runs PHP ' . PHP_VERSION . '.';
  exit;
}

require_once __DIR__ . '/includes/config.php';

// Nothing is set up yet (no config.php and no .env next to app/): run the web installer
if (!openblogInstalled()) {
  require __DIR__ . '/install/installer.php';
  exit;
}

require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/routes.php';
require_once __DIR__ . '/includes/pseudo_cron.php';

// Sends due newsletter emails after the page has been delivered (see includes/pseudo_cron.php)
register_shutdown_function('newsletterPseudoCron');

// PHP's built-in server (local development): deliver real static files itself
if (PHP_SAPI === 'cli-server') {
  $devPath = rawurldecode((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
  $devBase = openblogBasePath();
  if ($devBase !== '' && strncmp($devPath, $devBase . '/', strlen($devBase) + 1) === 0) {
    $devPath = substr($devPath, strlen($devBase));
  }
  if ($devPath !== '/' && is_file(__DIR__ . $devPath)
      && !preg_match('/\.(php|json|bak|db|sqlite3?|sql|env|log|md|ini|ya?ml|sh)$/i', $devPath)
      && strpos($devPath, '..') === false) {
    $devTypes = ['css' => 'text/css', 'js' => 'application/javascript', 'svg' => 'image/svg+xml', 'png' => 'image/png',
                 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'ico' => 'image/x-icon'];
    $devExt = strtolower(pathinfo($devPath, PATHINFO_EXTENSION));
    header('Content-Type: ' . ($devTypes[$devExt] ?? 'application/octet-stream'));
    readfile(__DIR__ . $devPath);
    exit;
  }
}

$route = openblogResolve($_SERVER['REQUEST_URI'] ?? '/');

if ($route['type'] === 'redirect') {
  header('Location: ' . $route['to'], true, $route['code']);
  exit;
}
if ($route['type'] === 'notfound') {
  openblogNotFound();
}

foreach ($route['get'] as $key => $value) {
  $_GET[$key] = $value;
}
$is_dashboard_page = $route['dashboard'];
$root_path = getRootPath();

require $route['file'];
