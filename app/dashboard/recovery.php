<?php
// Dashboard page: make a new recovery key (it replaces the old one and is shown once).
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/same_origin.php';
require_once __DIR__ . '/../includes/recovery_key.php';

$session = requireLogin();
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');

$db = new Database();
$newKey = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
  requireSameOrigin();
  $newKey = adminRecoveryGenerate($db, $session['email']);
}
$createdAt = $newKey === '' ? adminRecoveryCreatedAt($db, $session['email']) : null;

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$siteName = (string)(loadSettings()['site']['name'] ?? 'Dashboard');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title>Recovery key | <?php echo $h($siteName); ?></title>
  <style>
    :root { --bg:#fff; --fg:#222; --muted:#777; --line:#d4d4d8; --btn:#222; --btn-fg:#fff; }
    @media (prefers-color-scheme: dark) { :root { --bg:#161616; --fg:#eee; --muted:#999; --line:#3a3a3a; --btn:#eee; --btn-fg:#161616; } }
    * { box-sizing: border-box; }
    body { margin:0; background:var(--bg); color:var(--fg); font:16px/1.6 -apple-system,BlinkMacSystemFont,'Segoe UI',Helvetica,Arial,sans-serif; }
    main { max-width:520px; margin:0 auto; padding:12vh 20px 40px; }
    h1 { font-size:1.4rem; margin:0 0 .5rem; }
    p { margin:0 0 1rem; }
    .muted { color:var(--muted); font-size:.9rem; }
    .key { font:1.1rem/1.5 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; padding:.8rem 1rem; border:1px solid var(--line); border-radius:6px; word-break:break-all; user-select:all; margin-bottom:1rem; }
    button { padding:.7rem 1rem; border:0; border-radius:6px; background:var(--btn); color:var(--btn-fg); font:inherit; cursor:pointer; }
    a { color:inherit; }
  </style>
</head>
<body>
<main>
  <h1>Recovery key</h1>
  <?php if ($newKey !== ''): ?>
    <p>Your new recovery key. <strong>It is shown only now.</strong> Store it in a password manager.</p>
    <div class="key"><?php echo $h($newKey); ?></div>
    <p class="muted">It works once, on the login page under &ldquo;Use a recovery key&rdquo;, and replaces any older key.</p>
  <?php else: ?>
    <p>If your email stops working, a recovery key gets you into the dashboard without it. A key works once and is replaced by a new one when you use it.</p>
    <p class="muted"><?php echo $createdAt ? 'A key made on ' . $h($createdAt) . ' (UTC) is active. Making a new one replaces it.' : 'There is no active recovery key.'; ?></p>
    <form method="POST" action="">
      <button type="submit"><?php echo $createdAt ? 'Make a new recovery key' : 'Make a recovery key'; ?></button>
    </form>
  <?php endif; ?>
  <p class="muted" style="margin-top:2rem"><a href="./">Back to the dashboard</a></p>
</main>
</body>
</html>
