
<?php

require_once __DIR__ . '/../config/bootstrap.php';

$identifier = '';
$error = '';
$successMessage = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);

/*
|--------------------------------------------------------------------------
| PROCESS LOGIN
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $csrfInput = $_POST['csrf_token'] ?? null;

    if (
        !is_string($csrfInput) ||
        !foxify_csrf_valid($csrfInput)
    ) {
        $error = 'Your session expired. Please refresh the page and try again.';

    } else {

        $identifierInput = $_POST['identifier'] ?? '';
        $passwordInput = $_POST['password'] ?? '';

        $identifier = is_string($identifierInput)
            ? trim($identifierInput)
            : '';

        $password = is_string($passwordInput)
            ? $passwordInput
            : '';

        $isEmail = filter_var(
            $identifier,
            FILTER_VALIDATE_EMAIL
        ) !== false;

        $isStudentId = preg_match(
            '/^[0-9]{3}-[0-9]{4}$/',
            $identifier
        ) === 1;

        if ((!$isEmail && !$isStudentId) || $password === '') {

            $error = 'Enter a valid email address or student ID (000-0000), and your password.';

        } else {

            try {

                // Select the permitted database column.
                $lookupColumn = $isEmail ? 'email' : 'student_id';

                $lookupValue = $isEmail
                    ? strtolower($identifier)
                    : $identifier;

                $statement = $pdo->prepare(
                    "SELECT
                        id,
                        full_name,
                        email,
                        student_id,
                        password_hash,
                        role,
                        status,
                        preferred_org
                     FROM users
                     WHERE {$lookupColumn} = :identifier
                     LIMIT 1"
                );

                $statement->execute([
                    'identifier' => $lookupValue,
                ]);

                $user = $statement->fetch(PDO::FETCH_ASSOC);

                /*
                |--------------------------------------------------------------------------
                | VERIFY ACCOUNT AND PASSWORD
                |--------------------------------------------------------------------------
                */

                if (
                    is_array($user) &&
                    $user['status'] === 'active' &&
                    password_verify($password, $user['password_hash'])
                ) {

                    // Upgrade the password hash when necessary.
                    if (
                        password_needs_rehash(
                            $user['password_hash'],
                            PASSWORD_DEFAULT
                        )
                    ) {

                        $newHash = password_hash(
                            $password,
                            PASSWORD_DEFAULT
                        );

                        if ($newHash === false) {
                            throw new RuntimeException(
                                'Password hash update failed.'
                            );
                        }

                        $updateHash = $pdo->prepare(
                            'UPDATE users
                             SET password_hash = :password_hash
                             WHERE id = :id'
                        );

                        $updateHash->execute([
                            'password_hash' => $newHash,
                            'id' => (int) $user['id'],
                        ]);
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | CREATE AUTHENTICATED SESSION
                    |--------------------------------------------------------------------------
                    */

                    session_regenerate_id(true);

                    $_SESSION['user_id'] = (int) $user['id'];
                    $_SESSION['user_name'] = $user['full_name'];
                    $_SESSION['user_email'] = $user['email'];
                    $_SESSION['user_role'] = $user['role'];
                    $_SESSION['preferred_org'] = $user['preferred_org'];
                    $_SESSION['authenticated_at'] = time();
                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                    /*
                    |--------------------------------------------------------------------------
                    | CHECK DEVELOPER AND PRESIDENT ASSIGNMENTS FIRST
                    |--------------------------------------------------------------------------
                    */

                    $leadershipStatement = $pdo->prepare(
                        'SELECT leadership_position
                         FROM foxify_leadership
                         WHERE user_id = :user_id
                         LIMIT 1'
                    );

                    $leadershipStatement->execute([
                        'user_id' => (int) $user['id'],
                    ]);

                    $leadershipPosition = $leadershipStatement->fetchColumn();

                    if ($leadershipPosition === 'developer') {
                        foxify_redirect('../developer/index.php');
                    }

                    if ($leadershipPosition === 'president') {
                        foxify_redirect('../president/index.php');
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | REGULAR ADMINISTRATOR
                    |--------------------------------------------------------------------------
                    */

                    if ($user['role'] === 'admin') {
                        foxify_redirect('../admin/index.php');
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | AUTHORIZED ORDER MANAGER
                    |--------------------------------------------------------------------------
                    */

                    $managerStatement = $pdo->prepare(
                        "SELECT 1
                         FROM foxify_order_manager_permissions
                         WHERE user_id = :user_id
                           AND status = 'active'
                         LIMIT 1"
                    );

                    $managerStatement->execute([
                        'user_id' => (int) $user['id'],
                    ]);

                    if ($managerStatement->fetchColumn()) {
                        foxify_redirect('../order-manager/index.php');
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | REGULAR STUDENT SHOPPING FLOW
                    |--------------------------------------------------------------------------
                    */

                    if ($user['preferred_org'] === null) {
                        foxify_redirect('../shop/select-organization.php');
                    }

                    foxify_redirect('../shop/index.php');
                }

                // Invalid credentials or inactive account.
                $error = 'Email/student ID or password is incorrect.';

            } catch (PDOException $exception) {

                error_log(
                    'Foxify login database error: ' . $exception->getMessage()
                );

                $error = 'We could not sign you in right now. Please try again later.';

            } catch (RuntimeException $exception) {

                error_log(
                    'Foxify login error: ' . $exception->getMessage()
                );

                $error = 'We could not sign you in right now. Please try again later.';
            }
        }
    }
}

