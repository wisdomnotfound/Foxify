<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| FOXIFY - LOGOUT
|--------------------------------------------------------------------------
| Ends the current user's session securely.
| Logout requests must use POST and include a valid CSRF token.
*/

require_once __DIR__ . '/config/bootstrap.php';

/*
|--------------------------------------------------------------------------
| ALLOW POST REQUESTS ONLY
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);

    exit('Method not allowed.');
}

/*
|--------------------------------------------------------------------------
| VALIDATE CSRF TOKEN
|--------------------------------------------------------------------------
*/

if (!foxify_csrf_valid($_POST['csrf_token'] ?? null)) {
    http_response_code(403);

    exit(
        'Invalid request. Please return to the page and try again.'
    );
}

/*
|--------------------------------------------------------------------------
| CLEAR SESSION DATA
|--------------------------------------------------------------------------
*/

$_SESSION = [];

/*
|--------------------------------------------------------------------------
| REMOVE SESSION COOKIE
|--------------------------------------------------------------------------
*/

if (ini_get('session.use_cookies')) {
    $cookieParams = session_get_cookie_params();

    setcookie(
        session_name(),
        '',
        [
            'expires' => time() - 42000,
            'path' => $cookieParams['path'],
            'domain' => $cookieParams['domain'],
            'secure' => $cookieParams['secure'],
            'httponly' => $cookieParams['httponly'],
            'samesite' => $cookieParams['samesite'] ?? 'Lax',
        ]
    );
}

/*
|--------------------------------------------------------------------------
| DESTROY SESSION
|--------------------------------------------------------------------------
*/

session_destroy();

/*
|--------------------------------------------------------------------------
| RETURN TO THE LANDING PAGE
|--------------------------------------------------------------------------
*/

header('Location: index.html');
exit;