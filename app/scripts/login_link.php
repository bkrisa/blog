<?php
// Emergency way in: prints a one-time login link (valid 15 minutes) without sending any email.
//   php scripts/login_link.php [address]      (default: the first address in ADMIN_EMAILS)
if (PHP_SAPI !== 'cli') {
  http_response_code(404);
  exit;
}
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/admin_auth.php';

$emails = adminEmails();
if ($emails === []) {
  fwrite(STDERR, "ADMIN_EMAILS is empty or missing in .env\n");
  exit(1);
}
$email = strtolower(trim($argv[1] ?? $emails[0]));
if (!adminIsAllowed($email)) {
  fwrite(STDERR, "$email is not in ADMIN_EMAILS\n");
  exit(1);
}

$db = new Database();
$raw = adminCreateLoginToken($db, $email);
echo "Login link for $email (works once, expires in " . (ADMIN_TOKEN_TTL / 60) . " minutes):\n\n";
echo adminLoginUrl(['token' => $raw]) . "\n\n";
