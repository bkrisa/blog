<?php
/**
 * Dashboard login with magic links (no passwords, no Tailscale).
 *
 * .env:
 *   ADMIN_EMAILS=you@example.com            (comma separated; only these addresses can log in)
 *   optional: ADMIN_LOGIN_URL=https://example.com/blog/dashboard/login
 *             ADMIN_COOKIE_PATH=/blog/
 *
 * How it works:
 *   1. /dashboard/login: the owner types the address, a one-time link is emailed (valid 15 minutes).
 *   2. The link opens a page with a "Log in" button (POST). A mail scanner that opens the link
 *      can't use it up, because a GET never logs anybody in.
 *   3. The button creates a session (random id in a cookie, only its hash is stored, 30 days,
 *      sliding). Tokens and sessions live in the SQLite database.
 *   4. Every dashboard script starts with requireLogin().
 *
 * Emergency way in (no email needed): php scripts/login_link.php
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/mailer.php';

const ADMIN_TOKEN_TTL = 900;            // login link: 15 minutes, single use
const ADMIN_SESSION_TTL = 2592000;      // 30 days, renewed while the dashboard is used
const ADMIN_COOKIE = 'ob_admin';
const ADMIN_IP_LIMIT = 10;              // link requests per visitor and hour
const ADMIN_MAIL_LIMIT = 5;             // emails per address and hour

/** Allowed addresses from .env (lowercase). */
function adminEmails(): array {
  $list = array_map(fn($e) => strtolower(trim($e)), explode(',', mailEnv('ADMIN_EMAILS')));
  return array_values(array_filter($list, fn($e) => $e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL)));
}

function adminIsAllowed(string $email): bool {
  return in_array(strtolower(trim($email)), adminEmails(), true);
}

function adminEnsureSchema(Database $db): void {
  static $done = false;
  if ($done) {
    return;
  }
  $statements = [
    "CREATE TABLE IF NOT EXISTS login_tokens (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      token_hash VARCHAR(64) NOT NULL UNIQUE,
      email VARCHAR(254) NOT NULL,
      created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
      expires_at DATETIME NOT NULL,
      used_at DATETIME,
      ip_hash VARCHAR(64)
    )",
    "CREATE TABLE IF NOT EXISTS admin_sessions (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      token_hash VARCHAR(64) NOT NULL UNIQUE,
      email VARCHAR(254) NOT NULL,
      created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
      expires_at DATETIME NOT NULL,
      last_seen_at DATETIME DEFAULT CURRENT_TIMESTAMP,
      ip_hash VARCHAR(64),
      user_agent VARCHAR(200)
    )",
    "CREATE TABLE IF NOT EXISTS login_hits (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      kind VARCHAR(10) NOT NULL,
      key_hash VARCHAR(64) NOT NULL,
      created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )",
    "CREATE INDEX IF NOT EXISTS idx_login_hits ON login_hits(kind, key_hash, created_at)",
  ];
  foreach ($statements as $sql) {
    $db->prepare($sql)->execute();
  }
  $done = true;
}

// ---------- small helpers ----------

function adminClientIp(): string {
  // Behind Cloudflare the visitor's address is in CF-Connecting-IP
  $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
  if (!filter_var($ip, FILTER_VALIDATE_IP)) {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
  }
  return (string)$ip;
}

function adminHash(string $value): string {
  return hash('sha256', $value);
}

/** Visitor address, hashed with a secret so the database holds no raw IPs. */
function adminIpHash(): string {
  return adminHash(adminClientIp() . '|' . mailEnv('EMAIL_API_TOKEN', 'openblog'));
}

