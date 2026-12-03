# Routing (front controller)

All pages start at `app/index.php`. It asks `includes/routes.php` what to show, so the web server needs a single rule:
"if the file does not exist, run `index.php`".

## Apache / LiteSpeed
`app/.htaccess` is included. It needs `mod_rewrite` and `AllowOverride All` (or `FileInfo`); most shared hosts have both.

## nginx
Inside the `server` block, for a blog installed at the domain root:
```nginx
root /path/to/blog/app;

location / {
  try_files $uri /index.php?$args;
}
location = /index.php {
  include fastcgi_params;
  fastcgi_pass unix:/run/php/your-pool.sock;
  fastcgi_param SCRIPT_FILENAME $document_root/index.php;
}
location ~ \.php$ { return 404; }            # no other PHP file can be opened directly
location ~* \.(json|bak|db|sqlite3?|sql|env|log|md|ini|ya?ml|sh)$ { return 404; }
location ~ /\.(?!well-known) { return 404; }
```
For a subfolder (`example.com/blog`) use `location /blog/ { alias /path/to/blog/app/; ... }` with the same idea; see the example in the README.

## Caddy
```caddy
example.com {
  root * /path/to/blog/app
  @blocked path_regexp \.(json|bak|db|sqlite3?|sql|env|log|md|ini|ya?ml|sh)$
  respond @blocked 404
  php_fastcgi unix//run/php/your-pool.sock {
    try_files {path} /index.php
  }
  file_server
}
```

## Local development
```
php -S localhost:8000 app/index.php
```
Set `site.blog_url` to `http://localhost:8000` in `settings.json`.

## Routes
`/` home, `/{slug}` post, `/tag`, `/tag/{slug}`, `/rss`, `/search`, `/newsletter`, `/llms.txt`, `/sitemap.xml`,
`/dashboard/`, `/dashboard/{script}` (with or without `.php`). The blog path (`/blog` or none) comes from `site.blog_url`.
These words can't be post slugs: see `reservedSlugs()` in `includes/routes.php`. `save_post.php` should use it:
`$reserved = reservedSlugs();` (after `require_once __DIR__ . '/../includes/routes.php';`).
