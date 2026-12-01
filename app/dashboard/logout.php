<?php
// Log out: POST only (a link or an image on another site can't log you out)
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/same_origin.php';
require_once __DIR__ . '/../includes/admin_auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  header('Location: ' . adminHomePath(), true, 302);
  exit;
}
requireSameOrigin();
adminLogout();
header('Location: ' . adminLoginPath(), true, 303);
exit;