function adminIsHttps(): bool {
  return (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off')
    || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
    || str_contains($_SERVER['HTTP_CF_VISITOR'] ?? '', '"https"');
}

/** Absolute URL of the login page (used in emails). */
function adminLoginUrl(array $params = []): string {
  $url = mailEnv('ADMIN_LOGIN_URL');
  if ($url === '') {
    $all = loadSettings();
    $url = rtrim((string)($all['site']['blog_url'] ?? ''), '/') . '/dashboard/login';
  }
  return $params ? $url . '?' . http_build_query($params) : $url;
}

/** Path part of the login URL (for redirects inside the site). */
function adminLoginPath(): string {
  $path = parse_url(adminLoginUrl(), PHP_URL_PATH);
  return is_string($path) && $path !== '' ? $path : '/dashboard/login';
}

/** Where to go after logging in: the dashboard folder next to the login page. */
function adminHomePath(): string {
  $dir = rtrim(dirname(adminLoginPath()), '/');
  return $dir !== '' ? $dir . '/' : '/';
}

/** The cookie is only sent to the blog's own folder (e.g. /blog/). */
function adminCookiePath(): string {
  $path = mailEnv('ADMIN_COOKIE_PATH');
  if ($path === '') {
    $all = loadSettings();
    $path = (string)parse_url((string)($all['site']['blog_url'] ?? ''), PHP_URL_PATH);
  }
  $path = trim($path, '/');
  return $path === '' ? '/' : '/' . $path . '/';
}

function adminSetCookie(string $value, int $expires): void {
  setcookie(ADMIN_COOKIE, $value, [
    'expires' => $expires,
    'path' => adminCookiePath(),
    'secure' => adminIsHttps(),
    'httponly' => true,
    'samesite' => 'Lax',
  ]);
}

/** Rate limit: true = too many; otherwise the hit is counted. */
function adminRateLimited(Database $db, string $kind, string $key, int $limit): bool {
  adminEnsureSchema($db);
  $stmt = $db->prepare("SELECT COUNT(*) FROM login_hits WHERE kind = ? AND key_hash = ? AND created_at > datetime('now', '-1 hour')");
  $stmt->execute([$kind, $key]);
  if ((int)$stmt->fetchColumn() >= $limit) {
    return true;
  }
  $db->prepare("INSERT INTO login_hits (kind, key_hash) VALUES (?, ?)")->execute([$kind, $key]);
  return false;
}

function adminCleanup(Database $db): void {
  $db->prepare("DELETE FROM login_hits WHERE created_at < datetime('now', '-1 day')")->execute();
  $db->prepare("DELETE FROM login_tokens WHERE expires_at < datetime('now', '-1 day')")->execute();
  $db->prepare("DELETE FROM admin_sessions WHERE expires_at < CURRENT_TIMESTAMP")->execute();
}

// ---------- login links ----------

/** Creates a one-time token for an allowed address and returns the raw value (only its hash is stored). */
function adminCreateLoginToken(Database $db, string $email): string {
  adminEnsureSchema($db);
  $email = strtolower(trim($email));
  // an older unused link stops working when a new one is requested
  $db->prepare("UPDATE login_tokens SET used_at = CURRENT_TIMESTAMP WHERE email = ? AND used_at IS NULL")->execute([$email]);
  $raw = bin2hex(random_bytes(32));
  $db->prepare("INSERT INTO login_tokens (token_hash, email, expires_at, ip_hash)
                VALUES (?, ?, datetime('now', '+" . ADMIN_TOKEN_TTL . " seconds'), ?)")
     ->execute([adminHash($raw), $email, adminIpHash()]);
  return $raw;
}

function adminValidTokenFormat(string $raw): bool {
  return (bool)preg_match('/^[a-f0-9]{64}$/', $raw);
}

/** Address behind a token that can still be used (does not use it up). */
function adminPeekToken(Database $db, string $raw): ?string {
  if (!adminValidTokenFormat($raw)) {
    return null;
  }
  adminEnsureSchema($db);
  $stmt = $db->prepare("SELECT email FROM login_tokens WHERE token_hash = ? AND used_at IS NULL AND expires_at > CURRENT_TIMESTAMP");
  $stmt->execute([adminHash($raw)]);
  $email = $stmt->fetchColumn();
  return ($email && adminIsAllowed((string)$email)) ? (string)$email : null;
}

/** Uses the token up (once) and returns its address, or null. */
function adminConsumeToken(Database $db, string $raw): ?string {
  if (!adminValidTokenFormat($raw)) {
    return null;
  }
  adminEnsureSchema($db);
  $hash = adminHash($raw);
  $stmt = $db->prepare("UPDATE login_tokens SET used_at = CURRENT_TIMESTAMP
                        WHERE token_hash = ? AND used_at IS NULL AND expires_at > CURRENT_TIMESTAMP");
  $stmt->execute([$hash]);
  if ($stmt->rowCount() !== 1) {
    return null; // unknown, expired or already used
  }
  $stmt = $db->prepare("SELECT email FROM login_tokens WHERE token_hash = ?");
  $stmt->execute([$hash]);
  $email = (string)$stmt->fetchColumn();
  return adminIsAllowed($email) ? $email : null;
}

function adminSendLoginEmail(string $email, string $link): void {
  $all = loadSettings();
  $site = (string)($all['site']['name'] ?? 'your blog');
  $minutes = (int)(ADMIN_TOKEN_TTL / 60);
  $text = "Hi,\n\nUse this link to log in to the $site dashboard:\n\n$link\n\n"
        . "The link works once and expires in $minutes minutes.\n"
        . "If you did not ask for it, you can ignore this email.\n";
  $h = fn($s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  $html = '<!DOCTYPE html><html><body style="margin:0;padding:24px 16px;background:#ffffff;">'
    . '<div style="max-width:560px;margin:0 auto;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Helvetica,Arial,sans-serif;font-size:16px;line-height:1.6;color:#222222;">'
    . '<p>Hi,</p><p>Use this link to log in to the ' . $h($site) . ' dashboard:</p>'
    . '<p><a href="' . $h($link) . '" style="display:inline-block;padding:10px 18px;background:#222222;color:#ffffff;text-decoration:none;border-radius:6px;">Log in</a></p>'
    . '<p style="font-size:14px;color:#777777;">The link works once and expires in ' . $minutes . ' minutes. '
    . 'If you did not ask for it, you can ignore this email.</p>'
    . '</div></body></html>';
  sendMail([
    'to' => $email,
    'from_name' => $site,
    'subject' => 'Your login link for ' . $site,
    'text' => $text,
    'html' => $html,
  ]);
}

// ---------- sessions ----------

/** Starts a session for an address and sends the cookie. */
function adminStartSession(Database $db, string $email): void {
  adminEnsureSchema($db);
  adminCleanup($db);
  $raw = bin2hex(random_bytes(32));
  $db->prepare("INSERT INTO admin_sessions (token_hash, email, expires_at, ip_hash, user_agent)
                VALUES (?, ?, datetime('now', '+" . ADMIN_SESSION_TTL . " seconds'), ?, ?)")
     ->execute([adminHash($raw), strtolower($email), adminIpHash(), substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200)]);
  adminSetCookie($raw, time() + ADMIN_SESSION_TTL);
}

/** The logged-in session ['email' => …] or null. */
function adminCurrentSession(): ?array {
  static $cache = false;
  if ($cache !== false) {
    return $cache;
  }
  $cache = null;
  $raw = (string)($_COOKIE[ADMIN_COOKIE] ?? '');
  if (!adminValidTokenFormat($raw)) {
    return null;
  }
  try {
    $db = new Database();
    adminEnsureSchema($db);
    $stmt = $db->prepare("SELECT id, email, CAST(strftime('%s','now') - strftime('%s', last_seen_at) AS INTEGER) AS idle
                          FROM admin_sessions WHERE token_hash = ? AND expires_at > CURRENT_TIMESTAMP");
    $stmt->execute([adminHash($raw)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || !adminIsAllowed((string)$row['email'])) { // removing the address from .env logs it out
      return null;
    }
    if ((int)$row['idle'] > 86400) { // renew once a day while in use
      $db->prepare("UPDATE admin_sessions SET last_seen_at = CURRENT_TIMESTAMP,
                    expires_at = datetime('now', '+" . ADMIN_SESSION_TTL . " seconds') WHERE id = ?")->execute([$row['id']]);
      adminSetCookie($raw, time() + ADMIN_SESSION_TTL);
    }
    $cache = ['email' => (string)$row['email']];
  } catch (Throwable $e) {
    error_log('Dashboard login check failed: ' . $e->getMessage());
  }
  return $cache;
}

function adminLogout(): void {
  $raw = (string)($_COOKIE[ADMIN_COOKIE] ?? '');
  if (adminValidTokenFormat($raw)) {
    try {
      (new Database())->prepare("DELETE FROM admin_sessions WHERE token_hash = ?")->execute([adminHash($raw)]);
    } catch (Throwable $e) {
      error_log('Dashboard logout failed: ' . $e->getMessage());
    }
  }
  adminSetCookie('', time() - 3600);
}

/**
 * Put this at the top of every dashboard script (replaces verifyTailscaleAccess()).
 * Not logged in: page requests go to the login page, everything else gets a plain 401.
 */
function requireLogin(): array {
  $session = adminCurrentSession();
  if ($session) {
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    return $session;
  }
  $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
  $wantsPage = in_array($method, ['GET', 'HEAD'], true)
    && stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') === false
    && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === '';
  if ($wantsPage) {
    header('Location: ' . adminLoginPath(), true, 302);
  } else {
    http_response_code(401);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Login required.';
  }
  exit;
}
