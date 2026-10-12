<?php

require_once __DIR__ . '/../config/bootstrap.php';

$errors = [];
$fullName = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    /*
    | Validate the CSRF token first.
    */

    if (!foxify_csrf_valid($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please refresh the page and try again.';
    }

    /*
    | Read and normalize input.
    */

    $nameInput = $_POST['full_name'] ?? '';
    $emailInput = $_POST['email'] ?? '';
    $passwordInput = $_POST['password'] ?? '';
    $confirmInput = $_POST['confirm_password'] ?? '';

    $fullName = is_string($nameInput)
        ? trim($nameInput)
        : '';

    $email = is_string($emailInput)
        ? strtolower(trim($emailInput))
        : '';

    $password = is_string($passwordInput)
        ? $passwordInput
        : '';

    $confirmPassword = is_string($confirmInput)
        ? $confirmInput
        : '';

    /*
    | Validate the full name.
    */

    $nameLength = function_exists('mb_strlen')
        ? mb_strlen($fullName, 'UTF-8')
        : strlen($fullName);

    if ($nameLength < 2 || $nameLength > 80) {
        $errors[] = 'Your name must contain between 2 and 80 characters.';
    }

    /*
    | Validate the email.
    */

    if (
        strlen($email) > 254 ||
        !filter_var($email, FILTER_VALIDATE_EMAIL)
    ) {
        $errors[] = 'Please enter a valid email address.';
    }

    /*
    | Validate the password.
    | Maximum 72 bytes keeps the policy compatible with bcrypt-based
    | PASSWORD_DEFAULT implementations.
    */

    if (
        strlen($password) < 8 ||
        strlen($password) > 72 ||
        !preg_match('/[A-Za-z]/', $password) ||
        !preg_match('/[0-9]/', $password)
    ) {
        $errors[] = 'Use a password with at least 8 characters, including a letter and a number. Maximum length: 72 bytes.';
    }

    if ($password !== $confirmPassword) {
        $errors[] = 'Your passwords do not match.';
    }

    /*
    | Insert the new account if validation passed.
    */

    if (empty($errors)) {

        try {

            $checkEmail = $pdo->prepare(
                'SELECT id FROM users WHERE email = :email LIMIT 1'
            );

            $checkEmail->execute([
                'email' => $email,
            ]);

            if ($checkEmail->fetch()) {

                $errors[] = 'An account with that email already exists.';

            } else {

                $passwordHash = password_hash(
                    $password,
                    PASSWORD_DEFAULT
                );

                if ($passwordHash === false) {
                    throw new RuntimeException(
                        'Password hashing failed.'
                    );
                }

                /*
                | Do not accept a role from the form.
                | MySQL assigns the default role: student.
                */

                $insertUser = $pdo->prepare(
                    'INSERT INTO users
                        (full_name, email, password_hash)
                     VALUES
                        (:full_name, :email, :password_hash)'
                );

                $insertUser->execute([
                    'full_name' => $fullName,
                    'email' => $email,
                    'password_hash' => $passwordHash,
                ]);

                /*
                | Regenerate the session ID and send a success message.
                */

                session_regenerate_id(true);

                $_SESSION['csrf_token'] = bin2hex(
                    random_bytes(32)
                );

                $_SESSION['flash_success'] =
                    'Your Foxify account has been created. You can now sign in.';

                foxify_redirect('../login/login.php');
            }

        } catch (PDOException $exception) {

            error_log(
                'Foxify registration database error: ' .
                $exception->getMessage()
            );

            if ($exception->getCode() === '23000') {

                $errors[] = 'An account with that email already exists.';

            } else {

                $errors[] = 'We could not create your account right now. Please try again later.';

            }

        } catch (RuntimeException $exception) {

            error_log(
                'Foxify registration error: ' .
                $exception->getMessage()
            );

            $errors[] = 'We could not create your account right now. Please try again later.';
        }
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#111111">

    <title>Create Account — FOXIFY</title>

    <!-- Shared styles used by login and registration -->
    <link rel="stylesheet" href="../auth.css">

    <!-- Styles specific to registration -->
    <link rel="stylesheet" href="register.css">

    <script src="register.js" defer></script>
</head>

<body>

    <!-- HEADER -->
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


    <!-- MAIN REGISTRATION LAYOUT -->
    <main class="auth-layout register-layout">

        <!-- LEFT BRAND PANEL -->
        <section class="brand-panel" aria-labelledby="brand-title">

            <div class="panel-grid" aria-hidden="true"></div>
            <div class="panel-orbit" aria-hidden="true"></div>

            <p class="eyebrow">
                <span class="status-dot"></span>
                CITE MERCHANDISE STORE
            </p>

            <div class="brand-copy">

                <p class="overline">
                    FOXIFY / NEW ACCOUNT
                </p>

                <h1 id="brand-title">
                    JOIN THE<br>
                    CITE <span>COMMUNITY.</span>
                </h1>

                <p class="brand-description">
                    Create your Foxify account and get ready
                    to explore official College of Information
                    Technology Education merchandise.
                </p>

            </div>

            <div class="panel-footer">

                <div class="footer-index">
                    02 <span>/</span> REGISTRATION
                </div>

                <div class="footer-line"></div>

                <p>MADE FOR THE CITE COMMUNITY</p>

            </div>

        </section>


        <!-- REGISTRATION FORM PANEL -->
        <section class="form-panel" aria-labelledby="register-title">

            <div class="form-topline">
                <span>ACCOUNT PORTAL</span>

                <span class="secure-label">
                    <span aria-hidden="true">✳</span>
                    CREATE ACCOUNT
                </span>
            </div>


            <div class="form-heading">

                <p class="eyebrow">
                    START HERE
                </p>

                <h2 id="register-title">
                    Sign up<span>.</span>
                </h2>

                <p>
                    Enter your details to prepare your Foxify account.
                </p>

            </div>


            <form
    id="registerForm"
    class="auth-form"
    action="register.php"
    method="post"
>
    <input
        type="hidden"
        name="csrf_token"
        value="<?= foxify_e(foxify_csrf_token()) ?>"
    >

                <!-- FULL NAME -->
                <div class="field-group">

                    <label for="fullName">
                        Full name
                    </label>

                    <input
                        id="fullName"
                        name="full_name"
                        type="text"
                        placeholder="Enter your full name"
                        autocomplete="name"
                        minlength="2"
                        maxlength="80"
                        required
                    >

                </div>


                <!-- EMAIL -->
                <div class="field-group">

                    <label for="email">
                        Email address
                    </label>

                    <input
                        id="email"
                        name="email"
                        type="email"
                        placeholder="you@example.com"
                        autocomplete="email"
                        inputmode="email"
                        maxlength="254"
                        required
                    >

                </div>


                <!-- PASSWORD -->
                <div class="field-group">

                    <label for="password">
                        Password
                    </label>

                    <div class="password-wrap">

                        <input
                            id="password"
                            name="password"
                            type="password"
                            placeholder="Create a password"
                            autocomplete="new-password"
                            minlength="8"
                            pattern="(?=.*[A-Za-z])(?=.*[0-9]).{8,}"
                            title="Use at least 8 characters, including a letter and a number."
                            aria-describedby="passwordHint"
                            required
                        >

                        <button
                            class="password-toggle"
                            type="button"
                            data-password-toggle="password"
                            aria-controls="password"
                            aria-label="Show password"
                            aria-pressed="false"
                        >SHOW</button>

                    </div>

                    <p class="password-hint" id="passwordHint">
                        Use at least 8 characters, including a letter and a number.
                    </p>

                    <ul class="password-rules" aria-label="Password requirements">
                        <li data-password-rule="length">8+ characters</li>
                        <li data-password-rule="letter">1 letter</li>
                        <li data-password-rule="number">1 number</li>
                    </ul>

                </div>


                <!-- CONFIRM PASSWORD -->
                <div class="field-group">

                    <label for="confirmPassword">
                        Confirm password
                    </label>

                    <div class="password-wrap">

                        <input
                            id="confirmPassword"
                            name="confirm_password"
                            type="password"
                            placeholder="Enter your password again"
                            autocomplete="new-password"
                            minlength="8"
                            aria-describedby="confirmHint"
                            required
                        >

                        <button
                            class="password-toggle"
                            type="button"
                            data-password-toggle="confirmPassword"
                            aria-controls="confirmPassword"
                            aria-label="Show confirmation password"
                            aria-pressed="false"
                        >SHOW</button>

                    </div>

                    <p class="password-hint" id="confirmHint">
                        Both password fields must match.
                    </p>

                </div>


                <!-- FORM FEEDBACK -->
                <p
                    id="formMessage"
                    class="form-message"
                    role="status"
                    aria-live="polite"
                ></p>


                <!-- SUBMIT -->
                <button class="submit-btn" type="submit">

                    <span>CREATE ACCOUNT</span>

                    <span class="submit-arrow" aria-hidden="true">
                        →
                    </span>

                </button>

            </form>


            <div class="form-divider">
                <span>FOXIFY / CITE</span>
            </div>


            <p class="register-prompt">
                Already have an account?
                <span>
                    <a href="../login/login.html">Sign in</a>
                </span>
            </p>


            <p class="backend-note">
                Registration preview only. Account creation will be enabled
                when the PHP and database backend is connected.
            </p>

        </section>

    </main>


    <!-- FOOTER -->
    <footer class="auth-footer">

        <span>© 2026 FOXIFY</span>
        <span>CITE MERCHANDISE STORE</span>
        <span>BUILT FOR YOUR IDENTITY.</span>

    </footer>

</body>
</html>