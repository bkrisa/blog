<?php
/**
 * Pseudo-cron for the newsletter: sends due emails while people visit the blog, so no cron job is needed.
 *
 * index.php registers newsletterPseudoCron() as a shutdown function. After the page has been delivered,
 * it checks (at most once a minute, without touching the database) whether emails are due and sends a
 * small batch. This file stays tiny on purpose: the mail code is only loaded when there is work to do.
 *
 * Switch it off with EMAIL_PSEUDO_CRON=0 in .env if you run scripts/send_queue.php from cron.
 */
function newsletterPseudoCron(): void {
  if (PHP_SAPI === 'cli') {
    return;
  }
  $env = $_ENV['EMAIL_PSEUDO_CRON'] ?? $_SERVER['EMAIL_PSEUDO_CRON'] ?? getenv('EMAIL_PSEUDO_CRON');
  if ($env !== false && $env !== null && trim((string)$env) === '0') {
    return;
  }

  // at most one check per minute
  $tick = rtrim(sys_get_temp_dir(), '/\\') . '/openblog-newsletter.tick';
  $last = @filemtime($tick);
  if ($last !== false && (time() - $last) < 60) {
    return;
  }
  @touch($tick);

  // Let the visitor go first. Where the page cannot be finished early, keep the batch tiny.
  $finished = false;
  if (function_exists('fastcgi_finish_request')) {
    $finished = (bool)@fastcgi_finish_request();
  } elseif (function_exists('litespeed_finish_request')) {
    @litespeed_finish_request();
    $finished = true;
  }
  $limit = $finished ? 10 : 2;
  $seconds = $finished ? 20 : 4;

  try {
    ignore_user_abort(true);
    @set_time_limit($seconds + 15);

    require_once __DIR__ . '/database.php';
    require_once __DIR__ . '/settings.php';
    require_once __DIR__ . '/newsletter_queue.php';

    $db = new Database();
    newsletterEnsureSchema($db);

    $due = $db->prepare("SELECT 1 FROM newsletter_queue WHERE status = 'queued' AND send_after <= CURRENT_TIMESTAMP AND attempts < " . NEWSLETTER_MAX_ATTEMPTS . " LIMIT 1");
    $due->execute();
    if (!$due->fetchColumn()) {
      return;
    }

    $result = newsletterProcessQueue($db, $limit, $seconds);
    if ($result && ($result['sent'] || $result['failed'] || $result['retry'])) {
      error_log(sprintf('Newsletter (pseudo-cron): sent=%d failed=%d retry=%d', $result['sent'], $result['failed'], $result['retry']));
    }
  } catch (Throwable $e) {
    error_log('Newsletter (pseudo-cron) failed: ' . $e->getMessage());
  }
}
