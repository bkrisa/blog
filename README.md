# OpenBlog

A minimal, self-hosted, open-source blog platform built with PHP and SQLite.

Built by [@bkrisa12](https://x.com/bkrisa12)

No user accounts, no password database to secure. You publish through a small dashboard, and you log in with a one-time link that is emailed to you.

## Features

- Posts with title, content (WYSIWYG editor with image upload), tags, and a custom URL slug
- Tags with a many-to-many relationship to posts
- Passwordless dashboard login: a one-time link by email, a 30-day session
- Newsletter: double opt-in subscribers, full posts by email, queue with retries, sent through any SMTP server
- Settings page in the dashboard - edit your site name, design, navigation, newsletter texts and more in the browser, no SSH needed
- Automatic excerpt generation for previews and meta descriptions
- Automatic Open Graph / Twitter Card image (first image in the post, falling back to your site logo)
- Automatic image compression to WebP on upload
- Automatic heading IDs for anchor links inside posts
- RSS 2.0 feed
- XML sitemap
- `llms.txt` for AI/LLM crawlers, generated live from your current posts
- No database server required - everything lives in a single SQLite file
- No build step, no dependencies to install - plain PHP

## Requirements

- PHP 8.1+
- PHP extensions: `pdo_sqlite`, `mbstring`, `gd` (optional, enables automatic WebP conversion)
- A web server with PHP: Apache or LiteSpeed (works out of the box with the included `.htaccess`), nginx or Caddy (a few lines of config, see [Web server setup](#web-server-setup))
- An SMTP account for the login and newsletter emails: your web host's mail server or any email provider ([Cloudflare Email Service](https://developers.cloudflare.com/email-service/) is a ready-made option). Without it you can still log in with the command-line link (see [Emergency login](#emergency-login)), but the newsletter won't work.

## Installation

### The quick way: the web installer

Put the code on your server and point your web server's document root at the `app/` folder (see step 2 below). Then open your blog's address in a browser. While there is no `config.php` and no `.env` next to `app/`, OpenBlog shows an installer:

1. **Checks:** PHP and its extensions, write access, whether pretty URLs work, and whether the web server shows only `app/` (never your config or database).
2. **Your blog:** name, address, your name, and the email address that may log in.
3. **Email (optional):** an SMTP account or Cloudflare, with a test email. You can skip it and add it later.

The installer creates the database (`data/`) and `config.php` **next to** `app/`, outside the web root, writes `app/settings.json`, logs you in and shows your [recovery key](#recovery-key) once. After that `/install` is a 404. Finish the installation right away: until it is done, whoever opens the page first can set up the blog.

The steps below do the same by hand, which is also how an existing install keeps working.

### 1. Clone the repository

Clone it anywhere on your server - it does **not** need to live inside your existing web root:

```
git clone https://github.com/bkrisa/blog.git .
```

The repository looks like this:

```
/opt/blog/
├── app/              <- this is the ONLY folder your web server should ever see
│   ├── assets/
│   ├── dashboard/    <- login.php, logout.php, editor.php, settings.php, subscribers.php, ...
│   ├── includes/     <- routes.php (URL routing), admin_auth.php (login), recovery_key.php, mailer.php, newsletter*.php, ...
│   ├── scripts/      <- send_queue.php (cron), login_link.php and recovery_key.php (emergency login)
│   ├── tag/
│   ├── .htaccess     <- routing for Apache / LiteSpeed
│   ├── index.php     <- front controller: every page request starts here
│   ├── home.php      <- the post list
│   ├── newsletter.php
│   ├── post.php
│   ├── rss.php
│   ├── sitemap.php
│   ├── llms.txt.php
│   └── settings.json
├── setup_db.php
├── update.sh
└── README.md
```

### 2. Point your web server at `app/`, and only `app/`

This is the single most important security rule of this project: **your web server's document root (or `alias`) must point at the `app/` subfolder, never at the repository root.** If it points at the repository root, files like `setup_db.php` become publicly downloadable.

Every page request is handled by `app/index.php` (a front controller), so the web server only needs one rule: "run `index.php` unless the file is a real static file". Apache and LiteSpeed already have it in `app/.htaccess`. For nginx and Caddy see [Web server setup](#web-server-setup) and [`nginx.conf.example`](nginx.conf.example), which covers installing at your domain root (`example.com`) and in a subfolder (`example.com/blog`).

### 3. Create your `.env` file

The installer writes a `config.php` for you; you can also write settings by hand in a `.env` file (same names, `KEY=value` lines). Both live in the repository root, next to `app/`, and values in `.env` win over `config.php`. Copy `.env.example` to `.env` and fill it in:

```
# database
DB_PATH=/opt/openblog/data/database.db

# who may log in to the dashboard (comma separated)
ADMIN_EMAILS=you@example.com

# email, used for the login link and the newsletter (Cloudflare Email Service shown here)
EMAIL_API_TOKEN=your-api-token
EMAIL_FROM=no-reply@e.example.com

# any other SMTP server instead of Cloudflare (see step 6):
# EMAIL_SMTP_HOST=smtp.example.com
# EMAIL_SMTP_PORT=587
# EMAIL_SMTP_USER=you@example.com
# EMAIL_SMTP_PASSWORD=your-password
```

| Variable | Description |
|---|---|
| `DB_PATH` | Path of the SQLite file. The `data/` folder is created automatically on first run. |
| `ADMIN_EMAILS` | Addresses that can log in to the dashboard. Nobody else can ever get a link. Removing an address logs it out immediately. |
| `EMAIL_FROM` | Sender address (for Cloudflare: on your onboarded sending domain). |
| `EMAIL_API_TOKEN` | Cloudflare preset: API token with the "Email Sending: Edit" permission. With only this and `EMAIL_FROM` set, mail goes through Cloudflare. |
| `EMAIL_SMTP_HOST`, `EMAIL_SMTP_PORT` | Any SMTP server. Default: `smtp.mx.cloudflare.net`, `465`. |
| `EMAIL_SMTP_SECURE` | `ssl` (TLS from the start, port 465), `tls` (STARTTLS, port 587) or `none` (a trusted local relay only). Default: `ssl` for port 465, otherwise `tls`. |
| `EMAIL_SMTP_USER`, `EMAIL_SMTP_PASSWORD` | Login of your SMTP account (PLAIN and LOGIN are supported). For Cloudflare the user is `api_token` automatically. |
| `EMAIL_PSEUDO_CRON` | Optional. `0` switches off the built-in sending of the newsletter queue on page visits (use it when you run `scripts/send_queue.php` from cron). Default: on. |
| `EMAIL_DRIVER` | Optional. `log` writes emails to `EMAIL_LOG_PATH` instead of sending them (local development). |
| `ADMIN_LOGIN_URL` | Optional. Full URL of the login page. Default: `site.blog_url` + `/dashboard/login`. |
| `ADMIN_COOKIE_PATH` | Optional. Path the login cookie is limited to. Default: the path of `site.blog_url` (for example `/blog/`). |

Make sure `.env` is never served by the web server and is listed in `.gitignore`.

### 4. Create your `settings.json`

Copy the example file and make it writable for the web server, so the dashboard can save changes to it:

```
cp app/settings.example.json app/settings.json
chown www-data app/settings.json
```

Replace `www-data` with the user your PHP-FPM pool runs as (check with `ps aux | grep php-fpm`).

You don't need to edit the file by hand: after step 7 you can change everything on the **Settings** page of the dashboard. Just make sure `site.blog_url` is correct before you open the blog, since every internal link (and the login link in the email) is built from it.

> `settings.json` is listed in `.gitignore`, so your own settings are never overwritten by `update.sh` or `git pull`. Only `settings.example.json` is tracked in the repository.

### 5. Initialize the database

Run `setup_db.php` once, from the command line (not through your web server, since it lives outside the web root by design):

```
php /opt/openblog/setup_db.php
```

This creates the SQLite file and the `posts`, `tags`, and `post_tags` tables. The login and newsletter tables are created automatically the first time they are used.

### 6. Set up email

OpenBlog sends the login link and the newsletter through SMTP, so any email provider works.

**Your own SMTP account** (your web host's mail server, Gmail with an app password, Brevo, Mailgun, Amazon SES, ...): put the server, port, user and password from your provider in `.env` (step 3). Port 587 uses STARTTLS, port 465 uses TLS from the start.

**Cloudflare Email Service** (an option if your domain's DNS is on Cloudflare):

1. In the Cloudflare dashboard, onboard a sending domain for Email Service. A subdomain (for example `e.example.com`) keeps the reputation of your main domain safe. Cloudflare adds the SPF, DKIM and DMARC records.
2. Create an API token with the "Email Sending: Edit" permission and put it in `.env` as `EMAIL_API_TOKEN`.

Whatever you use, the sender domain should have SPF and DKIM set up at your provider. Without them, mail lands in spam.

### 7. Log in to the dashboard

Open `https://example.com/blog/dashboard/login`, type an address from `ADMIN_EMAILS`, and click the link in the email. The link opens a page with a **Log in** button; click it to start your session.

See [Dashboard login](#dashboard-login) for how it works and how to log in if email isn't working yet.

### 8. (Optional) Automatic updates

If you'd like the blog to automatically pull the latest commits, add a cron job that runs `update.sh`:

```
crontab -e
```

```
*/15 * * * * /opt/openblog/update.sh >> /var/log/openblog-update.log 2>&1
```

This does a plain `git pull --ff-only` - it never force-overwrites local changes, and it never touches anything outside the repository folder.

## Dashboard login

There is no password. The dashboard (`app/dashboard/`) is protected by an emailed one-time link and a session cookie.

- Only the addresses in `ADMIN_EMAILS` can log in. Every address gets the same answer on the login page ("check your inbox"), so nobody can find out which address is the admin.
- The link is valid for 15 minutes and works once. Requesting a new link cancels the old one. Only a hash of the link is stored.
- Opening the link shows a page with a **Log in** button. The session starts when you click it, not when the link is opened, so email scanners that open links can't use it up.
- The session lasts 30 days and is renewed while you use the dashboard. The cookie is random, `HttpOnly`, `Secure` on HTTPS and `SameSite=Lax`, and it is only sent to the blog's folder. Only its hash is stored on the server.
- Limits: 10 link requests per visitor per hour and 5 emails per address per hour.
- To log out, send a POST to `dashboard/logout`. Add a button to your dashboard header:

  ```html
  <form method="POST" action="logout" style="display:inline">
    <button type="submit">Log out</button>
  </form>
  ```

### Recovery key

A recovery key lets you in when email doesn't work: no SMTP set up yet, your provider is down, or you lost the mailbox.

- It is a long random key (32 characters, in groups of four). On the login page click **Use a recovery key** and type it.
- A key works **once**. Logging in with it shows a new key right away, so there is always a next one. Store it in a password manager.
- Make or replace a key in the dashboard (`dashboard/recovery`) or on the server: `php /opt/openblog/app/scripts/recovery_key.php`. A new key replaces the old one.
- Only a hash of the key is stored. Wrong guesses are limited to 5 per visitor and hour, and the key is far too long to guess. A key stops working when its address is removed from `ADMIN_EMAILS`.
- Whoever has the key has the dashboard, so treat it like a password.

### Emergency login

If email isn't set up yet (first install) or isn't working, run this on the server. It prints a one-time link (15 minutes) and needs no email:

```
php /opt/openblog/app/scripts/login_link.php            # first address in ADMIN_EMAILS
php /opt/openblog/app/scripts/login_link.php me@example.com
```

Anybody who can run it already has shell access to your server, so it doesn't weaken anything. On a host without shell access, use a [recovery key](#recovery-key) instead. With `EMAIL_DRIVER=log` (local development) the emailed link is written to the file set in `EMAIL_LOG_PATH`.

### Protecting your own dashboard scripts

Every dashboard script starts with:

```php
require_once __DIR__ . '/../includes/admin_auth.php';
requireLogin();
requireSameOrigin();   // only for scripts that change data (POST)
```

`requireLogin()` sends page requests to the login page and answers everything else (fetch, upload, POST) with `401`. If you add your own dashboard scripts, do the same, and put them inside `app/dashboard/`.

### Optional: an extra layer

If you want a second lock in front of the login, restrict the dashboard location in nginx to your own addresses (an `allow x.x.x.x; deny all;` pair), or put it behind [Tailscale](https://tailscale.com) or Cloudflare Access. The app doesn't need any of these.

## Web server setup

OpenBlog has one entry point, `app/index.php`. It asks `includes/routes.php` what to show: `/` the home page, `/{slug}` a post, `/tag`, `/tag/{slug}`, `/rss`, `/search`, `/newsletter`, `/llms.txt`, `/sitemap.xml`, `/dashboard/` and `/dashboard/{script}` (with or without `.php`). Old URLs such as `/post.php?slug=x` are redirected. The blog's base path (nothing, or `/blog`) is taken from `site.blog_url` in `settings.json`, so the same code works at the domain root and in a subfolder.

### Apache / LiteSpeed

Nothing to do. `app/.htaccess` is included (it also blocks `includes/`, `scripts/` and config files). It needs `mod_rewrite` and `AllowOverride All` (or `FileInfo`); most shared hosts have both.

### nginx

[`nginx.conf.example`](nginx.conf.example) is a complete, commented example for both a domain-root install and a subfolder install. The idea is short: static files (images, CSS, JS) are served directly, everything else goes to `index.php`:

```nginx
location / {
  include fastcgi_params;
  fastcgi_pass unix:/run/php/php-fpm.sock;
  fastcgi_param SCRIPT_FILENAME /path/to/openblog/app/index.php;
  fastcgi_intercept_errors off;   # the blog shows its own 404 page
}
location ~* \.(css|js|jpg|jpeg|png|gif|ico|svg|webp|woff2?)$ {
  try_files $uri =404;
}
location ^~ /includes/ { return 403; }
location ~* \.(db|bak|sql|sqlite3?|log|env|json|md|ini|ya?ml|sh)$ { return 404; }
location ~ /\.(?!well-known) { return 404; }
```

Notes:

- There are no separate rules for the dashboard, the newsletter or posts any more. The only optional extra is a stricter rate limit for `/dashboard/login` (in the example file), and a wider Content-Security-Policy for the dashboard, because the editor loads TinyMCE from `cdnjs.cloudflare.com`.
- For a subfolder, the example uses `location = /blog` plus `location ^~ /blog/` with a fixed `SCRIPT_FILENAME`. Don't use `try_files` there: with `alias`, it doesn't do what you'd expect. Don't add a "deny all `.php`" rule either: the router handles `/blog/dashboard/editor.php`.
- Keep `fastcgi_intercept_errors off` for the blog. With `on`, nginx replaces the blog's own 404 and error pages with its own, which also hides real PHP errors (for example a failing confirm link looks like a plain 404).
- `add_header` is not inherited by a location that defines its own `add_header`; repeat your security headers there.
- If your site is behind Cloudflare, configure the `real_ip` module (`CF-Connecting-IP`) so the rate limits count visitors, not Cloudflare's servers. The login rate limit inside the app uses `CF-Connecting-IP` as well, so only let nginx accept web traffic from Cloudflare if your origin is reachable directly.
- Keep `includes/`, `scripts/`, `data/` and files such as `.env`, `*.db` and `*.json` blocked from the web. The router refuses them too, but the web server should as well.

### Caddy

```caddy
example.com {
  root * /path/to/openblog/app
  @blocked path_regexp \.(json|bak|db|sqlite3?|sql|env|log|md|ini|ya?ml|sh)$
  respond @blocked 404
  respond /includes/* 403
  php_fastcgi unix//run/php/php-fpm.sock {
    try_files {path} /index.php
  }
  file_server
}
```

### Local development

```
php -S localhost:8000 app/index.php
```

Set `site.blog_url` to `http://localhost:8000` in `settings.json`.

### Reserved URLs

These words can't be post slugs: see `reservedSlugs()` in `app/includes/routes.php` (`tag`, `rss`, `search`, `newsletter`, `dashboard`, `assets`, `uploads`, ...). `save_post.php` uses the same list, so adding a word there is enough.

## Settings

All site settings live in one file, `app/settings.json`. You can change them in two ways:

- **From the dashboard (recommended):** open the **Settings** page (`/dashboard/settings`), change what you need and click **Save settings**. The changes are written straight back to `settings.json`.
- **By hand:** edit `app/settings.json` over SSH. Both ways work, and they always edit the same file.

The settings page validates everything before saving: URLs must be `http(s)` addresses (navigation links may also be `/paths` or `mailto:`), colors must be hex values like `#188ddb`, and the font may only contain letters, numbers, spaces, commas and hyphens. If something is invalid, nothing is saved and the form tells you what to fix. Keys the form doesn't know about are kept untouched.

Each save is written atomically, and the previous version is kept as `settings.json.bak` when the web server may write to the `app/` folder (see [File permissions](#file-permissions)).

### `settings.json` reference

```json
{
  "site": {
    "name": "Your blog's name",
    "base_url": "https://example.com",
    "blog_url": "https://example.com/blog",
    "logo": "https://example.com/logo.webp",
    "author_img": "https://example.com/logo.webp",
    "twitter_handle": "yourhandle"
  },
  "author": {
    "name": "Your name",
    "description": "A short bio, HTML allowed (e.g. <a href=\"https://example.com/\">links</a>)."
  },
  "design": {
    "colors": {
      "main": "#188ddb",
      "heading": "#282828",
      "text": "#6d6d6d",
      "bg": "#ffffff"
    },
    "fonts": {
      "primary": "Arial"
    }
  },
  "head": [
    { "html": "<script src=\"https://your-analytics-script.example.com/latest.js\" async></script>" }
  ],
  "navigation": [
    { "label": "home", "url": "https://example.com" },
    { "label": "blog", "url": "https://example.com/blog" },
    { "label": "rss", "url": "https://example.com/blog/rss" }
  ],
  "social_links": [
    { "platform": "X", "url": "https://x.com/yourhandle" },
    { "platform": "github", "url": "https://github.com/yourhandle" }
  ],
  "newsletter": {
    "enabled": true,
    "from_name": "Your blog's name",
    "reply_to": "you@example.com",
    "form_text": "Get new posts in your inbox.",
    "form_button": "Subscribe",
    "form_note": "No spam. Unsubscribe anytime.",
    "intro": "Hi!\nHere is the new post:",
    "outro": "Thanks for reading.",
    "delay_minutes": 10
  }
}
```

| Field                                | Description                                                                                                                                                                                                                              |
|--------------------------------------|------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `site.name`                          | The name of your blog, used in the page title, the RSS feed and the emails.                                                                                                                                                              |
| `site.base_url`                      | The root URL of your main website (used for reference).                                                                                                                                                                                  |
| `site.blog_url`                      | **The exact, full URL where this blog is installed.** This is the single source of truth for every internal link and asset path the blog generates, including the links in emails. Get this one right, and root-domain vs. subfolder installs both work automatically. |
| `site.logo`                          | Full URL to your logo/favicon image.                                                                                                                                                                                                     |
| `site.author_img`                    | Full URL to an author photo (used in the author bio, if your theme displays one).                                                                                                                                                        |
| `site.twitter_handle`                | Your X/Twitter handle, without the `@`, used for Twitter Card meta tags.                                                                                                                                                                 |
| `author.name` / `author.description` | Shown in the author bio under each post. HTML is allowed in the description (e.g. a link), but it is sanitized - only `<a>` tags survive, and `javascript:` links and inline event handlers are stripped.                                |
| `design.colors` / `design.fonts`     | Basic theming - these become CSS custom properties. The main color is also used for links in the newsletter emails.                                                                                                                      |
| `head`                               | Optional list of raw HTML snippets added to the `<head>` of every page (e.g. an analytics script). Each entry is an object with an `html` key. Only add code you trust.                                                                  |
| `navigation`                         | The links shown in the site header.                                                                                                                                                                                                      |
| `social_links`                       | Shown in the footer, and used to populate the `twitter:site` meta tag when a `platform: "X"` entry is present.                                                                                                                           |
| `newsletter`                         | Optional. Edited on the Settings page, see [Newsletter](#newsletter). Empty texts fall back to sensible defaults.                                                                                                                        |

### File permissions

For the settings page to save, the web server user (usually `www-data`) must be able to write `app/settings.json`. There are two ways to set this up:

- **Only the file is writable (stricter):** `chown www-data app/settings.json`. The `app/` folder stays read-only for PHP, so a compromised script can't create new files in your web root. Saving works, but no `settings.json.bak` backup is made.
- **The `app/` folder is writable too:** saves are atomic (a temporary file is written and renamed over the original) and a `settings.json.bak` backup is created each time. This is more convenient, but gives PHP write access to the web root.

If the file isn't writable, the settings page shows an error instead of failing silently.

The SQLite file and its `data/` folder must be writable for the PHP-FPM user too: logins, sessions and newsletter data are stored there.

## Newsletter

OpenBlog can email new posts to subscribers. Readers subscribe with their email address, confirm it (double opt-in), and get the full post by email when you publish it. Sending goes through the SMTP server you configured, so there is nothing else to install.

### How it works

- A small form (`includes/subscribe_form.php`) collects the address and shows a thank-you message in place, without leaving the page.
- A confirmation email follows. Nobody is subscribed before clicking the button in it. The click confirms right away and shows a "You're on the list." page.
- When you publish a post, tick the envelope icon in the editor to email it to your subscribers. Nothing is sent unless you tick it, drafts are never sent, and editing a post later does not send it again.
- Emails are queued and sent in small batches, with a few minutes of delay so you can still fix a typo. The blog sends them by itself while people visit it, or from a cron job (`scripts/send_queue.php`) if you prefer. Temporary errors are retried, permanent ones are marked as failed.
- The email is the full post (images and links included) in a minimal layout, with a short greeting before and after it that you write on the Settings page.
- Every email has an unsubscribe link and the `List-Unsubscribe` headers (Gmail and Yahoo show their own "Unsubscribe" button).
- The dashboard page `dashboard/subscribers.php` lists subscribers, lets you delete them, export a CSV, retry failed emails, and shows what was sent. The editor and the Settings page have a **test email** button to see how an email looks in your inbox.

### Setup

1. Set up email as described in [step 6](#6-set-up-email) and fill in the `EMAIL_*` values in `.env`.
2. **Sending the queue.** Nothing to set up: the blog sends the queued emails by itself, a small batch at a time, while people visit it (like WordPress's own scheduler). If you want it to send even when nobody visits, or you send a lot, add a real cron job (every minute, as the user that owns the database) and switch the built-in one off with `EMAIL_PSEUDO_CRON=0` in `.env`:
   ```
   * * * * * php /path/to/blog/app/scripts/send_queue.php >> /path/to/blog/data/queue.log 2>&1
   ```
   To send the queue at once, run the same command by hand.
3. **Settings page, "Newsletter":** sender name, Reply-To address (a real mailbox: replies are the best signal for inbox delivery), the form texts, the delay, and a short greeting and closing for the emails.
4. Put the form where you want it: `require __DIR__ . '/includes/subscribe_form.php';`

### Good to know

- Readers' email addresses are personal data. You are the controller: link a short privacy notice near the form, and delete a subscriber from the dashboard when asked.
- Sending limits and prices are your email provider's. A new account starts with a conservative daily limit; the queue simply continues the next day.
- Bounced addresses are switched off automatically, and one person can only request a few confirmation emails per hour.
- New senders often land in Gmail's Promotions tab at first. Move a message to Primary once, reply to it, and set a real `Reply-To`: these are the strongest signals. A short, personal greeting and few links help too.

## Security notes

- Never point your web server's document root at the repository root - only at `app/`. This keeps `setup_db.php`, `.env`, and this README itself out of reach from the outside.
- The `data/` folder (your SQLite database) should also live outside `app/` wherever possible, so it's never directly downloadable even by mistake.
- The dashboard is reachable from the internet and protected by the login. **Whoever can read the mailbox of an address in `ADMIN_EMAILS` can log in**, so protect that mailbox with two-factor authentication. Keep `ADMIN_EMAILS` short.
- Every dashboard script must call `requireLogin()` first, and the ones that change data must also call `requireSameOrigin()`. It protects against cross-site request forgery (CSRF) by checking the browser's `Sec-Fetch-Site` / `Origin` headers (see `app/includes/same_origin.php`), on top of the `SameSite` cookie. This includes `save_post.php`, `delete_post.php`, `upload.php`, `settings.php` and your own scripts.
- Login links and sessions are stored only as hashes, links are single use, and visitor addresses are only kept as salted hashes. The link is in the URL, so it appears in the web server's access log. It's useless after the first use or after 15 minutes.
- Anyone who gets into the dashboard can change your settings, including the `head` snippets, which are inserted as raw HTML into every page. Treat access to your admin mailbox accordingly.
- `settings.json` (and `settings.json.bak`) sit inside `app/`, so your web server can serve them like any other file. Never store secrets such as API keys or passwords in them, and block them in your web server config. Secrets belong in `.env`, which lives outside `app/`.

## License

[MIT](LICENSE)
