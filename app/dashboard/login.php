<?php
// Dashboard login: ask for a link (POST email), open the emailed link (GET ?token=) and confirm with a button (POST token).
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/same_origin.php';
require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/recovery_key.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$state = 'form';           // form | sent | ratelimit | confirm | invalid | error | recover | badkey | newkey
$newKey = '';
$tokenEmail = '';
$token = '';
$sendTo = '';

try {
  $db = new Database();
  adminEnsureSchema($db);

  if ($method === 'POST') {
    requireSameOrigin();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'confirm') {
      // the button on the confirm page: use the token up and start the session
      $email = adminConsumeToken($db, (string)($_POST['token'] ?? ''));
      if ($email === null) {
        http_response_code(400);
        $state = 'invalid';
      } else {
        adminStartSession($db, $email);
        header('Location: ' . adminHomePath(), true, 303);
        exit;
      }
    } elseif ($action === 'recover') {
      // recovery key (no email needed): works once, and a fresh key is shown right away
      $state = 'recover';
      if (adminRateLimited($db, 'rec', adminIpHash(), ADMIN_RECOVERY_IP_LIMIT)) {
        $state = 'ratelimit';
      } else {
        $email = adminRecoveryConsume($db, (string)($_POST['recovery_key'] ?? ''));
        if ($email === null) {
          http_response_code(400);
          $state = 'badkey';
        } else {
          adminStartSession($db, $email);
          $newKey = adminRecoveryGenerate($db, $email);
          $state = 'newkey';
        }
      }
    } else {
      // ask for a link: the answer is the same for every address
      $email = strtolower(trim((string)($_POST['email'] ?? '')));
      $state = 'sent';
      if (adminRateLimited($db, 'ip', adminIpHash(), ADMIN_IP_LIMIT)) {
        $state = 'ratelimit';
      } elseif (adminIsAllowed($email) && !adminRateLimited($db, 'mail', adminHash($email), ADMIN_MAIL_LIMIT)) {
        $sendTo = $email;
      } elseif (adminEmails() === []) {
        error_log('Dashboard login: ADMIN_EMAILS is empty in .env');
      }
    }
  } elseif (isset($_GET['token'])) {
    // the link in the email: only shows a button, a GET never logs anybody in
    $token = (string)$_GET['token'];
    $tokenEmail = (string)adminPeekToken($db, $token);
    if ($tokenEmail !== '') {
      $state = 'confirm';
    } else {
      http_response_code(400);
      $state = 'invalid';
    }
  } elseif (isset($_GET['recover'])) {
    $state = 'recover';
  } elseif (adminCurrentSession()) {
    header('Location: ' . adminHomePath(), true, 302);
    exit;
  }
} catch (Throwable $e) {
  error_log('Dashboard login failed: ' . $e->getMessage());
  http_response_code(500);
  $state = 'error';
  $sendTo = '';
}

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$siteName = (string)(loadSettings()['site']['name'] ?? 'Dashboard');
$messages = [
  'sent'      => ['Check your inbox', 'If this address can log in, we sent a link to it. It works once and expires in 15 minutes.'],
  'ratelimit' => ['Too many tries', 'Please try again in a while.'],
  'invalid'   => ['This link does not work', 'It may have expired or been used already. Ask for a new one below.'],
  'error'     => ['Something went wrong', 'Please try again later.'],
  'badkey'    => ['This recovery key does not work', 'Check it and try again. A key works only once.'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title>Log in | <?php echo $h($siteName); ?></title>
  <style>
    :root { --bg:#fff; --fg:#222; --muted:#777; --line:#d4d4d8; --btn:#222; --btn-fg:#fff; }
    @media (prefers-color-scheme: dark) { :root { --bg:#161616; --fg:#eee; --muted:#999; --line:#3a3a3a; --btn:#eee; --btn-fg:#161616; } }
    * { box-sizing: border-box; }
    body { margin:0; background:var(--bg); color:var(--fg); font:16px/1.6 -apple-system,BlinkMacSystemFont,'Segoe UI',Helvetica,Arial,sans-serif; }
    main { max-width:380px; margin:0 auto; padding:18vh 20px 40px; }
    h1 { font-size:1.4rem; margin:0 0 .5rem; }
    p { margin:0 0 1rem; }
    .muted { color:var(--muted); font-size:.9rem; }
    input[type=email] { width:100%; padding:.7rem .8rem; border:1px solid var(--line); border-radius:6px; background:transparent; color:inherit; font:inherit; margin-bottom:.8rem; }
    button { width:100%; padding:.7rem 1rem; border:0; border-radius:6px; background:var(--btn); color:var(--btn-fg); font:inherit; cursor:pointer; }
    .box { padding:.8rem 1rem; border:1px solid var(--line); border-radius:6px; margin-bottom:1.5rem; }
    .key { font:1.05rem/1.5 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; padding:.8rem 1rem; border:1px solid var(--line); border-radius:6px; word-break:break-all; user-select:all; margin-bottom:1rem; }
    a { color:inherit; }
  </style>
</head>
<body>
<main>
  <?php if ($state === 'confirm'): ?>
    <h1>Log in</h1>
    <p class="muted">Logging in as <?php echo $h($tokenEmail); ?></p>
    <form method="POST" action="<?php echo $h(adminLoginPath()); ?>">
      <input type="hidden" name="action" value="confirm">
      <input type="hidden" name="token" value="<?php echo $h($token); ?>">
      <button type="submit">Log in</button>
    </form>
  <?php elseif ($state === 'newkey'): ?>
    <h1>You are logged in</h1>
    <p>Your new recovery key. <strong>It is shown only now.</strong> Store it in a password manager. The key you just used no longer works.</p>
    <div class="key"><?php echo $h($newKey); ?></div>
    <form method="GET" action="<?php echo $h(adminHomePath()); ?>">
      <button type="submit">Continue to the dashboard</button>
    </form>
  <?php elseif ($state === 'recover' || $state === 'badkey'): ?>
    <?php if (isset($messages[$state])): ?>
      <div class="box">
        <strong><?php echo $h($messages[$state][0]); ?></strong><br>
        <?php echo $h($messages[$state][1]); ?>
      </div>
    <?php endif; ?>
    <h1>Recovery key</h1>
    <p class="muted">Use this when you can't get the email. A key works once.</p>
    <form method="POST" action="<?php echo $h(adminLoginPath()); ?>">
      <input type="hidden" name="action" value="recover">
      <input type="text" name="recovery_key" placeholder="XXXX-XXXX-XXXX-XXXX-XXXX-XXXX-XXXX-XXXX" autocomplete="off" autocapitalize="characters" spellcheck="false" required autofocus
             style="width:100%;padding:.7rem .8rem;border:1px solid var(--line);border-radius:6px;background:transparent;color:inherit;font:inherit;margin-bottom:.8rem;">
      <button type="submit">Log in</button>
    </form>
    <p class="muted" style="margin-top:1rem"><a href="<?php echo $h(adminLoginPath()); ?>">Back to the email login</a></p>
  <?php else: ?>
    <?php if (isset($messages[$state])): ?>
      <div class="box">
        <strong><?php echo $h($messages[$state][0]); ?></strong><br>
        <?php echo $h($messages[$state][1]); ?>
      </div>
    <?php endif; ?>
    <?php if ($state !== 'sent'): ?>
      <h1>Log in</h1>
      <p class="muted">We email you a one-time login link.</p>
      <form method="POST" action="<?php echo $h(adminLoginPath()); ?>">
        <input type="email" name="email" placeholder="Your email address" autocomplete="email" required autofocus>
        <button type="submit">Email me a login link</button>
      </form>
      <p class="muted" style="margin-top:1rem"><a href="<?php echo $h(adminLoginPath()); ?>?recover=1">Use a recovery key</a></p>
    <?php endif; ?>
  <?php endif; ?>
</main>
</body>
</html>
<?php
// Send the email after the page is delivered, so the answer takes the same time for every address
if ($sendTo !== '') {
  if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
  }
  try {
    $raw = adminCreateLoginToken($db, $sendTo);
    adminSendLoginEmail($sendTo, adminLoginUrl(['token' => $raw]));
  } catch (Throwable $e) {
    error_log('Dashboard login email failed: ' . $e->getMessage());
  }
}
