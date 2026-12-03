<?php
// Load settings from JSON file
require_once __DIR__ . '/settings.php';
$settings = loadSettings();
$root_path = getRootPath();

function getSafeDescription(string $rawDesc): string {
  $cleanHtml = strip_tags($rawDesc, '<a>');
  
  $cleanHtml = preg_replace('/on\w+\s*=\s*["\'][^"\']*["\']/i', '', $cleanHtml);
  $cleanHtml = preg_replace('/href\s*=\s*["\']?\s*javascript:[^"\'>]*["\']?/i', 'href="#"', $cleanHtml);

  $cleanHtml = preg_replace_callback('/<a\s+([^>]*+)>/i', function($matches) {
    $attributes = $matches[1];
    $attributes = preg_replace('/\s*target\s*=\s*["\'][^"\']*["\']/i', '', $attributes);
    $attributes = preg_replace('/\s*rel\s*=\s*["\'][^"\']*["\']/i', '', $attributes);

    return '<a ' . trim($attributes) . ' target="_blank" rel="noopener">';
  }, $cleanHtml);

  return $cleanHtml;
}

// Load schema functions
require_once __DIR__ . '/schema.php';

// Check if the current page is a dashboard page (the router sets this; fall back to the URL)
if (!isset($is_dashboard_page)) {
  $is_dashboard_page = (strpos($_SERVER['REQUEST_URI'] ?? '', '/dashboard/') !== false);
}

