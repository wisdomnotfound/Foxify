
<?php



/*
|--------------------------------------------------------------------------
| FOXIFY - SHARED AUTHENTICATION HELPERS
|--------------------------------------------------------------------------
| Reusable checks for signed-in users and administrator permissions.
| Load bootstrap.php before this file.
*/

/**
 * Clear the current session and expire its cookie.
 */
function foxify_clear_session(): void
{
    $_SESSION = [];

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

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

/**
 * Require a valid, active account and return its current database record.
 */
function foxify_require_active_user(
    PDO $pdo,
    string $loginPath
): array {
    $userId = filter_var(
        $_SESSION['user_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($userId === false) {
        foxify_redirect($loginPath);
    }

    $statement = $pdo->prepare(
        'SELECT id, full_name, email, role, status, preferred_org
         FROM users
         WHERE id = :id
         LIMIT 1'
    );

    $statement->execute([
        'id' => $userId,
    ]);

    $user = $statement->fetch();

    if (!is_array($user) || $user['status'] !== 'active') {
        foxify_clear_session();
        foxify_redirect($loginPath);
    }

    // Refresh account details from the database.
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['user_name'] = $user['full_name'];
    $_SESSION['user_email'] = $user['email'];
    $_SESSION['user_role'] = $user['role'];
    $_SESSION['preferred_org'] = $user['preferred_org'];

    return $user;
}

/**
 * Redirect users who do not have the required role.
 */
function foxify_require_role(
    array $user,
    string $requiredRole,
    string $redirectPath
): void {
    if (($user['role'] ?? null) !== $requiredRole) {
        foxify_redirect($redirectPath);
    }
}
