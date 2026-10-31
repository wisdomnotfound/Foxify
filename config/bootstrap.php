<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| FOXIFY - APPLICATION BOOTSTRAP
|--------------------------------------------------------------------------
| Starts a secure session, connects to MySQL, and provides shared helpers.
*/

$isHttps = (
    isset($_SERVER['HTTPS']) &&
    $_SERVER['HTTPS'] !== '' &&
    $_SERVER['HTTPS'] !== 'off'
);

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');

session_name('FOXIFYSESSID');

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}


/*
|--------------------------------------------------------------------------
| DATABASE CONNECTION
|--------------------------------------------------------------------------
| XAMPP default credentials are for local development only.
*/

$dbHost = 'localhost';
$dbName = 'foxify_db';
$dbUser = 'root';
$dbPass = '';

$dsn = "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4";

try {
    $pdo = new PDO(
        $dsn,
        $dbUser,
        $dbPass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

} catch (PDOException $exception) {
    error_log(
        'Foxify database connection failed: ' . $exception->getMessage()
    );

    http_response_code(500);

    exit(
        'FOXIFY is temporarily unavailable. Please try again later.'
    );
}



/*
|--------------------------------------------------------------------------
| HTML OUTPUT HELPER
|--------------------------------------------------------------------------
*/

function foxify_e(mixed $value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}


/*
|--------------------------------------------------------------------------
| CSRF PROTECTION
|--------------------------------------------------------------------------
*/

function foxify_csrf_token(): string
{
    if (
        !isset($_SESSION['csrf_token']) ||
        !is_string($_SESSION['csrf_token'])
    ) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function foxify_csrf_valid(mixed $submittedToken): bool
{
    return (
        is_string($submittedToken) &&
        isset($_SESSION['csrf_token']) &&
        is_string($_SESSION['csrf_token']) &&
        hash_equals(
            $_SESSION['csrf_token'],
            $submittedToken
        )
    );
}


/*
|--------------------------------------------------------------------------
| REDIRECT HELPER
|--------------------------------------------------------------------------
*/

function foxify_redirect(string $destination): void
{
    header('Location: ' . $destination);
    exit;
}