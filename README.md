# Telegram Group & Account Manager Bot (PHP + MySQL)

## 1. Project Introduction

This project is a modular, production-structured **PHP Telegram Bot** inspired by the [Telegram-Members-Adder (Telegram Group Manager)](https://github.com/saifalisew1508/Telegram-Members-Adder.git) CLI utility. Instead of running Python scripts manually in a terminal, users and administrators interact through a complete Telegram Bot interface powered by inline keyboards, commands, MySQL persistent storage, multi-language support, and official Telegram authorization.

All user-facing and administrator-facing operations run directly inside Telegram—there are no web dashboards or browser interfaces.

---

## 2. Features

### Multi-Language Support
- **4 Built-in Languages**:
  - **English (`en`)** — Default
  - **Arabic (`ar` / العربية)**
  - **Russian (`ru` / Русский)**
  - **Chinese (`zh` / 中文)**
- Users and administrators can switch languages anytime via the **Language** inline button or `/lang` command, with per-user persistence in MySQL.

### User Features
- **Interactive Telegram Bot Menu** (`/start`, `/menu`, `/accounts`, `/groups`, `/info`, `/lang`, `/help`, `/cancel`) with inline keyboards.
- **Multi-Account Management**: Connect, monitor, reconnect, and remove multiple authorized Telegram accounts independently per user.
- **Official MTProto Authorization with Full 2FA Support**: Users authorize their own Telegram accounts through official Telegram login verification; Two-Factor Authentication (2FA) passwords are verified directly without asking users to disable 2FA and are never stored, logged, or forwarded.
- **Group Manager Tools** (converted from the reference repository's `run.py` workflow, with explicit inline confirmation before every action):
  1. **Send Group Announcement**: Post a single announcement message to a group or channel.
  2. **Ban One Member**: Ban an individual member by `@username` or numeric user ID (requires admin rights on the connected account).
  3. **Unban One Member**: Unban an individual member by `@username` or numeric user ID.
  4. **Export Group Administrators**: Export the group's administrator roster (`user_id`, `username`, `first_name`, `last_name`, `is_bot`) as `group_admins.json` delivered directly in chat.
  5. **Create Opt-In Invitation Link**: Generate a shareable group invitation link.
- **Account Notifications & Monitoring**: Receive alerts when an account is connected or when an authorized session expires and requires reauthentication.
- **Strict Ownership Isolation**: Users can view, manage, and operate only their own connected Telegram accounts.

### Administrator Features (In-Bot Dashboard via `/admin`)
- **Admin Identification by Telegram User ID** with strict server-side authorization checks on every admin command and callback.
- **Application Statistics**: Total registered users, active users (30 days), blocked users, connected account counts by status, and mandatory channels count.
- **System Health**: MySQL connectivity, PHP version, required extensions, and configuration readiness (without exposing internal paths or credentials).
- **User Management**: View registered users, block users by ID (with optional reason), and unblock users.
- **Account & Activity Monitoring**: View connected accounts (masked phone numbers), recent user activities, and account connection notifications.
- **New Account Alerts**: Automatic admin notification containing only User ID, Username, Masked Phone (`+20*******123`), Connection Status, and Timestamp.
- **Mandatory Channel Subscriptions**: Dynamically add and remove required Telegram channels and verify user membership before granting bot access.
- **Dynamic Bot Settings & Announcements**: Toggle maintenance mode, new account registrations, admin connection alerts, configure max accounts per user, and broadcast announcements to active users.

---

## 3. Requirements

- **PHP** 8.1 or higher (PHP 8.2+ recommended)
- **Composer** 2.x (for installing `danog/madelineproto`)
- **MySQL 8.0+** or **MariaDB 10.5+**
- **HTTPS Web Server** (Apache or Nginx with PHP-FPM) for Telegram Webhooks, or CLI access for long polling (`cli/poll.php`)
- **Telegram Credentials**:
  - `TELEGRAM_API_ID` and `TELEGRAM_API_HASH` from [https://my.telegram.org](https://my.telegram.org)
  - Telegram Bot Token from [@BotFather](https://t.me/BotFather)

---

## 4. PHP Version Requirements

- Minimum supported version: **PHP 8.1**
- Recommended version: **PHP 8.2** or **PHP 8.3**

Check your installed PHP version:
```bash
php -v
```

---

## 5. Required PHP Extensions

Ensure the following PHP extensions are installed and enabled:

- `pdo`
- `pdo_mysql`
- `curl`
- `openssl`
- `json`
- `mbstring`
- `xml` / `gmp` / `bcmath` (recommended by `danog/madelineproto` for optimal MTProto performance)

Verify installed extensions:
```bash
php -m
```

On Ubuntu/Debian, install PHP 8.2 and required extensions with:
```bash
sudo apt update
sudo apt install -y php8.2 php8.2-cli php8.2-fpm php8.2-mysql php8.2-curl php8.2-mbstring php8.2-xml php8.2-gmp php8.2-bcmath unzip
```

---

## 6. Dependency Installation

Install PHP dependencies with Composer:
```bash
composer install --no-dev --optimize-autoloader
```

To also install development tools (e.g., PHPUnit):
```bash
composer install
```

---

## 7. Database Setup (MySQL / MariaDB)

1. Create a MySQL database and dedicated least-privilege user:
   ```sql
   CREATE DATABASE telegram_manager_bot CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'tg_bot_user'@'127.0.0.1' IDENTIFIED BY 'STRONG_RANDOM_PASSWORD';
   GRANT ALL PRIVILEGES ON telegram_manager_bot.* TO 'tg_bot_user'@'127.0.0.1';
   FLUSH PRIVILEGES;
   ```
2. Configure `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASS` in `.env`.

---

## 8. Telegram API Configuration

1. Visit [https://my.telegram.org](https://my.telegram.org) and sign in with your Telegram phone number.
2. Open **API development tools** and create an application.
3. Copy your **App api_id** and **App api_hash**.
4. Keep both values strictly confidential.

---

## 9. Telegram Bot Creation

1. Open [@BotFather](https://t.me/BotFather) on Telegram.
2. Send `/newbot` and follow the prompts to set a display name and `@username`.
3. Copy the **HTTP API Bot Token** provided by `@BotFather`.
4. (Optional) Configure bot commands via `/setcommands`:
   ```text
   start - Open main menu
   accounts - Manage connected Telegram accounts
   groups - Open Group Manager
   info - View your profile & subscription status
   lang - Switch language (English, Arabic, Russian, Chinese)
   help - View help and instructions
   admin - Open Administrator Dashboard (admins only)
   cancel - Cancel the active operation
   ```

---

## 10. Configuration of `.env`

All application settings live in the `.env` file at the project root (created from `.env.example` if starting fresh):

```dotenv
TELEGRAM_API_ID=YOUR_API_ID
TELEGRAM_API_HASH=YOUR_API_HASH
TELEGRAM_BOT_TOKEN=YOUR_BOT_TOKEN
TELEGRAM_WEBHOOK_SECRET=CHANGE_THIS_WEBHOOK_SECRET
ADMIN_TELEGRAM_IDS=123456789
APP_ENCRYPTION_KEY=CHANGE_THIS_32_BYTE_RANDOM_ENCRYPTION_KEY_HEX
DEFAULT_LANGUAGE=en
DB_DRIVER=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=telegram_manager_bot
DB_USER=YOUR_DB_USER
DB_PASS=YOUR_DB_PASS
DB_CHARSET=utf8mb4
```

Generate a strong 64-character hex encryption key and webhook secret:
```bash
php -r "echo bin2hex(random_bytes(32)) . PHP_EOL;"
```

---

## 11. Webhook Configuration

Telegram requires an **HTTPS** URL with a valid SSL certificate for webhooks.

Register the webhook using the built-in CLI tool (this automatically attaches `TELEGRAM_WEBHOOK_SECRET` from `.env` as `secret_token`):
```bash
php cli/set_webhook.php set https://your-domain.com/webhook.php
```

Inspect current webhook status:
```bash
php cli/set_webhook.php info
```

Remove the webhook (for switching to polling mode):
```bash
php cli/set_webhook.php delete
```

---

## 12. Hosting Setup

### Directory Protection
Only `webhook.php` should be reachable over HTTP. All internal files (`.env`, `app/`, `database/`, `cli/`, `storage/`, `tests/`, `vendor/`) must be denied from web access.

- **Apache**: Root `.htaccess` and `storage/.htaccess` are already included. Ensure `AllowOverride All` and `mod_rewrite` are enabled.
- **Nginx**: Add a location block denying internal paths:
  ```nginx
  server {
      listen 443 ssl http2;
      server_name your-domain.com;
      root /var/www/telegram-manager-bot;

      location ~ ^/(app|cli|database|storage|tests|vendor)/ {
          deny all;
          return 403;
      }

      location ~ ^/(composer\.(json|lock)|\.env.*|README\.md)$ {
          deny all;
          return 403;
      }

      location = /webhook.php {
          include fastcgi_params;
          fastcgi_pass unix:/run/php/php8.2-fpm.sock;
          fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
      }

      location / {
          return 404;
      }
  }
  ```

### File Permissions
Ensure the web server / PHP user owns `storage/` and `.env` with restricted permissions:
```bash
chmod 640 .env
chmod -R 750 storage
```

---

## 13. Database Initialization

After creating your MySQL database and configuring `.env`, run the database initializer script from the project root:
```bash
php cli/init_db.php
```

This creates all InnoDB tables idempotently (`users`, `telegram_accounts`, `mandatory_channels`, `subscription_checks`, `bot_settings`, `announcements`, `activity_logs`, `account_notifications`) and seeds default `bot_settings`.

---

## 14. Running the Application

### Production (Webhook Mode)
Once `.env`, `cli/init_db.php`, and `cli/set_webhook.php set ...` are complete, Telegram delivers all incoming messages and button presses directly to `webhook.php`.

### Local / VPS Testing (Long-Polling Mode)
If you do not have a public HTTPS domain yet, run the polling worker:
```bash
php cli/poll.php
```

### Periodic Account Connection Monitoring (Cron)
Schedule `cli/monitor.php` via `crontab -e` to monitor connected session health and notify account owners if reauthentication is required:
```cron
*/30 * * * * /usr/bin/php /var/www/telegram-manager-bot/cli/monitor.php >> /var/www/telegram-manager-bot/storage/logs/cron.log 2>&1
```

### Running the Automated Test Suite
With MySQL running and test credentials set (defaults: `TEST_DB_HOST=127.0.0.1`, `TEST_DB_PORT=3306`, `TEST_DB_NAME=telegram_manager_bot_test`, `TEST_DB_USER=tg_test_user`, `TEST_DB_PASS=tg_test_pass`):
```bash
php tests/run_tests.php
```

---

## 15. Administrator Configuration

1. Find your numeric Telegram User ID (for example, by messaging `@userinfobot` or checking `/info` after starting the bot).
2. Add your numeric ID to `ADMIN_TELEGRAM_IDS` in `.env` (comma-separated for multiple admins).
3. Send `/admin` to the bot in a private chat to open the Administrator Dashboard.

---

## 16. Mandatory Subscription Configuration

1. Add the bot as an **Administrator** to each required Telegram channel (this permission is needed by Telegram Bot API `getChatMember` to verify subscribers).
2. Open `/admin` -> **Mandatory Channels** -> **Add Mandatory Channel**.
3. Send the channel details in the requested format:
   - Public channel: `@mychannel | My Channel Name`
   - Private channel: `-1001234567890 | Private Channel | https://t.me/+InviteCode`
4. Users will be prompted with **Join** buttons and a **Verify Subscription** button before accessing regular bot features.

---

## 17. Troubleshooting

- **Webhook returns 403 Forbidden**: Verify that `TELEGRAM_WEBHOOK_SECRET` in `.env` matches the secret registered via `php cli/set_webhook.php set <url>`.
- **Mandatory subscription always reports not subscribed**: Confirm the bot is an administrator in the target channel and the channel identifier (`@username` or `-100...`) is correct.
- **MTProto login reports library or API missing**: Run `composer install` and verify valid `TELEGRAM_API_ID` and `TELEGRAM_API_HASH` values are set in `.env`.
- **MySQL connection errors**: Verify `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, that `pdo_mysql` is installed, and that the MySQL service is running.

---

## 18. Security Recommendations

1. **Protect `.env` and `storage/`**: Never expose `.env`, `storage/sessions/`, or `storage/logs/` over HTTP.
2. **Use a Strong Encryption Key & Webhook Secret**: Always replace placeholder values for `APP_ENCRYPTION_KEY` and `TELEGRAM_WEBHOOK_SECRET` before going live.
3. **Never Disable 2FA**: The bot natively supports Telegram Two-Factor Authentication; verification codes and 2FA passwords are processed strictly in memory during official login and are never saved, logged, or sent to administrators.
4. **Keep `APP_DEBUG` Disabled**: Keep `APP_DEBUG=false` in `.env` so internal file paths and stack traces are never returned to users.
5. **Rotate Logs & Restrict Backups**: Regularly back up your MySQL database and `storage/sessions/` to encrypted private storage, and never commit live secrets or sessions to Git.
