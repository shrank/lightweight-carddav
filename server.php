<?php

/**
 * lightweight-carddav - minimal CardDAV server (one address book, one user)
 *
 * Purpose: self-hosted CardDAV for exactly one address book, built on sabre/dav 4.x.
 * Authentication is handled by the webserver (.htaccess/.htpasswd); PHP only trusts
 * REMOTE_USER, never sees a password, and never falls back to PHP_AUTH_USER.
 * Exactly one address book is enforced in code (no MKCOL, no deleting the book).
 *
 * Usage: deployed into the Plesk document root, requests reach /server.php/.
 * Deployment guide: see README.md
 *
 * Requirements: PHP 8.1+ (pdo_mysql, ctype, dom, iconv, json, mbstring,
 * simplexml, spl), MySQL/MariaDB, webserver Basic auth, HTTPS.
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/vendor/autoload.php';

if (!file_exists(__DIR__ . '/config.php')) {
    http_response_code(500);
    error_log('lightweight-carddav: missing config.php - copy config.php.example to config.php and edit it.');
    exit(1);
}

$config = require __DIR__ . '/config.php';

$requiredKeys = ['dsn', 'db_user', 'db_password', 'base_uri', 'principal_uri', 'address_book_uri'];
foreach ($requiredKeys as $key) {
    if (!isset($config[$key])) {
        http_response_code(500);
        error_log("lightweight-carddav: config.php is missing '{$key}'.");
        exit(1);
    }
}

/**
 * Webserver-authentication backend.
 *
 * Accepts only REMOTE_USER / REDIRECT_REMOTE_USER (set by Apache after Basic
 * auth). PHP_AUTH_USER is never trusted, so an Authorization header without a
 * real webserver check can never get in. The webserver user must also match
 * the configured principal.
 */
class RemoteUserBackend extends Sabre\DAV\Auth\Backend\Apache
{
    private $principalUri;

    public function __construct($principalUri)
    {
        $this->principalUri = $principalUri;
    }

    public function check(Sabre\HTTP\RequestInterface $request, Sabre\HTTP\ResponseInterface $response)
    {
        $user = $request->getRawServerValue('REMOTE_USER');
        if (null === $user) {
            $user = $request->getRawServerValue('REDIRECT_REMOTE_USER');
        }
        if (null === $user) {
            return [false, 'Not authenticated by the webserver (REMOTE_USER missing).'];
        }

        if ($user !== basename($this->principalUri)) {
            error_log("lightweight-carddav: webserver user '{$user}' does not match configured principal '{$this->principalUri}'.");
            return [false, 'Webserver user does not match the configured principal.'];
        }

        return [true, $this->principalUri];
    }
}

try {
    $pdo = new PDO($config['dsn'], $config['db_user'], $config['db_password'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $principalBackend = new Sabre\DAVACL\PrincipalBackend\PDO($pdo);
    $carddavBackend   = new Sabre\CardDAV\Backend\PDO($pdo);

    $nodes = [
        new Sabre\DAVACL\PrincipalCollection($principalBackend),
        new Sabre\CardDAV\AddressBookRoot($principalBackend, $carddavBackend),
    ];

    $server = new Sabre\DAV\Server($nodes);

    // sabre requires the base uri as a PATH only; strip scheme/host if given
    $baseUri = $config['base_uri'];
    if (false !== strpos($baseUri, '://')) {
        $baseUri = parse_url($baseUri, PHP_URL_PATH) ?: '/';
    }
    $server->setBaseUri($baseUri);

    $server->addPlugin(new Sabre\DAV\Auth\Plugin(new RemoteUserBackend($config['principal_uri'])));
    $server->addPlugin(new Sabre\DAVACL\Plugin());
    $server->addPlugin(new Sabre\CardDAV\Plugin());
    $server->addPlugin(new Sabre\DAV\Sync\Plugin());

    // Exactly one address book: block collection creation everywhere...
    $server->on('beforeMethod:MKCOL', function () {
        throw new Sabre\DAV\Exception\Forbidden('Collections cannot be created on this server.');
    });

    // ...and block deletion of the configured address book itself; beforeUnbind
    // also covers COPY/MOVE overwrites (deleting cards stays allowed).
    $addressBookPath = 'addressbooks/' . basename($config['principal_uri']) . '/' . $config['address_book_uri'];
    $server->on('beforeUnbind', function ($path) use ($addressBookPath) {
        if (trim($path, '/') === $addressBookPath) {
            throw new Sabre\DAV\Exception\Forbidden('The address book is fixed by configuration.');
        }
    });

    $server->exec();
} catch (PDOException $e) {
    http_response_code(500);
    error_log('lightweight-carddav: database error: ' . $e->getMessage());
    exit(1);
}
