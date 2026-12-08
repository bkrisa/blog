<?php
/**
 * Sends the queued newsletter emails. This is optional: without it, the blog sends them by itself
 * while people visit it (pseudo-cron). A real cron job is more reliable and sends even when nobody
 * visits. If you use it, set EMAIL_PSEUDO_CRON=0 in .env. Run it every minute:
 *
 *   * * * * * php /srv/www/bkrisa.com/blog/app/scripts/send_queue.php >> /var/log/openblog-newsletter.log 2>&1
 *
 * Options: --limit=N   emails per run (default 50)
 */
if (PHP_SAPI !== 'cli') {
  http_response_code(404);
  exit;
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/settings.php';
require_once __DIR__ . '/../includes/newsletter_queue.php';

$limit = 50;
foreach ($argv as $arg) {
  if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
    $limit = max(1, (int)$m[1]);
  }
}

$result = newsletterProcessQueue(new Database(), $limit);

if ($result && ($result['sent'] || $result['failed'] || $result['retry'])) {
  echo date('c') . " sent={$result['sent']} failed={$result['failed']} retry={$result['retry']}\n";
}
