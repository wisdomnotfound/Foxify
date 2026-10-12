<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/bootstrap.php';

if (
    empty($_SESSION['user_id']) ||
    !is_numeric($_SESSION['user_id'])
) {
    foxify_redirect('../login/login.php');
}

$statement = $pdo->prepare(
    'SELECT id, role, status
     FROM users
     WHERE id = :id
     LIMIT 1'
);

$statement->execute([
    'id' => (int) $_SESSION['user_id'],
]);

$user = $statement->fetch();

if (!$user || $user['status'] !== 'active') {
    $_SESSION = [];
    session_destroy();

    foxify_redirect('../login/login.php');
}

if ($user['role'] !== 'admin') {
    foxify_redirect('../shop/index.php');
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>FOXIFY — Admin</title>
    <link rel="stylesheet" href="../shop/shop.css">
</head>
<body class="shop-body">

    <header class="shop-header">
        <a class="shop-brand" href="../index.html">
            <span class="shop-brand-mark">F</span>
            <span>FOXIFY / ADMIN</span>
        </a>
    </header>

    <main class="shop-container">
        <section class="account-section">
            <p class="shop-eyebrow">FOXIFY / ADMINISTRATION</p>

            <h1>ADMIN DASHBOARD<span>.</span></h1>

            <div class="shop-empty-state">
                <span class="empty-state-index">ADMIN / 001</span>

                <h3>Administrator access verified.</h3>

                <p>
                    The administrator area is protected by server-side
                    authentication. Product management, inventory, order
                    processing, and reports will be built in the next stage.
                </p>
            </div>

            <a class="shop-secondary-button" href="../index.html">
                BACK TO FOXIFY
            </a>
        </section>
    </main>

</body>
</html>