<?php
/**
 * OpenBlog web installer.
 *
 * Runs only while there is no config.php and no .env next to app/ (index.php includes this file then).
 * Three short steps: checks, your blog, email (optional). At the end it creates
 *   ../data/<random>.db   the SQLite database
 *   ../config.php         settings that must not be public (database path, admin address, email login)
 *   app/settings.json     the site settings (editable in the dashboard later)
 * logs you in, shows your recovery key once, and from then on /install is a 404.
 */
require_once __DIR__ . '/../includes/config.php';

if (openblogInstalled()) {
  http_response_code(404);
  exit;
}

require_once __DIR__ . '/../includes/mailer.php';

// ---------- helpers ----------

function ins_h($v): string {
  return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ins_root(): string {
  return dirname(__DIR__, 2);
}

function ins_is_https(): bool {
  return (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off')
    || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
    || str_contains($_SERVER['HTTP_CF_VISITOR'] ?? '', '"https"');
}

/** URL the visitor used, without index.php and trailing slash: a good first guess for blog_url. */
function ins_guess_blog_url(): string {
  $path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
  $path = preg_replace('#/index\.php$#', '', $path);
  $path = rtrim($path, '/');
  return (ins_is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $path;
}

function ins_valid_url(string $v): bool {
  return (bool)filter_var($v, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $v);
}

function ins_json(array $data, int $code = 200): never {
  http_response_code($code);
  header('Content-Type: application/json; charset=UTF-8');
  header('Cache-Control: no-store');
  echo json_encode($data);
  exit;
}

/** The checks that PHP can do on its own. Each: [label, ok, note, required]. */
function ins_checks(): array {
  $root = ins_root();
  $app = dirname(__DIR__);
  $dataDir = $root . '/data';
  $dataOk = is_dir($dataDir) ? is_writable($dataDir) : is_writable($root);
  $settingsFile = $app . '/settings.json';
  $settingsOk = file_exists($settingsFile) ? is_writable($settingsFile) : is_writable($app);
  $uploads = $app . '/uploads';
  $uploadsOk = is_dir($uploads) ? is_writable($uploads) : is_writable($app);

  return [
    ['PHP 8.1 or newer', version_compare(PHP_VERSION, '8.1.0', '>='), 'You have ' . PHP_VERSION . '.', true],
    ['SQLite (pdo_sqlite)', extension_loaded('pdo_sqlite'), 'Needed for the database.', true],
    ['mbstring', extension_loaded('mbstring'), 'Needed for text handling.', true],
    ['OpenSSL', extension_loaded('openssl'), 'Needed to send email securely.', true],
    ['GD (image library)', extension_loaded('gd'), 'Optional: converts uploaded images to WebP.', false],
    ['Can create the data folder', $dataOk, 'The folder next to app/ (' . $root . ') must be writable, so the database and config.php stay outside the web root.', true],
    ['Can save settings.json', $settingsOk, 'app/settings.json (or the app/ folder) must be writable.', true],
    ['Can save uploads', $uploadsOk, 'app/uploads (or the app/ folder) must be writable, for images in posts.', false],
  ];
}

/** The email settings for a chosen mode, as .env-style keys. Returns [values, error]. */
function ins_email_values(array $in): array {
  $mode = (string)($in['email_mode'] ?? 'skip');
  $from = trim((string)($in['email_from'] ?? ''));

  if ($mode === 'skip') {
    return [[], null];
  }
  if (filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
    return [[], 'Enter a valid "send from" address.'];
  }

  if ($mode === 'cloudflare') {
    $token = trim((string)($in['cf_token'] ?? ''));
    if ($token === '') {
      return [[], 'Enter your Cloudflare API token.'];
    }
    return [['EMAIL_FROM' => $from, 'EMAIL_API_TOKEN' => $token], null];
  }

  if ($mode === 'smtp') {
    $host = trim((string)($in['smtp_host'] ?? ''));
    $port = (int)($in['smtp_port'] ?? 0);
    $secure = (string)($in['smtp_secure'] ?? 'auto');
    if ($host === '' || !preg_match('/^[A-Za-z0-9.-]+$/', $host)) {
      return [[], 'Enter the SMTP server name, for example smtp.example.com.'];
    }
    if ($port < 1 || $port > 65535) {
      return [[], 'Enter the SMTP port, for example 587.'];
    }
    if (!in_array($secure, ['auto', 'ssl', 'tls', 'none'], true)) {
      return [[], 'Choose how the connection is encrypted.'];
    }
    $values = ['EMAIL_FROM' => $from, 'EMAIL_SMTP_HOST' => $host, 'EMAIL_SMTP_PORT' => (string)$port];
    if ($secure !== 'auto') {
      $values['EMAIL_SMTP_SECURE'] = $secure;
    }
    $user = trim((string)($in['smtp_user'] ?? ''));
    $pass = (string)($in['smtp_pass'] ?? '');
    if ($user !== '') {
      $values['EMAIL_SMTP_USER'] = $user;
      $values['EMAIL_SMTP_PASSWORD'] = $pass;
    }
    return [$values, null];
  }

  return [[], 'Choose how to send email.'];
}

/** Sends one test email with the given settings. Returns null on success or an error text. */
function ins_send_test(array $emailValues, string $to, string $siteName): ?string {
  foreach ($emailValues as $key => $value) {
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
  }
  try {
    sendMail([
      'to' => $to,
      'from_name' => $siteName,
      'subject' => 'OpenBlog test email',
      'text' => "It works. Your blog can send email.\n",
      'html' => '<p>It works. Your blog can send email.</p>',
    ]);
    return null;
  } catch (MailException $e) {
    return $e->getMessage();
  }
}

/** settings.json for a new blog: the example file when there is one, else sensible defaults. */
function ins_settings(array $site): array {
  $example = dirname(__DIR__) . '/settings.example.json';
  $s = null;
  if (is_readable($example)) {
    $s = json_decode((string)file_get_contents($example), true);
  }
  if (!is_array($s)) {
    $s = [
      'design' => ['colors' => ['main' => '#188ddb', 'heading' => '#282828', 'text' => '#6d6d6d', 'bg' => '#ffffff'], 'fonts' => ['primary' => 'Arial']],
      'head' => [],
      'social_links' => [],
    ];
  }

  $blog = rtrim($site['blog_url'], '/');
  $origin = $site['base_url'];
  $s['site'] = array_merge($s['site'] ?? [], [
    'name' => $site['name'],
    'base_url' => $origin,
    'blog_url' => $blog,
  ]);
  $s['author'] = array_merge($s['author'] ?? [], ['name' => $site['author'], 'description' => '']);
  $s['navigation'] = [
    ['label' => 'home', 'url' => $blog],
    ['label' => 'rss', 'url' => $blog . '/rss'],
  ];
  $s['newsletter'] = array_merge($s['newsletter'] ?? [], [
    'enabled' => $site['newsletter'],
    'from_name' => $site['name'],
    'reply_to' => $site['admin_email'],
  ]);
  return $s;
}

/** Text of config.php. */
function ins_config_text(array $values): string {
  $lines = ["<?php", "// Written by the OpenBlog installer. Keep this file outside the web root (it is: it sits next to app/).",
            "// Edit it by hand if you need to; a .env file next to it overrides these values.", "return ["];
  foreach ($values as $key => $value) {
    $lines[] = '  ' . var_export($key, true) . ' => ' . var_export((string)$value, true) . ',';
  }
  $lines[] = "];";
  return implode("\n", $lines) . "\n";
}

/** Creates everything. Returns [recoveryKey, dashboardUrl]. Throws RuntimeException with a readable message. */
function ins_install(array $site, array $emailValues): array {
  $root = ins_root();
  $app = dirname(__DIR__);
  $dataDir = $root . '/data';
  $created = [];   // files to remove again if something fails

  // loaded here, not at the top: these need the settings, which don't exist before the install
  require_once __DIR__ . '/../includes/database.php';
  require_once __DIR__ . '/../includes/admin_auth.php';
  require_once __DIR__ . '/../includes/recovery_key.php';

  try {
    if (!is_dir($dataDir) && !@mkdir($dataDir, 0750)) {
      throw new RuntimeException('Cannot create the data folder ' . $dataDir . '. Make ' . $root . ' writable for PHP, or create the folder yourself.');
    }
    // Belt and braces for Apache: the folder is outside the web root, but if it ever isn't, deny access.
    if (!is_file($dataDir . '/.htaccess')) {
      @file_put_contents($dataDir . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");
    }

    // database
    $dbFile = $dataDir . '/blog-' . bin2hex(random_bytes(6)) . '.db';
    $created[] = $dbFile;
    $GLOBALS['config']['database']['path'] = $dbFile;
    $db = new Database();
    $db->initializeDatabase();
    $db->ensureSchema();

    // settings.json (keep an existing one: it may belong to an earlier attempt of this install)
    $settingsFile = $app . '/settings.json';
    if (!is_file($settingsFile)) {
      $json = json_encode(ins_settings($site), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
      if (@file_put_contents($settingsFile, $json . "\n", LOCK_EX) === false) {
        throw new RuntimeException('Cannot write ' . $settingsFile . '. Make it (or the app/ folder) writable for PHP.');
      }
      $created[] = $settingsFile;
    } else {
      // an earlier attempt left a file: update the fields of this form
      $existing = json_decode((string)file_get_contents($settingsFile), true);
      $new = ins_settings($site);
      if (is_array($existing)) {
        $new = array_replace_recursive($existing, ['site' => $new['site'], 'author' => $new['author'], 'newsletter' => $new['newsletter']]);
      }
      if (@file_put_contents($settingsFile, json_encode($new, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", LOCK_EX) === false) {
        throw new RuntimeException('Cannot write ' . $settingsFile . '.');
      }
    }

    // from here on the admin address and email login are known to the app
    $values = ['DB_PATH' => $dbFile, 'ADMIN_EMAILS' => $site['admin_email']] + $emailValues;
    foreach ($values as $key => $value) {
      $_ENV[$key] = $value;
      $_SERVER[$key] = $value;
    }

    $recoveryKey = adminRecoveryGenerate($db, $site['admin_email']);
    adminStartSession($db, $site['admin_email']);

    // config.php last: its existence is what "installed" means. 'x' = fail if someone else just made it.
    $configFile = $root . '/config.php';
    $handle = @fopen($configFile, 'x');
    if ($handle === false) {
      throw new RuntimeException(is_file($configFile)
        ? 'Another installation has just finished. Reload this page.'
        : 'Cannot write ' . $configFile . '. Make ' . $root . ' writable for PHP.');
    }
    fwrite($handle, ins_config_text($values));
    fclose($handle);
    @chmod($configFile, 0640);
  } catch (Throwable $e) {
    foreach ($created as $file) {
      @unlink($file);
      @unlink($file . '-wal');
      @unlink($file . '-shm');
    }
    throw $e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), 0, $e);
  }

  return [$recoveryKey, rtrim($site['blog_url'], '/') . '/dashboard/'];
}

// ---------- request handling ----------

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');

// "Does the pretty-URL rewrite work?" The browser asks for a URL that does not exist as a file:
// if this answer comes back, the web server hands unknown URLs to index.php.
$requestPath = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (str_ends_with($requestPath, '/ob-rewrite-probe')) {
  header('Content-Type: text/plain; charset=UTF-8');
  echo 'openblog-rewrite-ok';
  exit;
}

// Browsers also ask for favicons and the like: answer those with a plain 404 (no session, no probe file)
if (preg_match('#\.(ico|png|jpe?g|gif|svg|webp|css|js|map|txt|xml|woff2?)$#i', $requestPath)) {
  http_response_code(404);
  exit;
}

session_name('ob_install');
session_set_cookie_params(['path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => ins_is_https()]);
session_start();
if (empty($_SESSION['csrf'])) {
  $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
$S = &$_SESSION;
$S += ['site' => [], 'email' => [], 'probe' => '', 'test_ok' => ''];

$errors = [];
$step = 1;
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$in = $method === 'POST' ? $_POST : [];

// clean up old probe files of abandoned runs
foreach (glob(ins_root() . '/ob-probe-*.txt') ?: [] as $old) {
  if (@filemtime($old) < time() - 3600) {
    @unlink($old);
  }
}

if ($method === 'POST') {
  if (!hash_equals($S['csrf'], (string)($in['csrf'] ?? ''))) {
    http_response_code(400);
    exit('The form has expired. Reload the page and try again.');
  }
  $at = (string)($in['step'] ?? '');
  $action = (string)($in['action'] ?? '');

  if ($action === 'test_email') {
    [$values, $err] = ins_email_values($in);
    if ($err !== null || $values === []) {
      ins_json(['ok' => false, 'message' => $err ?? 'Nothing to test.']);
    }
    $to = (string)($S['site']['admin_email'] ?? '');
    $err = ins_send_test($values, $to, (string)($S['site']['name'] ?? 'OpenBlog'));
    if ($err === null) {
      $S['test_ok'] = hash('sha256', json_encode($values));
      ins_json(['ok' => true, 'message' => 'Sent. Check the inbox of ' . $to . '.']);
    }
    ins_json(['ok' => false, 'message' => $err]);
  }

  if ($at === '1') {
    // checks passed in the browser (rewrite and root probes) and on the server
    $failed = array_filter(ins_checks(), fn($c) => $c[3] && !$c[1]);
    if ($failed) {
      $errors[] = 'Some requirements are not met yet.';
      $step = 1;
    } elseif (($in['probes_ok'] ?? '') !== '1') {
      $errors[] = 'The web server checks have not passed.';
      $step = 1;
    } else {
      foreach (glob(ins_root() . '/ob-probe-*.txt') ?: [] as $f) {
        @unlink($f);
      }
      $S['probe'] = '';
      $step = 2;
    }
  } elseif ($at === '2') {
    $name = trim((string)($in['name'] ?? ''));
    $blogUrl = rtrim(trim((string)($in['blog_url'] ?? '')), '/');
    $author = trim((string)($in['author'] ?? ''));
    $adminEmail = strtolower(trim((string)($in['admin_email'] ?? '')));
    $S['site'] = ['name' => $name, 'blog_url' => $blogUrl, 'author' => $author, 'admin_email' => $adminEmail];
    $step = 2;
    if ($name === '' || mb_strlen($name) > 100) {
      $errors[] = 'Enter a name for your blog (up to 100 characters).';
    }
    if (!ins_valid_url($blogUrl)) {
      $errors[] = 'The blog address must start with http:// or https://.';
    }
    if (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
      $errors[] = 'Enter a valid email address for the admin.';
    }
    if (!$errors) {
      $step = 3;
    }
  } elseif ($at === '3') {
    $step = 3;
    $S['email'] = array_intersect_key($in, array_flip(['email_mode', 'email_from', 'cf_token', 'smtp_host', 'smtp_port', 'smtp_secure', 'smtp_user', 'smtp_pass']));
    [$values, $err] = ins_email_values($in);
    if ($err !== null) {
      $errors[] = $err;
    } elseif ($values !== [] && $S['test_ok'] !== hash('sha256', json_encode($values)) && ($in['skip_test'] ?? '') !== '1') {
      $errors[] = 'Send the test email first, or tick "Save without testing".';
    }
    if (!$errors) {
      $site = $S['site'];
      $site['author'] = $site['author'] !== '' ? $site['author'] : $site['name'];
      $site['base_url'] = (string)(preg_match('#^(https?://[^/]+)#i', $site['blog_url'], $m) ? $m[1] : $site['blog_url']);
      $site['newsletter'] = $values !== [];
      try {
        [$recoveryKey, $dashboardUrl] = ins_install($site, $values);
        $step = 4;
        $S = [];
        session_destroy();
      } catch (RuntimeException $e) {
        $errors[] = $e->getMessage();
      }
    }
  }
} else {
  // a fresh visit: start at the beginning
  $S['site'] = $S['site'] ?: [];
}

// the probe file for step 1 (written next to app/, fetched from the browser by its parent URL)
$probe = '';
if ($step === 1) {
  $probe = bin2hex(random_bytes(8));
  $S['probe'] = $probe;
  @file_put_contents(ins_root() . '/ob-probe-' . $probe . '.txt', $probe);
}

$site = $S['site'] ?? [];
$em = $S['email'] ?? [];
$e = fn(string $k, string $d = '') => ins_h($em[$k] ?? $d);
$checks = $step === 1 ? ins_checks() : [];
$blockers = array_filter($checks, fn($c) => $c[3] && !$c[1]);
$csrf = $_SESSION['csrf'] ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title>Install OpenBlog</title>
  <style>
    :root { --bg:#fff; --fg:#222; --muted:#777; --line:#d4d4d8; --btn:#222; --btn-fg:#fff; --ok:#1a7f37; --bad:#c62828; --warn:#9a6700; }
    @media (prefers-color-scheme: dark) { :root { --bg:#161616; --fg:#eee; --muted:#999; --line:#3a3a3a; --btn:#eee; --btn-fg:#161616; --ok:#4ac26b; --bad:#ff6b6b; --warn:#e3b341; } }
    * { box-sizing: border-box; }
    body { margin:0; background:var(--bg); color:var(--fg); font:16px/1.6 -apple-system,BlinkMacSystemFont,'Segoe UI',Helvetica,Arial,sans-serif; }
    main { max-width:560px; margin:0 auto; padding:8vh 20px 60px; }
    h1 { font-size:1.5rem; margin:0 0 .25rem; }
    h2 { font-size:1.1rem; margin:1.6rem 0 .4rem; }
    p { margin:0 0 1rem; }
    .muted { color:var(--muted); font-size:.9rem; }
    label { display:block; font-weight:600; margin:1rem 0 .25rem; font-size:.95rem; }
    input[type=text], input[type=email], input[type=url], input[type=password], input[type=number], select {
      width:100%; padding:.65rem .8rem; border:1px solid var(--line); border-radius:6px; background:transparent; color:inherit; font:inherit; }
    .row { display:flex; gap:.75rem; } .row > * { flex:1; }
    button, .btn { display:inline-block; padding:.7rem 1.2rem; border:0; border-radius:6px; background:var(--btn); color:var(--btn-fg); font:inherit; cursor:pointer; text-decoration:none; }
    button.secondary { background:transparent; color:inherit; border:1px solid var(--line); }
    button[disabled] { opacity:.45; cursor:not-allowed; }
    ul.checks { list-style:none; padding:0; margin:1rem 0; }
    ul.checks li { padding:.45rem 0; border-bottom:1px solid var(--line); }
    .ok { color:var(--ok); } .bad { color:var(--bad); } .warn { color:var(--warn); }
    .box { padding:.8rem 1rem; border:1px solid var(--line); border-radius:6px; margin:1rem 0; }
    .box.err { border-color:var(--bad); }
    .key { font:1.1rem/1.5 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; padding:.8rem 1rem; border:1px solid var(--line); border-radius:6px; word-break:break-all; user-select:all; margin-bottom:1rem; }
    .steps { color:var(--muted); font-size:.85rem; margin-bottom:1.5rem; }
    .hidden { display:none; }
    .actions { margin-top:1.5rem; display:flex; gap:.75rem; align-items:center; }
  </style>
</head>
<body>
<main>
  <h1>Install OpenBlog</h1>
  <?php if ($step < 4): ?><div class="steps">Step <?php echo (int)$step; ?> of 3</div><?php endif; ?>

  <?php foreach ($errors as $msg): ?>
    <div class="box err"><?php echo ins_h($msg); ?></div>
  <?php endforeach; ?>

<?php if ($step === 1): ?>
  <p><strong>Finish the installation right away.</strong> Until it is done, whoever opens this page first can set up this blog.</p>
  <h2>Checks</h2>
  <ul class="checks">
    <?php foreach ($checks as [$label, $ok, $note, $required]): ?>
      <li>
        <span class="<?php echo $ok ? 'ok' : ($required ? 'bad' : 'warn'); ?>"><?php echo $ok ? '&#10003;' : ($required ? '&#10007;' : '!'); ?></span>
        <?php echo ins_h($label); ?>
        <?php if (!$ok): ?><div class="muted"><?php echo ins_h($note); ?></div><?php endif; ?>
      </li>
    <?php endforeach; ?>
    <li id="chk-rewrite"><span class="muted">&hellip;</span> Pretty URLs work <div class="muted hidden" id="chk-rewrite-note">Unknown addresses must be handed to index.php. On Apache this needs mod_rewrite and AllowOverride All (see .htaccess); on nginx and Caddy see the README.</div></li>
    <li id="chk-root"><span class="muted">&hellip;</span> The web server shows only the app/ folder <div class="muted hidden" id="chk-root-note">The web root points above app/, so config.php and the database would be downloadable. Point your web server's document root at the app/ folder, then reload this page.</div></li>
  </ul>
  <form method="POST" id="f1">
    <input type="hidden" name="csrf" value="<?php echo ins_h($csrf); ?>">
    <input type="hidden" name="step" value="1">
    <input type="hidden" name="probes_ok" id="probes_ok" value="">
    <div class="actions">
      <button type="submit" id="go1" disabled <?php echo $blockers ? 'data-blocked="1"' : ''; ?>>Continue</button>
      <button type="button" class="secondary" onclick="location.reload()">Check again</button>
    </div>
  </form>
  <script>
  (function () {
    var rewriteOk = null, rootOk = null;
    function mark(id, ok) {
      var li = document.getElementById(id), s = li.querySelector('span');
      s.className = ok ? 'ok' : 'bad'; s.innerHTML = ok ? '&#10003;' : '&#10007;';
      if (!ok) { document.getElementById(id + '-note').classList.remove('hidden'); }
    }
    function done() {
      if (rewriteOk === null || rootOk === null) { return; }
      var good = rewriteOk && rootOk;
      document.getElementById('probes_ok').value = good ? '1' : '';
      var b = document.getElementById('go1');
      b.disabled = !good || b.hasAttribute('data-blocked');
    }
    var dir = location.pathname.replace(/\/?$/, '/');
    fetch(dir + 'ob-rewrite-probe', { cache: 'no-store' })
      .then(function (r) { return r.text(); })
      .then(function (t) { rewriteOk = t.trim() === 'openblog-rewrite-ok'; })
      .catch(function () { rewriteOk = false; })
      .then(function () { mark('chk-rewrite', rewriteOk); done(); });
    // a harmless random file sits NEXT TO app/. If the web server can reach it from the parent address,
    // the document root is too high and private files would be public.
    var probeUrl = new URL('../ob-probe-<?php echo ins_h($probe); ?>.txt', location.href).href;
    fetch(probeUrl, { cache: 'no-store' })
      .then(function (r) { return r.ok ? r.text() : ''; })
      .then(function (t) { rootOk = t.trim() !== '<?php echo ins_h($probe); ?>'; })
      .catch(function () { rootOk = true; })
      .then(function () { mark('chk-root', rootOk); done(); });
  })();
  </script>

<?php elseif ($step === 2): ?>
  <h2>Your blog</h2>
  <form method="POST">
    <input type="hidden" name="csrf" value="<?php echo ins_h($csrf); ?>">
    <input type="hidden" name="step" value="2">
    <label for="name">Blog name</label>
    <input type="text" id="name" name="name" value="<?php echo ins_h($site['name'] ?? ''); ?>" maxlength="100" required autofocus>
    <label for="blog_url">Blog address</label>
    <input type="url" id="blog_url" name="blog_url" value="<?php echo ins_h($site['blog_url'] ?? ins_guess_blog_url()); ?>" required>
    <div class="muted">Where the blog lives, for example https://example.com or https://example.com/blog. No slash at the end.</div>
    <label for="author">Your name</label>
    <input type="text" id="author" name="author" value="<?php echo ins_h($site['author'] ?? ''); ?>" placeholder="Shown under your posts">
    <label for="admin_email">Your email address</label>
    <input type="email" id="admin_email" name="admin_email" value="<?php echo ins_h($site['admin_email'] ?? ''); ?>" required>
    <div class="muted">The only address that can log in to the dashboard.</div>
    <div class="actions"><button type="submit">Continue</button></div>
  </form>

<?php elseif ($step === 3): ?>
  <h2>Email</h2>
  <p class="muted">Used for your login links and the newsletter. You can skip it now: you will log in with a recovery key, and add email later.</p>
  <form method="POST" id="f3">
    <input type="hidden" name="csrf" value="<?php echo ins_h($csrf); ?>">
    <input type="hidden" name="step" value="3">
    <?php $mode = $em['email_mode'] ?? 'skip'; ?>
    <label for="email_mode">How do you send email?</label>
    <select id="email_mode" name="email_mode">
      <option value="skip" <?php echo $mode === 'skip' ? 'selected' : ''; ?>>Skip for now</option>
      <option value="smtp" <?php echo $mode === 'smtp' ? 'selected' : ''; ?>>An SMTP account (my host, Gmail, Brevo, Mailgun, ...)</option>
      <option value="cloudflare" <?php echo $mode === 'cloudflare' ? 'selected' : ''; ?>>Cloudflare Email Service</option>
    </select>

    <div id="m-both" class="hidden">
      <label for="email_from">Send from</label>
      <input type="email" id="email_from" name="email_from" value="<?php echo $e('email_from', $site['admin_email'] ?? ''); ?>">
      <div class="muted">The address your emails come from. It must be allowed by your email provider.</div>
    </div>
    <div id="m-smtp" class="hidden">
      <div class="row">
        <div><label for="smtp_host">SMTP server</label><input type="text" id="smtp_host" name="smtp_host" value="<?php echo $e('smtp_host'); ?>" placeholder="smtp.example.com" autocomplete="off"></div>
        <div style="max-width:7rem"><label for="smtp_port">Port</label><input type="number" id="smtp_port" name="smtp_port" value="<?php echo $e('smtp_port', '587'); ?>"></div>
      </div>
      <label for="smtp_secure">Encryption</label>
      <?php $sec = $em['smtp_secure'] ?? 'auto'; ?>
      <select id="smtp_secure" name="smtp_secure">
        <option value="auto" <?php echo $sec === 'auto' ? 'selected' : ''; ?>>Automatic (port 465 = SSL, otherwise STARTTLS)</option>
        <option value="ssl" <?php echo $sec === 'ssl' ? 'selected' : ''; ?>>SSL/TLS from the start</option>
        <option value="tls" <?php echo $sec === 'tls' ? 'selected' : ''; ?>>STARTTLS</option>
        <option value="none" <?php echo $sec === 'none' ? 'selected' : ''; ?>>None (only for a trusted local server)</option>
      </select>
      <div class="row">
        <div><label for="smtp_user">Username</label><input type="text" id="smtp_user" name="smtp_user" value="<?php echo $e('smtp_user'); ?>" autocomplete="off"></div>
        <div><label for="smtp_pass">Password</label><input type="password" id="smtp_pass" name="smtp_pass" value="<?php echo $e('smtp_pass'); ?>" autocomplete="new-password"></div>
      </div>
    </div>
    <div id="m-cloudflare" class="hidden">
      <label for="cf_token">Cloudflare API token</label>
      <input type="password" id="cf_token" name="cf_token" value="<?php echo $e('cf_token'); ?>" autocomplete="new-password">
      <div class="muted">A token with the &ldquo;Email Sending: Edit&rdquo; permission. The sending domain must be onboarded in Cloudflare.</div>
    </div>

    <div id="m-test" class="hidden">
      <div class="actions"><button type="button" class="secondary" id="btn-test">Send a test email to me</button> <span id="test-result" class="muted"></span></div>
      <label style="font-weight:400"><input type="checkbox" name="skip_test" value="1" style="width:auto"> Save without testing</label>
    </div>

    <div class="actions"><button type="submit" id="go3">Install</button></div>
  </form>
  <script>
  (function () {
    var mode = document.getElementById('email_mode');
    function show() {
      var m = mode.value;
      document.getElementById('m-both').classList.toggle('hidden', m === 'skip');
      document.getElementById('m-smtp').classList.toggle('hidden', m !== 'smtp');
      document.getElementById('m-cloudflare').classList.toggle('hidden', m !== 'cloudflare');
      document.getElementById('m-test').classList.toggle('hidden', m === 'skip');
    }
    mode.addEventListener('change', show); show();
    document.getElementById('btn-test').addEventListener('click', function () {
      var out = document.getElementById('test-result'), fd = new FormData(document.getElementById('f3'));
      fd.set('action', 'test_email'); out.className = 'muted'; out.textContent = 'Sending...';
      fetch(location.href, { method: 'POST', body: fd, headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.json(); })
        .then(function (j) { out.className = j.ok ? 'ok' : 'bad'; out.textContent = j.message; })
        .catch(function () { out.className = 'bad'; out.textContent = 'The test could not be started.'; });
    });
  })();
  </script>

<?php elseif ($step === 4): ?>
  <h2>Done. You are logged in.</h2>
  <p>Your recovery key lets you in if email ever fails. <strong>It is shown only now.</strong> Store it in a password manager.</p>
  <div class="key"><?php echo ins_h($recoveryKey); ?></div>
  <p class="muted">It works once, on the login page under &ldquo;Use a recovery key&rdquo;; using it shows a new one.</p>
  <?php if (($values ?? []) === []): ?>
    <div class="box">Email is not set up yet, so login links and the newsletter will not work. Add the <code>EMAIL_*</code> settings to <code>config.php</code> (see the README), or log in with the recovery key until then.</div>
  <?php endif; ?>
  <div class="actions"><a class="btn" href="<?php echo ins_h($dashboardUrl); ?>">Open the dashboard</a></div>
<?php endif; ?>
</main>
</body>
</html>
