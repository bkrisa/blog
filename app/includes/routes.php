<?php
/**
 * URL routing for the front controller (index.php).
 *
 * Every request that is not a real static file ends up in index.php, which asks
 * openblogResolve() what to show. The web server needs only one rule:
 * "if the file does not exist, run index.php" (see .htaccess and README).
 */

/** Slugs that belong to the blog itself: a post can't use them (used by save_post.php too). */
function reservedSlugs(): array {
  return ['tag', 'rss', 'search', 'newsletter', 'dashboard', 'assets', 'uploads', 'includes', 'scripts', 'index', 'home', '404', 'install'];
}

/** Path where the blog lives, without trailing slash: '' (domain root) or '/blog'. */
function openblogBasePath(): string {
  $url = (string)(loadSettings()['site']['blog_url'] ?? '');
  if ($url !== '') {
    $path = parse_url($url, PHP_URL_PATH);
    return is_string($path) ? rtrim($path, '/') : '';
  }
  // no blog_url yet: use the folder that holds index.php
  $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
  return $dir === '.' ? '' : $dir;
}

/**
 * Decides what to do with a request URI.
 * Returns one of:
 *   ['type' => 'file', 'file' => absolute path, 'get' => [...], 'dashboard' => bool]
 *   ['type' => 'redirect', 'to' => url, 'code' => 301]
 *   ['type' => 'notfound']
 */
function openblogResolve(string $uri): array {
  $notFound = ['type' => 'notfound'];
  $path = rawurldecode((string)parse_url($uri, PHP_URL_PATH));
  $query = (string)parse_url($uri, PHP_URL_QUERY);
  $base = openblogBasePath();

  if (strpos($path, "\0") !== false) {
    return $notFound;
  }
  if ($base === '') {
    $rel = ltrim($path, '/');
  } elseif ($path === $base) {
    $rel = '';
  } elseif (strncmp($path, $base . '/', strlen($base) + 1) === 0) {
    $rel = substr($path, strlen($base) + 1);
  } else {
    return $notFound;
  }

  $redirect = function (string $target) use ($base, $query): array {
    $to = ($target === '') ? ($base === '' ? '/' : $base) : $base . '/' . $target;
    return ['type' => 'redirect', 'to' => $to . ($query !== '' ? '?' . $query : ''), 'code' => 301];
  };
  $file = fn(string $name, array $get = [], bool $dashboard = false): array =>
    ['type' => 'file', 'file' => __DIR__ . '/../' . $name, 'get' => $get, 'dashboard' => $dashboard];
  $isGet = in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true);

  // /blog/ -> /blog, /blog/x/ -> /blog/x (the dashboard folder keeps its slash)
  if ($isGet && $rel === '' && $base !== '' && substr($path, -1) === '/') {
    return $redirect('');
  }
  if ($isGet && $rel !== '' && substr($rel, -1) === '/' && $rel !== 'dashboard/') {
    return $redirect(rtrim($rel, '/'));
  }
  if ($isGet && $rel === 'dashboard') {
    return $redirect('dashboard/');
  }

  // old URLs that used to exist
  if (preg_match('#^(search|newsletter|rss)\.php$#', $rel, $m)) {
    return $redirect($m[1]);
  }
  if ($rel === 'post.php' && preg_match('/^[a-zA-Z0-9-]+$/', (string)($_GET['slug'] ?? ''))) {
    return ['type' => 'redirect', 'to' => $base . '/' . $_GET['slug'], 'code' => 301];
  }

  // fixed pages
  switch ($rel) {
    case '':            return $file('home.php');
    case 'tag':         return $file('tag/index.php');
    case 'rss':         return $file('rss.php');
    case 'search':      return $file('search.php');
    case 'newsletter':  return $file('newsletter.php');
    case 'llms.txt':    return $file('llms.txt.php');
    case 'sitemap.xml': return $file('sitemap.php');
    case 'dashboard/':  return $file('dashboard/index.php', [], true);
  }
  if (preg_match('#^tag/([a-zA-Z0-9-]+)$#', $rel, $m)) {
    return $file('tag/tag.php', ['slug' => $m[1]]);
  }
  if (preg_match('#^dashboard/([a-zA-Z0-9_-]+)(?:\.php)?$#', $rel, $m)) {
    $script = __DIR__ . '/../dashboard/' . $m[1] . '.php';
    return is_file($script) ? $file('dashboard/' . $m[1] . '.php', [], true) : $notFound;
  }

  // everything else that looks like a slug is a post
  if (preg_match('/^[a-zA-Z0-9-]+$/', $rel) && !in_array(strtolower($rel), reservedSlugs(), true)) {
    return $file('post.php', ['slug' => $rel]);
  }
  return $notFound;
}

/** Shows the 404 page and stops. Pages call this too (unknown post, unknown tag). */
function openblogNotFound(): void {
  http_response_code(404);
  header('X-Robots-Tag: noindex');
  $is_dashboard_page = false;
  $page_description = '';
  $page_url = rtrim((string)(loadSettings()['site']['blog_url'] ?? ''), '/');
  require __DIR__ . '/../404.php';
  exit;
}