// Security constant definition
if (!defined('SECURE_ACCESS')) {
  define('SECURE_ACCESS', true);
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta http-equiv="X-UA-Compatible" content="ie=edge">

  <title><?php echo htmlspecialchars($page_title); ?></title>

  <?php if (!$is_dashboard_page): ?>
    <meta name="description" content="<?php echo htmlspecialchars($page_description); ?>">
    <meta name="robots" content="index, follow">
    <?php
      // Determine the Open Graph image to use
      $ogImage = isset($page_image) ? $page_image : toAbsoluteUrl($settings['site']['logo'] ?? '');
      $twitterHandle = $settings['site']['twitter_handle'] ?? '';
    ?>

    <meta property="og:title" content="<?php echo htmlspecialchars($page_title); ?>">
    <meta property="og:description" content="<?php echo htmlspecialchars($page_description); ?>">
    <meta property="og:url" content="<?php echo htmlspecialchars($page_url); ?>">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="<?php echo htmlspecialchars($settings['site']['name']); ?>">
    <meta property="og:image" content="<?php echo htmlspecialchars($ogImage); ?>">

    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:site" content="@<?php echo htmlspecialchars($twitterHandle); ?>">
    <meta name="twitter:creator" content="@<?php echo htmlspecialchars($twitterHandle); ?>">
    <meta name="twitter:title" content="<?php echo htmlspecialchars($page_title); ?>">
    <meta name="twitter:description" content="<?php echo htmlspecialchars($page_description); ?>">
    <meta name="twitter:image" content="<?php echo htmlspecialchars($ogImage); ?>">
    <meta name="twitter:image:alt" content="<?php echo htmlspecialchars($settings['site']['name']); ?>">
    <meta name="twitter:image:src" content="<?php echo htmlspecialchars($ogImage); ?>">
    <meta name="twitter:widgets:csp" content="on">

    <link rel="canonical" href="<?php echo htmlspecialchars($page_url); ?>" />
    <link rel="alternate" type="application/rss+xml" title="<?php echo htmlspecialchars($settings['site']['name']); ?>" href="<?php echo htmlspecialchars(rtrim($settings['site']['blog_url'], '/')); ?>/rss">

    <!-- Load additional head items from settings -->
    <?php foreach (($settings['head'] ?? []) as $head_item): ?>
      <?php echo $head_item['html']; ?>
    <?php endforeach; ?>

    <!-- Schema.org -->
    <?php if (isset($schema)) echo $schema; ?>
  <?php else: ?>
    <!-- dashboard -->
    <meta name="robots" content="noindex, nofollow">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/tinymce/6.8.2/tinymce.min.js"></script>
    <link rel="stylesheet" href="<?php echo htmlspecialchars($root_path); ?>assets/css/dashboard.css">
  <?php endif; ?>

  <!-- favicon -->
  <?php if (!empty($settings['site']['logo'])): ?>
    <link rel="icon" href="<?php echo htmlspecialchars($settings['site']['logo']); ?>" type="image/x-icon">
  <?php endif; ?>

  <!-- script -->
  <script src="<?php echo htmlspecialchars($root_path); ?>assets/js/main.js" defer></script>

  <!-- styles -->
  <link rel="stylesheet" href="<?php echo htmlspecialchars($root_path); ?>assets/css/blog.css">
  <style>
    :root {
      --main: <?php echo htmlspecialchars($settings['design']['colors']['main']) ?>;
      --heading: <?php echo htmlspecialchars($settings['design']['colors']['heading']) ?>;
      --text: <?php echo htmlspecialchars($settings['design']['colors']['text']) ?>;
      --bg: <?php echo htmlspecialchars($settings['design']['colors']['bg']) ?>;
      --font: <?php echo htmlspecialchars($settings['design']['fonts']['primary']) ?>;
    }
  </style>
</head>

<body class="">
  <header id="header">
    <a href="<?php echo htmlspecialchars($root_path); ?>" class="logo-area">
      <?php if (!empty($settings['site']['logo'])): ?>
        <img src="<?php echo htmlspecialchars($settings['site']['logo']); ?>" alt="<?php echo htmlspecialchars($settings['site']['name']); ?>" class="logo-icon" loading="lazy">
      <?php endif; ?>
      <span class="logo-text"><?php echo htmlspecialchars($settings['site']['name']); ?></span>
    </a>

    <?php if (!$is_dashboard_page): ?>
      <label for="search-q" class="search-mobile">search</label>
      <input type="checkbox" id="nav-toggle" class="nav-toggle">
      <label for="nav-toggle" class="hamburger" aria-label="Menu">
        <span></span>
        <span></span>
        <span></span>
      </label>

      <nav class="nav">
        <ul>
          <?php foreach (($settings['navigation'] ?? []) as $item): ?>
            <li>
              <a href="<?php echo htmlspecialchars($item['url']); ?>">
                <?php echo htmlspecialchars($item['label']); ?>
              </a>
            </li>
          <?php endforeach; ?>
          <li class="search-item">
            <label for="search-q">search</label>
          </li>
        </ul>
      </nav>
    <?php else: ?>
      <nav>
        <ul>
          <li>
            <a href="<?php echo htmlspecialchars($root_path); ?>dashboard/">Dashboard</a>
          </li>
          <li>
            <a href="<?php echo htmlspecialchars($root_path); ?>dashboard/subscribers">Newsletter</a>
          </li>
          <li>
            <a href="<?php echo htmlspecialchars($root_path); ?>dashboard/settings">Settings</a>
          </li>
          <li>
            <form method="POST" action="<?php echo htmlspecialchars($root_path); ?>dashboard/logout" style="display:inline">
              <button type="submit" style="background:none;border:0;padding:0;font:inherit;color:inherit;cursor:pointer;">Log out</button>
            </form>
          </li>
        </ul>
      </nav>
    <?php endif; ?>
  </header>
  <main>
  <?php if (!$is_dashboard_page): ?>
    <form class="search-drop<?php echo !empty($search_open) ? ' is-open' : ''; ?>" action="<?php echo htmlspecialchars($root_path . 'search'); ?>" method="get" role="search">
      <input type="search" id="search-q" name="q" value="<?php echo htmlspecialchars($search_query ?? ''); ?>" placeholder="Search posts…" maxlength="100" aria-label="Search posts">
      <button type="submit">Search</button>
    </form>
  <?php endif; ?>
