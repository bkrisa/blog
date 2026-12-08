<?php
// Makes a new recovery key (the older one of the same address stops working) and prints it.
//   php scripts/recovery_key.php [address]      (default: the first address in ADMIN_EMAILS)
// Use it on the login page ("Use a recovery key"). It works once. Store it in a password manager.
if (PHP_SAPI !== 'cli') {
  http_response_code(404);
  exit;
}
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/recovery_key.php';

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

$key = adminRecoveryGenerate(new Database(), $email);
echo "Recovery key for $email (works once; an older key of this address no longer works):\n\n";
echo "  $key\n\n";
echo "Store it somewhere safe. It is not saved anywhere on the server in readable form.\n";
