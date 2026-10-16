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
| REQUIRE THE ASSIGNED DEVELOPER
|--------------------------------------------------------------------------
| Having the admin role alone is not sufficient.
*/

$developerCheck = $pdo->prepare(
    "SELECT leadership_position
     FROM foxify_leadership
     WHERE user_id = :user_id
       AND leadership_position = 'developer'
     LIMIT 1"
);

$developerCheck->execute([
    'user_id' => (int) $user['id'],
]);

$isDeveloper = $developerCheck->fetch();

if (!$isDeveloper) {
    if ($user['role'] === 'admin') {
        foxify_redirect('../admin/index.php');
    }

    foxify_redirect('../shop/index.php');
}

/*
|--------------------------------------------------------------------------
| HANDLE PRESIDENT APPOINTMENT
|--------------------------------------------------------------------------
*/

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!foxify_csrf_valid($_POST['csrf_token'] ?? null)) {

        $errors[] =
            'Your session expired. Refresh the page and try again.';

    } else {

        $submittedId = $_POST['president_id'] ?? '';

        $presidentId = is_string($submittedId)
            ? filter_var(
                $submittedId,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            )
            : false;

        if ($presidentId === false) {

            $errors[] = 'Please select a valid account.';

        } elseif ((int) $presidentId === (int) $user['id']) {

            $errors[] =
                'The developer cannot also be appointed president.';

        } else {

            $targetStatement = $pdo->prepare(
                'SELECT id, status
                 FROM users
                 WHERE id = :id
                 LIMIT 1'
            );

            $targetStatement->execute([
                'id' => (int) $presidentId,
            ]);

            $targetUser = $targetStatement->fetch();

            if (
                !$targetUser ||
                $targetUser['status'] !== 'active'
            ) {

                $errors[] =
                    'The selected account does not exist or is inactive.';

            } else {

                /*
                |--------------------------------------------------------------------------
                | Do not assign an account already holding another leadership position.
                |--------------------------------------------------------------------------
                */

                $existingAssignment = $pdo->prepare(
                    'SELECT leadership_position
                     FROM foxify_leadership
                     WHERE user_id = :user_id
                     LIMIT 1'
                );

                $existingAssignment->execute([
                    'user_id' => (int) $presidentId,
                ]);

                $existingPosition = $existingAssignment->fetch();

                if (
                    $existingPosition &&
                    $existingPosition['leadership_position'] !== 'president'
                ) {

                    $errors[] =
                        'This account already holds another leadership position.';

                } else {

                    try {

                        /*
                        |--------------------------------------------------------------------------
                        | Insert the first president or replace the existing president.
                        |--------------------------------------------------------------------------
                        */

                        $pdo->beginTransaction();

                        $appointPresident = $pdo->prepare(
                            "INSERT INTO foxify_leadership
                                (
                                    leadership_position,
                                    user_id,
                                    assigned_by,
                                    assigned_at
                                )
                             VALUES
                                ('president', :user_id, :assigned_by, CURRENT_TIMESTAMP)
                             ON DUPLICATE KEY UPDATE
                                user_id = VALUES(user_id),
                                assigned_by = VALUES(assigned_by),
                                assigned_at = CURRENT_TIMESTAMP"
                        );

                        $appointPresident->execute([
                            'user_id' => (int) $presidentId,
                            'assigned_by' => (int) $user['id'],
                        ]);

                        $pdo->commit();

                        $_SESSION['flash_success'] =
                            'The president assignment has been saved.';

                        foxify_redirect('index.php');

                    } catch (PDOException $exception) {

                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }

                        error_log(
                            'Foxify president assignment failed: ' .
                            $exception->getMessage()
                        );

                        $errors[] =
                            'The assignment could not be saved. Please try again.';
                    }
                }
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| CURRENT PRESIDENT
|--------------------------------------------------------------------------
*/

$presidentStatement = $pdo->query(
    "SELECT
        u.id,
        u.full_name,
        u.email,
        u.student_id,
        u.role
     FROM foxify_leadership AS l
     INNER JOIN users AS u ON u.id = l.user_id
     WHERE l.leadership_position = 'president'
     LIMIT 1"
);

$president = $presidentStatement->fetch();

/*
|--------------------------------------------------------------------------
| ELIGIBLE PRESIDENT CANDIDATES
|--------------------------------------------------------------------------
| Active accounts are eligible, including the current president.
| Accounts holding another leadership position are excluded.
*/

$candidateStatement = $pdo->prepare(
    "SELECT
        u.id,
        u.full_name,
        u.email,
        u.student_id,
        u.role
     FROM users AS u
     LEFT JOIN foxify_leadership AS l
        ON l.user_id = u.id
     WHERE u.status = 'active'
       AND u.id <> :developer_id
       AND (
           l.user_id IS NULL
           OR l.leadership_position = 'president'
       )
     ORDER BY u.full_name ASC"
);

$candidateStatement->execute([
    'developer_id' => (int) $user['id'],
]);

$candidates = $candidateStatement->fetchAll();

/*
|--------------------------------------------------------------------------
| SUCCESS MESSAGE
|--------------------------------------------------------------------------
*/

$flashMessage = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#111111">

    <title>FOXIFY — Developer Dashboard</title>

    <link rel="stylesheet" href="../shop/shop.css">
    <link rel="stylesheet" href="developer.css">
</head>

<body class="shop-body developer-body">

    <header class="shop-header">

        <a class="shop-brand" href="index.php">
            <span class="shop-brand-mark">F</span>
            <span>FOXIFY / DEVELOPER</span>
        </a>

        <form action="../logout.php" method="post">
            <input
                type="hidden"
                name="csrf_token"
                value="<?= foxify_e(foxify_csrf_token()) ?>"
            >

            <button class="developer-logout" type="submit">
                LOG OUT
            </button>
        </form>

    </header>

    <main class="shop-container developer-container">

        <section class="developer-heading">

            <p class="shop-eyebrow">
                FOXIFY / SYSTEM ADMINISTRATION
            </p>

            <h1>
                DEVELOPER<br>
                <span>DASHBOARD.</span>
            </h1>

            <p>
                Welcome, <?= foxify_e($user['full_name']) ?>.
                Manage the leadership assignments for FOXIFY.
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

        <!-- DEVELOPER ACCOUNT -->

        <section class="developer-panel">

            <p class="shop-eyebrow">LEVEL 01 / SYSTEM OWNER</p>

            <h2>DEVELOPER</h2>

            <div class="developer-person">

                <strong>
                    <?= foxify_e($user['full_name']) ?>
                </strong>

                <span>
                    <?= foxify_e($user['email']) ?>
                </span>

                <span class="developer-status">
                    ACTIVE DEVELOPER
                </span>

            </div>

        </section>

        <!-- PRESIDENT ASSIGNMENT -->

        <section class="developer-panel">

            <p class="shop-eyebrow">LEVEL 02 / LEADERSHIP</p>

            <h2>PRESIDENT APPOINTMENT</h2>

            <?php if ($president): ?>

                <div class="developer-person current-president">

                    <span class="developer-status">
                        CURRENT PRESIDENT
                    </span>

                    <strong>
                        <?= foxify_e($president['full_name']) ?>
                    </strong>

                    <span>
                        <?= foxify_e($president['email']) ?>
                    </span>

                    <span>
                        Account ID: <?= (int) $president['id'] ?>
                    </span>

                </div>

            <?php else: ?>

                <div class="shop-empty-state">
                    <h3>No president appointed yet.</h3>
                    <p>
                        Select an active account below to make the first appointment.
                    </p>
                </div>

            <?php endif; ?>

            <form
                class="developer-form"
                action="index.php"
                method="post"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= foxify_e(foxify_csrf_token()) ?>"
                >

                <label for="president_id">
                    SELECT PRESIDENT ACCOUNT
                </label>

                <select
                    id="president_id"
                    name="president_id"
                    required
                >

                    <option value="">Choose an account</option>

                    <?php foreach ($candidates as $candidate): ?>

                        <option value="<?= (int) $candidate['id'] ?>">

                            <?= foxify_e($candidate['full_name']) ?>
                            — <?= foxify_e($candidate['email']) ?>
                            (<?= foxify_e($candidate['role']) ?>)

                        </option>

                    <?php endforeach; ?>

                </select>

                <?php if (empty($candidates)): ?>

                    <p class="developer-note">
                        There are no eligible accounts available for appointment.
                    </p>

                <?php else: ?>

                    <button
                        class="shop-primary-button"
                        type="submit"
                    >
                        APPOINT / REPLACE PRESIDENT
                        <span aria-hidden="true">→</span>
                    </button>

                <?php endif; ?>

            </form>

            <p class="developer-note">
                The selected account must be active.
                Replacing the president changes the single current assignment.
            </p>

        </section>

        <a
            class="shop-secondary-button"
            href="../admin/index.php"
        >
            OPEN ADMIN DASHBOARD
        </a>

    </main>

    <footer class="shop-footer">
        <span>© 2026 FOXIFY</span>
        <span>DEVELOPER CONTROL</span>
        <span>SECURE LEADERSHIP MANAGEMENT</span>
    </footer>

</body>
</html>