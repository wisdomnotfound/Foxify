<?php

/*
|--------------------------------------------------------------------------
| FOXIFY - ADMIN ACCESS PROTECTION
|--------------------------------------------------------------------------
*/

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
| REQUIRE ADMIN ROLE
|--------------------------------------------------------------------------
*/

foxify_require_role(
    $user,
    'admin',
    '../shop/index.php'
);

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#111111">

    <title>FOXIFY — Admin</title>

    <link rel="stylesheet" href="../shop/shop.css">
</head>

<body class="shop-body">

    <!-- ADMIN HEADER -->
    <header class="shop-header">

        <a class="shop-brand" href="../index.html">
            <span class="shop-brand-mark">F</span>
            <span>FOXIFY / ADMIN</span>
        </a>

        <!-- ADMIN LOGOUT -->
        <form
            class="logout-form"
            action="../logout.php"
            method="post"
        >
            <input
                type="hidden"
                name="csrf_token"
                value="<?= foxify_e(foxify_csrf_token()) ?>"
            >

            <button
                type="submit"
                class="logout-button"
            >
                LOG OUT
            </button>
        </form>

    </header>

    <!-- ADMIN DASHBOARD -->
    <main class="shop-container">

        <section class="account-section">

            <p class="shop-eyebrow">
                FOXIFY / ADMINISTRATION
            </p>

            <h1>ADMIN DASHBOARD<span>.</span></h1>

            <div class="shop-empty-state">

                <span class="empty-state-index">ADMIN / 001</span>

                <h3>Administrator access verified.</h3>

                <p>
                    Welcome to the FOXIFY administration area.
                    Product management, inventory tracking, order
                    processing, and reports will be developed next.
                </p>

            </div>

            <a
                class="shop-secondary-button"
                href="../index.html"
            >
                BACK TO FOXIFY
            </a>

        </section>

    </main>

</body>
</html>