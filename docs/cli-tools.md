# CLI Tools Reference

This guide covers the command-line tools available in the `bin/` directory. These are intended for the **tech support team** to troubleshoot access issues, manage admin accounts, apply database updates, and maintain ePT installations.

All commands below assume you are in the ePT installation directory (e.g., `/var/www/ept`).

---

## The `ept` Command

Setup and upgrade install `ept` (also available as `runner`) in `/usr/local/bin`. Run it with no arguments for a numbered menu, or use one of these commands:

```bash
ept check             # database, schema version, latest backup, disk, writable dirs, cron
ept update            # fetch the latest ept-update and run it for this installation
ept backup            # back up the database and config now
ept backup list       # list backup archives
ept backup verify     # check backup archives are intact
ept restore           # restore the database from a backup (takes a safety backup first)
ept pitr [restore]    # inspect or apply binlogs for point-in-time recovery
ept migrate           # apply pending database migrations
ept run-once          # run pending one-time scripts
ept scripts           # the interactive launcher below
```

`ept` asks for administrator rights only for `update`. Commands that start the app run as the account that owns the installation (usually `www-data`), so running them with `sudo` doesn't leave files the web server can't replace.

Any other word is passed to composer, for example `ept tasks` or `ept phpstan`. `ept update` updates ePT, not composer packages. To run composer's own update, use `ept composer update`.

---

## Interactive Launcher

If you don't remember which script does what, run the launcher — it lists every runnable script in `bin/` with a short description, shows the usage block for any you pick, and then runs it with the arguments you type.

```bash
# Interactive TUI — pick a script, see its usage, run it
php bin/console.php

# Plain listing (no prompts) — handy over non-interactive SSH or pipes
php bin/console.php list

# Show the usage block for one script (partial match works)
php bin/console.php info reset-password
php bin/console.php info reset          # ambiguous — lists all matches
```

In TUI mode, the child script inherits your terminal, so its own interactive prompts (password entry, confirmations, etc.) work normally.

---

## Password Reset

### Reset Data Manager Password

Resets the password for a data manager (participant-facing user). You can look up the user by email or by participant code.

```bash
# Interactive — prompts for email or participant code, then password
php bin/reset-password.php

# By email
php bin/reset-password.php -e user@example.com

# By participant code
php bin/reset-password.php --input PART-12345

# Generate a random password
php bin/reset-password.php -e user@example.com --generate

# Set a specific password and force reset on next login
php bin/reset-password.php -e user@example.com -p "NewPassword123" --force-reset
```

| Flag | Description |
|------|-------------|
| `-e` / `--email` / `--input` | Email address or participant code |
| `-p` / `--password` | Set a specific password. The minimum length is the participant password length in ePT Global Settings, or 8 |
| `-g` / `--generate` | Generate a random 12-character password |
| `--force-reset` | Require the user to change password on next login |

### Reset Admin Password

Resets the password for a system admin (back-office user). If no email is provided, the script lists all admins to choose from.

```bash
# Interactive — lists all admins, pick one, then set password
php bin/reset-admin-password.php

# By email
php bin/reset-admin-password.php -e admin@example.com

# Generate a random password
php bin/reset-admin-password.php -e admin@example.com --generate

# Set a specific password and force reset on next login
php bin/reset-admin-password.php -e admin@example.com -p "NewPassword123" --force-reset
```

| Flag | Description |
|------|-------------|
| `-e` / `--email` | Admin email address |
| `-p` / `--password` | Set a specific password. The minimum length is the participant password length in ePT Global Settings, or 8 |
| `-g` / `--generate` | Generate a random 12-character password |
| `--force-reset` | Require the admin to change password on next login |

---

## Admin Account Management

### Seed Admin

Creates a new admin account interactively. The new admin is given all privileges and will be required to change their password on first login.

```bash
php bin/seed-admin.php
```

The script prompts for first name, last name, email, and password.

> **Note:** During `setup.sh`, this script is called automatically only if no admin accounts exist. When run manually, it can be used any number of times to create additional admins.

---

## Database

### Run Migrations

Applies migrations from `database/migrations/` in version order. The runner includes
the current `system_config.app_version` and newer versions. Current-version replay
requires migrations to be idempotent.

```bash
# Standard run — prompts on errors
php bin/migrate.php

# Auto-continue on errors (non-interactive)
php bin/migrate.php -y

# Quiet mode (suppress output)
php bin/migrate.php -q

# Auto-continue and quiet (used by setup.sh)
php bin/migrate.php -yq

# Dry run — show what would be executed without making changes
php bin/migrate.php -d

# Start from a specific version
php bin/migrate.php -v 7.2.0
```

