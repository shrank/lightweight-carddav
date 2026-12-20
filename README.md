# lightweight-carddav

A minimal, self-hosted **CardDAV server** that serves **exactly one address book to one user** — nothing else. A thin script on top of the [sabre/dav](https://sabre.io/dav/) 4.x framework (the same sync engine inside Baïkal) with the admin UI, CalDAV and all other extras stripped away.

**Purpose:** keep your contacts in sync between phone and desktop. **Usage:** point your contacts app at `https://your-host/server.php/`, log in once with the credentials defined on the webserver, done. There is nothing else to manage.

---

## Design decisions

| Topic | Decision | Why |
|---|---|---|
| CardDAV engine | sabre/dav 4.x | Battle-tested, maintained (BSD-3), no admin UI needed |
| Database | MySQL / MariaDB via **PDO** | One DB for contacts, easy to back up |
| Authentication | **Webserver** (`.htaccess`/`.htpasswd`) | PHP never sees a password — no credential handling, no `users` table |
| Address books | **Exactly one**, fixed in config | Simplicity beats flexibility here |
| Dependencies | **Vendored** (`vendor/` committed) | Plesk deploy = file upload. No composer, no SSH on the host |
| Discovery | `/.well-known/carddav` redirect | Standard client auto-discovery |

## Requirements

- Plesk (or any Apache) web hosting where **Apache processes PHP** (Plesk default) so `.htaccess` works
- **PHP 8.1+** with `pdo_mysql` plus `ctype, dom, iconv, json, mbstring, simplexml, spl` — all present in Plesk's default PHP setup
- **MySQL 5.7+/8.0 or MariaDB 10.3+**
- **HTTPS** on the domain — mandatory: HTTP Basic auth on plain HTTP = passwords in clear text
- Client app (phone/desktop contacts app) — see [Client setup](#client-setup)

## Repository layout

| Path | Purpose |
|---|---|
| `server.php` | The whole application: boots sabre/dav, MySQL backend, the single address book |
| `config.php` | Runtime config — **created by you from the example, never committed** |
| `config.php.example` | Configuration template |
| `schema.sql` | MySQL schema: `principals`, `groupmembers`, `addressbooks`, `cards`, `addressbookchanges` |
| `.htaccess` | Denies direct access to `config.php`, `schema.sql`, `.htpasswd` |
| `.htpasswd` | Webserver password file — **created by you/Plesk, never committed** |
| `composer.json` / `composer.lock` | Dependency definition & lock file (for updating later) |
| `vendor/` | Vendored dependencies — **committed on purpose** |

## Quick start on Plesk

### 1. Create the database

Plesk → **Databases** → add a database and database user (e.g. `carddav` / `carddav_user`).

### 2. Import the schema and seed data

phpMyAdmin → *Import* → `schema.sql`. Then in the *SQL* tab, create the principal and the address book (**replace `john` / `john@example.org`**):

```sql
INSERT INTO principals (uri, email, displayname)
VALUES ('principals/john', 'john@example.org', 'John');

INSERT INTO addressbooks (principaluri, displayname, uri)
VALUES ('principals/john', 'Contacts', 'contacts');
```

> The `principals/…` prefix in `uri` is fixed. The principal name **must match the webserver username** from step 4 (here: `john`).

### 3. Upload the repository

Everything (including `vendor/`) is in the repo. Upload via Plesk → **Git** (clone) or **File Manager** (ZIP) into the document root, e.g. `httpdocs/`.

### 4. Configure and protect

Copy `config.php.example` → `config.php` and fill in your values (see [Configuration reference](#configuration-reference)).

Password-protect the directory — Plesk → **Password-Protected Directories** (generates `.htaccess` + bcrypt `.htpasswd` for you). Add user **`john`** with a strong password. CLI alternative:

```bash
htpasswd -B -c .htpasswd john
```

> If the host serves PHP through **nginx** directly, `.htaccess` is ignored — protect the directory in Plesk → *Apache & nginx Settings* → *Additional nginx directives* instead:
>
> ```nginx
> auth_basic "contacts";
> auth_basic_user_file /var/www/vhosts/your-host/.htpasswd;
> fastcgi_param REMOTE_USER $remote_user;
> ```
>
> The `REMOTE_USER` line is what puts the authenticated user into PHP — the server only ever uses `REMOTE_USER` (adapt the `.htpasswd` path to your subscription).

### 5. Enable HTTPS

Plesk → **SSL/TLS Certificates** → Let's Encrypt. Clients must use the `https://` URL.

### 6. Well-known redirect (recommended)

Already included in the repo's `.htaccess`. If the host ignores `.htaccess`, add it manually — Plesk → *Apache & nginx Settings* → *Additional Apache directives*:

```apache
Redirect permanent /.well-known/carddav https://your-host/server.php/
```

### 7. Verify

```bash
curl -u john:'YourPassword' https://your-host/server.php/principals/john/
```

Expect XML with `d:multistatus`. A browser at `/server.php/` shows one basic-auth prompt (401); after logging in it answers **501 Not Implemented** — that is expected: this is a DAV endpoint with no browser UI. Verify with the curl command above or a contacts client.

## Configuration reference

`config.php` (returned as array):

```php
<?php
return [
    'dsn'               => 'mysql:dbname=carddav;host=localhost;charset=utf8mb4',
    'db_user'           => 'carddav_user',
    'db_password'       => '……',
    // Public path of server.php, trailing slash required - use the path only
    // (sabre/dav requires a path; absolute URLs are stripped automatically).
    'base_uri'          => '/server.php/',
    // must match the principals row AND the webserver username:
    'principal_uri'     => 'principals/john',
    // must match the addressbooks row:
    'address_book_uri'  => 'contacts',
];
```

## Database schema

Official sabre/dav MySQL schema (`examples/sql/mysql.{principals,addressbooks}.sql`), merged into `schema.sql`:

| Table | Role |
|---|---|
| `principals` | Your single principal row (`principals/john`) |
| `groupmembers` | Part of the official schema; unused (no groups) |
| `addressbooks` | The single address book row created in step 2 |
| `cards` | vCard text blob, one row per contact (+ etag, size, lastmodified) |
| `addressbookchanges` | Change log behind WebDAV `sync-collection` tokens |

InnoDB, `utf8mb4`.

## Client setup

Use the webserver username + password everywhere (`john` / `.htpasswd` password).

| Client | URL to use |
|---|---|
| Universal (always works) | `https://your-host/server.php/principals/john` |
| Short form (needs well-known redirect) | `https://your-host/server.php/` |

- **DAVx⁵** (Android): Add account → *Direct URL* → short URL
- **iOS / macOS Contacts**: Accounts → Add → Other → CardDAV, server `your-host/server.php/`
- **Thunderbird**: Address Book → New → CardDAV → universal URL

## Updating dependencies

Run on your **workstation** (PHP 8.1 + composer), not on the host:

```bash
composer update sabre/dav
php -l server.php       # syntax check
# then commit composer.json, composer.lock and vendor/
```

> Do not smoke-test with the PHP built-in web server: it never sets `REMOTE_USER`, so the server correctly refuses every request (401). The real test is a Plesk staging subdomain or any Apache that performs the authentication.

## Troubleshooting

| Symptom | Fix |
|---|---|
| 401 everywhere, response says *REMOTE_USER missing* | Directory protection not active or PHP not processed by Apache — re-check step 4 (Plesk Password-Protected Directories or nginx directives) |
| Provider rejects `CGIPassAuth` | Remove the line — not needed: PHP never reads the Authorization header, only `REMOTE_USER` |
| 404 on `PROPFIND` | `principal_uri` doesn't match the `principals` row, or the address book row is missing |
| Address book empty on the phone | Wrong URL/credentials, or `principaluri` ≠ `principals/john` |
| Client ignores `.well-known` | Use the universal URL (`…/server.php/principals/john`) |
| 401 never accepted though the client uses correct credentials | Webserver username doesn't match `principal_uri` (mismatch is written to the Plesk error log) |
| Browser gets `501 Not Implemented` on `/server.php/` | Expected — no browser UI; use curl or a contacts client |
| 500 / empty response | Check Plesk error log; DB credentials, `pdo_mysql` enabled, `chmod 600 config.php` |

## Security notes

- HTTPS is **mandatory** — Basic auth sends the password with every request.
- `.htpasswd` stores a bcrypt hash; never plain text.
- `config.php` contains DB credentials — blocked by `.htaccess`, kept out of git.
- PHP never sees the password and ignores `PHP_AUTH_USER`, so an Authorization header without a real webserver check cannot get in; the webserver username must equal `principal_uri` (enforced in `server.php`).
- Creating collections (MKCOL) and deleting the configured address book are blocked in code; client changes are limited to cards.
- No user management, no admin UI, no write access beyond the one address book.

## Credits

Built on [sabre/dav](https://sabre.io/dav/) (BSD-3-Clause), vendored in `vendor/` — see its `LICENSE`.

