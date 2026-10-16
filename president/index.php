<?php

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/auth.php';

/*
|--------------------------------------------------------------------------
| REQUIRE AN ACTIVE ACCOUNT
|--------------------------------------------------------------------------
*/

$user = foxify_require_active_user(
    $pdo,
    '../login/login.php'
);

/*
|--------------------------------------------------------------------------
| VERIFY PRESIDENT ASSIGNMENT
|--------------------------------------------------------------------------
*/

$presidentCheck = $pdo->prepare(
    "SELECT 1
     FROM foxify_leadership
     WHERE leadership_position = 'president'
       AND user_id = :user_id
     LIMIT 1"
);

$presidentCheck->execute([
    'user_id' => (int) $user['id'],
]);

if (!$presidentCheck->fetchColumn()) {

    $developerCheck = $pdo->prepare(
        "SELECT 1
         FROM foxify_leadership
         WHERE leadership_position = 'developer'
           AND user_id = :user_id
         LIMIT 1"
    );

    $developerCheck->execute([
        'user_id' => (int) $user['id'],
    ]);

    if ($developerCheck->fetchColumn()) {
        foxify_redirect('../developer/index.php');
    }

    if ($user['role'] === 'admin') {
        foxify_redirect('../admin/index.php');
    }

    foxify_redirect('../shop/index.php');
}

$errors = [];

/*
|--------------------------------------------------------------------------
| AUTHORIZE OR REVOKE ORDER-MANAGER ACCESS
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = $_POST['action'] ?? '';
    $submittedId = $_POST['student_id'] ?? '';

    $studentId = is_string($submittedId)
        ? trim($submittedId)
        : '';

    if (!foxify_csrf_valid($_POST['csrf_token'] ?? null)) {

        $errors[] =
            'Your session expired. Refresh the page and try again.';

    } elseif (
        !in_array($action, ['authorize', 'revoke'], true)
    ) {

        $errors[] = 'Invalid action.';

    } elseif (
        $studentId === '' ||
        strlen($studentId) > 32
    ) {

        $errors[] = 'Enter a valid student ID number.';

    } else {

        try {

            /*
            |--------------------------------------------------------------------------
            | FIND THE REGISTERED ACCOUNT BY STUDENT ID
            |--------------------------------------------------------------------------
            */

            $studentStatement = $pdo->prepare(
                'SELECT
                    id,
                    full_name,
                    email,
                    student_id,
                    role,
                    status
                 FROM users
                 WHERE student_id = :student_id
                 LIMIT 1'
            );

            $studentStatement->execute([
                'student_id' => $studentId,
            ]);

            $target = $studentStatement->fetch();

            if (!$target) {

                $errors[] =
                    'No registered account has that student ID. '
                    . 'Confirm the ID is saved on the account first.';

            } elseif (
                (int) $target['id'] === (int) $user['id']
            ) {

                $errors[] =
                    'You cannot authorize your own account.';

            } elseif ($target['role'] !== 'student') {

                $errors[] =
                    'Only student accounts can receive order-manager access.';

            } elseif ($target['status'] !== 'active') {

                $errors[] =
                    'This student account is inactive.';

            } else {

                /*
                |--------------------------------------------------------------------------
                | PREVENT LEADERS FROM BEING AUTHORIZED AS ORDER MANAGERS
                |--------------------------------------------------------------------------
                */

                $leadershipStatement = $pdo->prepare(
                    'SELECT leadership_position
                     FROM foxify_leadership
                     WHERE user_id = :user_id
                     LIMIT 1'
                );

                $leadershipStatement->execute([
                    'user_id' => (int) $target['id'],
                ]);

                if ($leadershipStatement->fetch()) {

                    $errors[] =
                        'Leadership accounts cannot be assigned as order managers.';

                } elseif ($action === 'authorize') {

                    /*
                    |--------------------------------------------------------------------------
                    | AUTHORIZE OR RESTORE ACCESS
                    |--------------------------------------------------------------------------
                    */

                    $authorizeStatement = $pdo->prepare(
                        "INSERT INTO foxify_order_manager_permissions
                            (
                                user_id,
                                authorized_by,
                                status,
                                authorized_at,
                                revoked_at
                            )
                         VALUES
                            (
                                :user_id,
                                :authorized_by,
                                'active',
                                CURRENT_TIMESTAMP,
                                NULL
                            )
                         ON DUPLICATE KEY UPDATE
                            authorized_by = VALUES(authorized_by),
                            status = 'active',
                            authorized_at = CURRENT_TIMESTAMP,
                            revoked_at = NULL"
                    );

                    $authorizeStatement->execute([
                        'user_id' => (int) $target['id'],
                        'authorized_by' => (int) $user['id'],
                    ]);

                    $_SESSION['flash_success'] =
                        'Order-manager access is now active.';

                    foxify_redirect('index.php');

                } else {

                    /*
                    |--------------------------------------------------------------------------
                    | REVOKE ACCESS
                    |--------------------------------------------------------------------------
                    */

                    $revokeStatement = $pdo->prepare(
                        "UPDATE foxify_order_manager_permissions
                         SET
                            status = 'revoked',
                            authorized_by = :authorized_by,
                            revoked_at = CURRENT_TIMESTAMP
                         WHERE user_id = :user_id
                           AND status = 'active'"
                    );

                    $revokeStatement->execute([
                        'authorized_by' => (int) $user['id'],
                        'user_id' => (int) $target['id'],
                    ]);

                    if ($revokeStatement->rowCount() < 1) {

                        $errors[] =
                            'That student does not currently have active order-manager access.';

                    } else {

                        $_SESSION['flash_success'] =
                            'Order-manager access has been revoked.';

                        foxify_redirect('index.php');
                    }
                }
            }

        } catch (PDOException $exception) {

            error_log(
                'Foxify president permission error: ' .
                $exception->getMessage()
            );

            $errors[] =
                'The permission change could not be saved. Please try again.';
        }
    }
}

