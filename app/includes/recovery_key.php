<?php
/**
 * Recovery key: a way into the dashboard when email doesn't work (no SMTP set up yet, provider down,
 * lost mailbox). It is a long random key that works ONCE. Logging in with it shows a fresh key
 * right away, so there is always a next one. Only the hash of a key is stored.
 *
 * Make one: the installer, the dashboard page "dashboard/recovery", or on the server:
 *   php scripts/recovery_key.php
 * Use one: on the login page, "Use a recovery key".
 */
require_once __DIR__ . '/admin_auth.php';

const ADMIN_RECOVERY_IP_LIMIT = 5;      // recovery key attempts per visitor and hour
const ADMIN_RECOVERY_LENGTH = 32;       // characters (160 bits), shown in groups of 4

function adminRecoveryEnsureSchema(Database $db): void {
  static $done = false;
  if ($done) {
    return;
  }
  $db->prepare("CREATE TABLE IF NOT EXISTS admin_recovery (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    key_hash VARCHAR(64) NOT NULL UNIQUE,
    email VARCHAR(254) NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    used_at DATETIME
  )")->execute();
  $done = true;
}

/** Upper case, letters A-Z and digits 2-7 only (the characters keys are made of). */
function adminRecoveryNormalize(string $input): string {
  return strtoupper((string)preg_replace('/[^A-Za-z2-7]/', '', $input));
}

/**
 * Creates a new key for an address (an older key of the same address stops working) and returns it,
 * formatted like ABCD-EFGH-... This is the only time the key is visible.
 */
function adminRecoveryGenerate(Database $db, string $email): string {
  adminRecoveryEnsureSchema($db);
  $email = strtolower(trim($email));

  $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  $bits = '';
  foreach (str_split(random_bytes(20)) as $char) {
    $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
  }
  $key = '';
  foreach (str_split($bits, 5) as $chunk) {
    $key .= $alphabet[bindec($chunk)];
  }

  $db->prepare("DELETE FROM admin_recovery WHERE email = ?")->execute([$email]);
  $db->prepare("INSERT INTO admin_recovery (key_hash, email) VALUES (?, ?)")->execute([adminHash($key), $email]);

  return implode('-', str_split($key, 4));
}

/** Uses the key up (once) and returns the address it belongs to, or null. */
function adminRecoveryConsume(Database $db, string $input): ?string {
  $key = adminRecoveryNormalize($input);
  if (strlen($key) !== ADMIN_RECOVERY_LENGTH) {
    return null;
  }
  adminRecoveryEnsureSchema($db);
  $hash = adminHash($key);
  $stmt = $db->prepare("UPDATE admin_recovery SET used_at = CURRENT_TIMESTAMP WHERE key_hash = ? AND used_at IS NULL");
  $stmt->execute([$hash]);
  if ($stmt->rowCount() !== 1) {
    return null; // unknown or already used
  }
  $stmt = $db->prepare("SELECT email FROM admin_recovery WHERE key_hash = ?");
  $stmt->execute([$hash]);
  $email = (string)$stmt->fetchColumn();
  return adminIsAllowed($email) ? $email : null; // removing the address from .env disables its key too
}

/** When the unused key of an address was made (null = none). */
function adminRecoveryCreatedAt(Database $db, string $email): ?string {
  adminRecoveryEnsureSchema($db);
  $stmt = $db->prepare("SELECT created_at FROM admin_recovery WHERE email = ? AND used_at IS NULL");
  $stmt->execute([strtolower(trim($email))]);
  $value = $stmt->fetchColumn();
  return $value ? (string)$value : null;
}