$message = $error !== ''
    ? $error
    : (is_string($successMessage) ? $successMessage : '');

$messageState = $error !== ''
    ? 'error'
    : ($message !== '' ? 'success' : '');

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#111111">

    <title>Login — FOXIFY</title>

    <link rel="stylesheet" href="../auth.css">
    <script src="login.js?v=3" defer></script>
</head>
<body>
    <header class="auth-header">
        <a class="brand" href="../index.html" aria-label="Foxify home">
            <span class="brand-mark">F</span>
            <span class="brand-name">FOXIFY</span>
        </a>

        <a class="back-link" href="../index.html">
            <span aria-hidden="true">←</span>
            BACK TO STORE
        </a>
    </header>

    <main class="auth-layout">
        <section class="brand-panel" aria-labelledby="brand-title">
            <div class="panel-grid" aria-hidden="true"></div>
            <div class="panel-orbit" aria-hidden="true"></div>

            <p class="eyebrow">
                <span class="status-dot"></span>
                CITE MERCHANDISE STORE
            </p>

            <div class="brand-copy">
                <p class="overline">FOXIFY / ACCOUNT ACCESS</p>

                <h1 id="brand-title">
                    YOUR CITE.<br>
                    YOUR <span>IDENTITY.</span>
                </h1>

                <p class="brand-description">
                    Sign in to continue your Foxify experience and
                    keep your CITE merchandise in one place.
                </p>
            </div>

            <div class="panel-footer">
                <div class="footer-index">
                    01 <span>/</span> AUTHENTICATION
                </div>
                <div class="footer-line"></div>
                <p>MADE FOR THE CITE COMMUNITY</p>
            </div>
        </section>

        <section class="form-panel" aria-labelledby="login-title">
            <div class="form-topline">
                <span>ACCOUNT PORTAL</span>
                <span class="secure-label">
                    <span aria-hidden="true">✳</span>
                    FOXIFY ACCESS
                </span>
            </div>

            <div class="form-heading">
                <p class="eyebrow">WELCOME BACK</p>
                <h2 id="login-title">Sign in<span>.</span></h2>
                <p>Enter your account details to continue.</p>
            </div>

            <form
                id="loginForm"
                class="login-form"
                action="login.php"
                method="post"
            >
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= foxify_e(foxify_csrf_token()) ?>"
                >

                <div class="field-group">
                    <label for="identifier">Email address or Student ID</label>
                    <input
                        id="identifier"
                        name="identifier"
                        type="text"
                        placeholder="you@example.com or 123-4567"
                        autocomplete="username"
                        maxlength="254"
                        value="<?= foxify_e($identifier) ?>"
                        aria-describedby="identifierHint"
                        required
                    >
                    <p class="password-hint" id="identifierHint">
                        Use your email address or student ID in the format 000-0000.
                    </p>
                </div>

                <div class="field-group">
                    <div class="label-row">
                        <label for="password">Password</label>
                    </div>

                    <div class="password-wrap">
                        <input
                            id="password"
                            name="password"
                            type="password"
                            placeholder="Enter your password"
                            autocomplete="current-password"
                            required
                        >

                        <button
                            class="password-toggle"
                            id="passwordToggle"
                            type="button"
                            aria-label="Show password"
                            aria-controls="password"
                            aria-pressed="false"
                        >SHOW</button>
                    </div>
                </div>

                <p
                    id="formMessage"
                    class="form-message"
                    <?= $messageState !== ''
                        ? 'data-state="' . foxify_e($messageState) . '"'
                        : '' ?>
                    role="status"
                    aria-live="polite"
                ><?= foxify_e($message) ?></p>

                <button class="submit-btn" type="submit">
                    <span>SIGN IN</span>
                    <span class="submit-arrow" aria-hidden="true">→</span>
                </button>
            </form>

            <div class="form-divider">
                <span>FOXIFY / CITE</span>
            </div>

            <p class="register-prompt">
                New to Foxify?
                <span>
                    <a href="../register/register.php">Create an account</a>
                </span>
            </p>

            <p class="backend-note">
                FOXIFY ACCOUNT ACCESS / CITE COMMUNITY
            </p>
        </section>
    </main>

    <footer class="auth-footer">
        <span>© 2026 FOXIFY</span>
        <span>CITE MERCHANDISE STORE</span>
        <span>BUILT FOR YOUR IDENTITY.</span>
    </footer>
</body>
</html>