/*
|--------------------------------------------------------------------------
| FETCH ORDER-MANAGER LIST
|--------------------------------------------------------------------------
*/

$listStatement = $pdo->query(
    "SELECT
        p.status AS permission_status,
        p.authorized_at,
        p.revoked_at,
        u.id,
        u.full_name,
        u.email,
        u.student_id
     FROM foxify_order_manager_permissions AS p
     INNER JOIN users AS u
        ON u.id = p.user_id
     ORDER BY
        CASE WHEN p.status = 'active' THEN 0 ELSE 1 END,
        p.authorized_at DESC"
);

$orderManagers = $listStatement->fetchAll();

$flashMessage = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#111111">

    <title>FOXIFY — President Dashboard</title>

    <link rel="stylesheet" href="../shop/shop.css">
    <link rel="stylesheet" href="president.css">
</head>

<body class="shop-body president-body">

    <header class="shop-header">

        <a class="shop-brand" href="index.php">
            <span class="shop-brand-mark">F</span>
            <span>FOXIFY / PRESIDENT</span>
        </a>

        <form action="../logout.php" method="post">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= foxify_e(foxify_csrf_token()) ?>"
            >

            <button class="president-logout" type="submit">
                LOG OUT
            </button>

        </form>

    </header>

    <main class="shop-container president-container">

        <section class="president-heading">

            <p class="shop-eyebrow">
                FOXIFY / ORDER ADMINISTRATION
            </p>

            <h1>
                PRESIDENT<br>
                <span>DASHBOARD.</span>
            </h1>

            <p>
                Welcome, <?= foxify_e($user['full_name']) ?>.
                Authorize student accounts to help manage merchandise orders.
            </p>

        </section>

        <?php if ($flashMessage !== ''): ?>
            <div class="shop-success" role="status">
                <?= foxify_e($flashMessage) ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($errors)): ?>
            <div class="shop-alert" role="alert">
                <?php foreach ($errors as $error): ?>
                    <p><?= foxify_e($error) ?></p>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <!-- AUTHORIZE BY STUDENT ID -->

        <section class="president-panel">

            <p class="shop-eyebrow">
                ACCESS CONTROL / 01
            </p>

            <h2>ORDER-MANAGER PERMISSIONS</h2>

            <p class="president-description">
                Enter the student ID number already registered
                to an active student account.
            </p>

            <form
                class="president-form"
                action="index.php"
                method="post"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= foxify_e(foxify_csrf_token()) ?>"
                >

                <label for="student_id">
                    STUDENT ID NUMBER
                </label>

                <input
                    type="text"
                    id="student_id"
                    name="student_id"
                    maxlength="32"
                    placeholder="Enter registered student ID"
                    autocomplete="off"
                    required
                >

                <button
                    type="submit"
                    name="action"
                    value="authorize"
                    class="shop-primary-button"
                >
                    AUTHORIZE / RESTORE ACCESS
                    <span aria-hidden="true">→</span>
                </button>

            </form>

        </section>

        <!-- CURRENT PERMISSIONS -->

        <section class="president-panel">

            <p class="shop-eyebrow">
                ACCESS CONTROL / 02
            </p>

            <h2>AUTHORIZED STUDENTS</h2>

            <?php if (empty($orderManagers)): ?>

                <div class="shop-empty-state">
                    <h3>No order managers yet.</h3>

                    <p>
                        Once a registered student is authorized,
                        their permission record will appear here.
                    </p>
                </div>

            <?php else: ?>

                <div class="president-table-wrap">

                    <table class="president-table">

                        <thead>
                            <tr>
                                <th>STUDENT ID</th>
                                <th>NAME</th>
                                <th>STATUS</th>
                                <th>ACTION</th>
                            </tr>
                        </thead>

                        <tbody>

                        <?php foreach ($orderManagers as $manager): ?>

                            <tr>

                                <td>
                                    <?= foxify_e($manager['student_id']) ?>
                                </td>

                                <td>
                                    <strong>
                                        <?= foxify_e($manager['full_name']) ?>
                                    </strong>

                                    <small>
                                        <?= foxify_e($manager['email']) ?>
                                    </small>
                                </td>

                                <td>
                                    <span class="permission-status">
                                        <?= foxify_e(
                                            strtoupper($manager['permission_status'])
                                        ) ?>
                                    </span>
                                </td>

                                <td>

                                    <form
                                        action="index.php"
                                        method="post"
                                    >

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= foxify_e(foxify_csrf_token()) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="student_id"
                                            value="<?= foxify_e($manager['student_id']) ?>"
                                        >

                                        <?php if (
                                            $manager['permission_status'] === 'active'
                                        ): ?>

                                            <button
                                                type="submit"
                                                name="action"
                                                value="revoke"
                                                class="president-revoke-button"
                                            >
                                                REVOKE
                                            </button>

                                        <?php else: ?>

                                            <button
                                                type="submit"
                                                name="action"
                                                value="authorize"
                                                class="president-restore-button"
                                            >
                                                RESTORE
                                            </button>

                                        <?php endif; ?>

                                    </form>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

            <?php endif; ?>

        </section>

        <a
            href="../shop/index.php"
            class="shop-secondary-button"
        >
            RETURN TO SHOP
        </a>

    </main>

    <footer class="shop-footer">
        <span>© 2026 FOXIFY</span>
        <span>PRESIDENTIAL CONTROL</span>
        <span>ORDER-MANAGER AUTHORIZATION</span>
    </footer>

</body>
</html>