| Flag | Description |
|------|-------------|
| `-y` | Auto-continue on errors (don't prompt) |
| `-q` | Quiet mode — suppress progress output |
| `-d` | Dry run — print SQL without executing |
| `-v VERSION` | Override starting version (run migrations from this version onward) |

### Run Once Scripts

Executes one-time PHP scripts from the `run-once/` directory. Each script runs only once — execution is tracked in the `run_once_scripts` table.

```bash
php bin/run-once.php
```

This is called automatically during setup and upgrades. Typically you don't need to run it manually unless instructed.

### Refresh Translation Files

Refreshes gettext catalogs for the current ePT instance. This is the command maintainers should run before opening translations in Poedit.

```bash
# Refresh all locale files for the current instance
php bin/refresh-translations.php

# Refresh one locale only
php bin/refresh-translations.php --locale=fr_FR

# Refresh only one DB lookup table while debugging
php bin/refresh-translations.php --table=r_possibleresult

# Skip optional AI prefill even if AI credentials are configured
php bin/refresh-translations.php --skip-ai
```

What it does:

- regenerates DB-backed translation strings from configured `r_*` tables
- updates `.po` files with new source strings
- recompiles `.mo` files
- optionally prefills empty translations if AI environment variables are configured

Typical maintainer workflow:

1. Run `php bin/refresh-translations.php`
2. Open `application/languages/{locale}/{locale}.po` in Poedit
3. Translate new entries and save

#### DB-backed strings accumulate

`application/languages/db-translation-strings.php` holds the lookup values from
`r_*` tables so `xgettext` can find them. Every instance has different lookup
data, so the file is merged on each run, not replaced. Strings your database does
not have are kept.

This means running the command on one instance never deletes another instance's
values, and the file is safe to commit. Repeated runs against the same database
produce no diff.

To rebuild from the current database alone, dropping everything else:

```bash
php bin/generate-db-translation-strings.php --prune
```

Use `--prune` only for a deliberate cleanup. It discards the other instances'
strings, which are then recoverable only from git history.

---

## Installation & Updates

### Setup (Fresh Install)

Automated installation script for Ubuntu. Downloads ePT, installs the LAMP stack, configures Apache, MySQL, cron jobs, and optionally sets up SSL.

```bash
sudo wget -O ept-setup.sh https://raw.githubusercontent.com/deforay/ept/master/bin/setup.sh
sudo chmod u+x ept-setup.sh
sudo ./ept-setup.sh
```

```bash
# With a local database SQL file
sudo ./ept-setup.sh --db /path/to/ept-base.sql

# With a URL to a database SQL file (supports .sql, .gz, .zip)
sudo ./ept-setup.sh --db https://example.com/ept-base.sql.gz

# With a custom database name
sudo ./ept-setup.sh --db-name myept

# With a specific database strategy for existing databases
sudo ./ept-setup.sh --db-strategy rename
```

| Flag | Description |
|------|-------------|
| `--db FILE_OR_URL` | Local file path or URL to a SQL file (.sql, .gz, .zip) to import |
| `--db-name NAME` | Database name (default: `ept`) |
| `--db-strategy` | What to do if the database already exists: `drop`, `rename` (default), or `use` |

During setup, if the server has a public IP and the domain name looks like a real domain (e.g., `ept.example.org`), the script will offer to set up SSL via Let's Encrypt. This is optional and defaults to no.

See the [Setup Guide](setup.md) for full installation instructions.

### SSL Setup (Post-Install)

If you skipped SSL during setup or want to add it later, you can set it up manually with Certbot:

```bash
# Install Certbot
sudo apt-get install -y certbot python3-certbot-apache

# Request a certificate (replace with your domain)
sudo certbot --apache -d yourdomain.example.org

# Verify auto-renewal is active
sudo certbot renew --dry-run
```

After installing the certificate, update `application/configs/application.ini`:

```ini
domain = https://yourdomain.example.org/
```

### Update (Existing Install)

Updates an existing ePT installation to the latest version.

> **Step-by-step procedure:** this section lists the options. For the full update procedure, including the run-from-GitHub one-liner, verification, and rollback, see [Updating an ePT installation](updating.md).

On a single installation, `sudo ept update` is the simplest form: it refreshes `ept-update` and runs it with `-p` set to this installation. Any flags after `update` are passed through, for example `sudo ept update -s -b`.

The `ept-update` command is installed automatically during setup, and `ept update` refreshes it on every run. If it's not available, install it manually:

```bash
sudo wget -O /usr/local/bin/ept-update https://raw.githubusercontent.com/deforay/ept/master/bin/upgrade.sh
sudo chmod +x /usr/local/bin/ept-update
```

```bash
# Default — prompts for the installation path
sudo ept-update

# Specific path
sudo ept-update -p /var/www/ept

# Update all ePT instances in /var/www
sudo ept-update -A

# Auto-detect instances, pick which to update
sudo ept-update -A -i

# Non-interactive — update all, skip system updates and backup prompts
sudo ept-update -A -s -b

# Move the server to PHP 8.5, then update
sudo ept-update --php 8.5
```

| Flag | Description |
|------|-------------|
| `-p PATH` | Specify the ePT installation path |
| `-A` | Auto-detect and update all ePT installations in `/var/www` |
| `-i` | Interactive instance selection (use with `-A`) |
| `-s` | Skip Ubuntu system updates |
| `-b` | Skip backup prompts |
| `--fpm` | Move the server from mod_php to PHP-FPM before the update. Every site is tested before and after. If one stops working, Apache goes back to mod_php |
| `--php VERSION` | Move the server to PHP `8.4` or `8.5` before the update. If the PHP test page fails on a site, the update switches the server back to the PHP it ran. See [Move a server to PHP 8.5](updating.md#move-a-server-to-php-85) |
