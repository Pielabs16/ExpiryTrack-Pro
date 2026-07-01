# ExpiryTrack Pro — cPanel Shared Hosting Deployment Guide

## Prerequisites

- PHP 8.3+ with extensions: pdo_mysql, json, mbstring, openssl, curl, fileinfo, zip
- MySQL 8.0+
- Composer installed locally on your dev machine
- cPanel access with File Manager and Cron Jobs

---

## 1. Build locally (no SSH needed)

```bash
# On your local machine
git clone <repo> expirytrack-pro
cd expirytrack-pro

# Install dependencies
composer install --no-dev --optimize-autoloader

# Create and fill .env
cp .env.example .env
# Edit .env with your cPanel DB credentials, SMTP, MarzPay keys, etc.

# Generate required secrets
php cli/generate-key.php   # fills APP_KEY
php cli/generate-key.php   # copy for JWT_SECRET
php cli/generate-key.php   # copy for ENCRYPTION_KEY

# Run migrations locally against your prod DB (or do step 3 first)
```

## 2. Upload files

Upload everything **except** the `public/` folder to a directory
**above** your public_html, e.g. `/home/youruser/expirytrack/`

Upload the **contents** of `public/` to `/home/youruser/public_html/`
(or a subdirectory if this is a subdomain/addon domain).

Your final structure on the host:
```
/home/youruser/
    expirytrack/            ← all app code (NOT web-accessible)
        app/
        config/
        database/
        resources/
        storage/
        vendor/
        cli/
        .env                ← NEVER in public_html
    public_html/            ← web root
        index.php           ← entry point (edit BASE_PATH, see below)
        assets/
        .htaccess
```

## 3. Edit public/index.php BASE_PATH

After moving `index.php` to `public_html`, update the BASE_PATH define:

```php
// In public_html/index.php, change:
define('BASE_PATH', dirname(__DIR__));
// To:
define('BASE_PATH', '/home/youruser/expirytrack');
```

## 4. .htaccess for public_html

Create `/home/youruser/public_html/.htaccess`:

```apache
Options -Indexes
RewriteEngine On

# Force HTTPS
RewriteCond %{HTTPS} off
RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]

# Route all requests to index.php
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^ index.php [QSA,L]

# Security headers
Header always set X-Content-Type-Options "nosniff"
Header always set X-Frame-Options "SAMEORIGIN"
Header always set X-XSS-Protection "1; mode=block"
Header always set Referrer-Policy "strict-origin-when-cross-origin"
```

## 5. Create database via cPanel

1. cPanel → MySQL Databases → Create database: `youruser_expirytrack`
2. Create user with a strong password
3. Add user to database with ALL PRIVILEGES
4. Update `.env` with DB_NAME, DB_USER, DB_PASS

## 6. Run database migrations

Since there's no SSH, run migrations via a temporary PHP file:

Create `/home/youruser/public_html/migrate-RANDOMTOKEN.php`:
```php
<?php
// DELETE THIS FILE IMMEDIATELY AFTER USE
define('BASE_PATH', '/home/youruser/expirytrack');
require BASE_PATH . '/vendor/autoload.php';
$_ENV = parse_ini_file(BASE_PATH . '/.env');
// Run: vendor/bin/phinx migrate -c database/phinx.php
// Or use the Phinx API directly:
$app = new Phinx\Console\PhinxApplication();
$input  = new Symfony\Component\Console\Input\StringInput('migrate -c ' . BASE_PATH . '/database/phinx.php');
$output = new Symfony\Component\Console\Output\BufferedOutput();
$app->setAutoExit(false);
$app->run($input, $output);
echo '<pre>' . $output->fetch() . '</pre>';
```

Visit `https://yourdomain.com/migrate-RANDOMTOKEN.php` — then **DELETE IT**.

## 7. Set storage directory permissions

Via cPanel File Manager, set these directories to chmod 755 (owner write only):
```
/home/youruser/expirytrack/storage/logs/
/home/youruser/expirytrack/storage/cache/
/home/youruser/expirytrack/storage/sessions/
/home/youruser/expirytrack/storage/exports/
/home/youruser/expirytrack/storage/imports/
/home/youruser/public_html/uploads/
```

## 8. Set up cron job (THE MOST IMPORTANT STEP)

In cPanel → Cron Jobs, add:

```
* * * * * /usr/bin/php /home/youruser/expirytrack/cli/worker.php >> /home/youruser/expirytrack/storage/logs/worker.log 2>&1
```

This runs every minute. The worker exits after 55 seconds, leaving a 5-second gap.

Verify it's working after 2 minutes by checking:
`/home/youruser/expirytrack/storage/logs/worker.log`

You should see "Worker started" and "Worker finished" entries.

## 9. Configure MarzPay webhook URL

In your MarzPay dashboard, set your webhook URL to:
```
https://yourdomain.com/webhooks/marzpay/YOUR_WEBHOOK_SECRET
```

The `YOUR_WEBHOOK_SECRET` must match `MARZPAY_WEBHOOK_SECRET` in your `.env`.
Use a long random string (32+ characters).

## 10. Post-deployment checklist

- [ ] Visit `https://yourdomain.com/health` — should return `{"status":"ok"}`
- [ ] Register first organization and owner account
- [ ] Run platform seeder (plans + permissions): see `cli/seed.php`
- [ ] Verify cron log shows worker running
- [ ] Test MarzPay sandbox payment end-to-end
- [ ] Delete any temporary migration scripts
- [ ] Set `APP_DEBUG=false` in `.env`
- [ ] Verify `.env` is NOT accessible via browser
  (should return 403 if .htaccess is working)
- [ ] Upload a test product and batch, verify expiry status displays
- [ ] Test a notification rule fires (set a 1-day rule, set a batch to
  expire tomorrow, wait for next cron run)

---

## Troubleshooting

**500 error on every page:** Check `storage/logs/app.log`. Likely a `.env`
variable missing or wrong DB credentials.

**Cron not running:** cPanel cron requires the full path to PHP.
Find it with a test cron: `* * * * * which php >> /tmp/phppath.txt`

**Sessions not persisting:** Ensure `sessions` table was created by migration
and `SESSION_DRIVER=database` in `.env`.

**MarzPay webhooks not being received:** Check that your domain has a valid
SSL certificate (MarzPay requires HTTPS). Test with a sandbox payment.
