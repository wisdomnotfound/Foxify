<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| FOXIFY - SHOP ACCESS PROTECTION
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
| REDIRECT ADMINS TO THEIR DASHBOARD
|--------------------------------------------------------------------------
*/

if ($user['role'] === 'admin') {
    foxify_redirect('../admin/index.php');
}

/*
|--------------------------------------------------------------------------
| ORGANIZATION CONFIGURATION
|--------------------------------------------------------------------------
*/

$organizations = [
    'CSS' => [
        'name' => 'Computer Science Society',
        'color' => '#39d353',
    ],
    'FITS' => [
        'name' => 'Future Information Technologist Society',
        'color' => '#3b82f6',
    ],
    'AIMS' => [
        'name' => 'Analyst and Information Managers Society',
        'color' => '#14b8a6',
    ],
];

/*
|--------------------------------------------------------------------------
| REQUIRE A SAVED ORGANIZATION
|--------------------------------------------------------------------------
*/

$preferredOrg = $user['preferred_org'];

if (
    !is_string($preferredOrg) ||
    !isset($organizations[$preferredOrg])
) {
    foxify_redirect('select-organization.php');
}

$organization = $organizations[$preferredOrg];

$_SESSION['preferred_org'] = $preferredOrg;

/*
 * --------------------------------------------------------------------------
 * | LOAD ORGANIZATION PRODUCTS
 * --------------------------------------------------------------------------
 */

$productStatement = $pdo->prepare(
    "SELECT id, product_name, description, price, category, organization,
            image, stock_quantity, status
     FROM foxify_products
     WHERE organization = :organization
       AND status = 'available'
       AND stock_quantity > 0
     ORDER BY created_at DESC, id DESC"
);

$productStatement->execute([
    'organization' => $preferredOrg,
]);

$organizationProducts = $productStatement->fetchAll();

/*
|--------------------------------------------------------------------------
| VALIDATE SHOP SECTION
|--------------------------------------------------------------------------
*/

$section = $_GET['section'] ?? 'store';

$allowedSections = [
    'store',
    'cart',
    'orders',
    'profile',
    'settings',
];

if (
    !is_string($section) ||
    !in_array($section, $allowedSections, true)
) {
    $section = 'store';
}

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

    <title>FOXIFY — <?= foxify_e($organization['name']) ?></title>

    <link rel="stylesheet" href="shop.css?v=2">
</head>

<body class="shop-body">

    <header class="shop-header">

        <a class="shop-brand" href="index.php" aria-label="Foxify store home">
            <span class="shop-brand-mark">F</span>
            <span>FOXIFY</span>
        </a>


        <nav class="shop-navigation" aria-label="Account navigation">

            <a
                href="index.php?section=cart"
                class="<?= $section === 'cart' ? 'is-active' : '' ?>"
                <?= $section === 'cart' ? 'aria-current="page"' : '' ?>
            >
                <span class="nav-icon" aria-hidden="true">□</span>
                My Cart
            </a>

            <a
                href="index.php?section=orders"
                class="<?= $section === 'orders' ? 'is-active' : '' ?>"
                <?= $section === 'orders' ? 'aria-current="page"' : '' ?>
            >
                <span class="nav-icon" aria-hidden="true">↗</span>
                Orders
            </a>

            <a
                href="index.php?section=profile"
                class="<?= $section === 'profile' ? 'is-active' : '' ?>"
                <?= $section === 'profile' ? 'aria-current="page"' : '' ?>
            >
                <span class="nav-icon" aria-hidden="true">◯</span>
                Profile
            </a>

            <a
                href="index.php?section=settings"
                class="<?= $section === 'settings' ? 'is-active' : '' ?>"
                <?= $section === 'settings' ? 'aria-current="page"' : '' ?>
            >
                <span class="nav-icon" aria-hidden="true">⚙</span>
                Settings
            </a>

                </nav>

        <!-- LOGOUT FORM -->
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


    <main class="shop-container">

        <?php if ($flashMessage !== ''): ?>

            <div class="shop-success" role="status">
                <?= foxify_e($flashMessage) ?>
            </div>

        <?php endif; ?>


        <?php if ($section === 'store'): ?>

            <!-- STORE HOME -->

            <section
                class="store-hero"
                style="--org-color: <?= foxify_e($organization['color']) ?>;"
            >

                <div class="store-hero-content">

                    <p class="shop-eyebrow">
                        FOXIFY / YOUR MERCHANDISE STORE
                    </p>

                    <h1>
                        YOUR COMMUNITY.<br>
                        YOUR <span>IDENTITY.</span>
                    </h1>

                    <p class="store-welcome">
                        Welcome, <?= foxify_e($user['full_name']) ?>.
                        This is your <?= foxify_e($preferredOrg) ?> store.
                    </p>

                    <div class="current-organization">

                        <span class="organization-dot"></span>

                        <span>
                            <?= foxify_e($organization['name']) ?>
                        </span>

                    </div>

                </div>

                <div class="store-hero-mark" aria-hidden="true">
                    <?= foxify_e($preferredOrg) ?>
                </div>

            </section>


            <!-- SELECTED ORGANIZATION MERCHANDISE -->

            <section class="shop-section">

                <div class="shop-section-heading">

                    <div>
                        <p class="shop-eyebrow">
                            01 / YOUR ORGANIZATION
                        </p>

                        <h2>
                            <?= foxify_e($preferredOrg) ?>
                            <span>MERCHANDISE.</span>
                        </h2>
                    </div>

                    <span
                        class="category-tag"
                        style="--org-color: <?= foxify_e($organization['color']) ?>;"
                    >
                        <?= foxify_e($preferredOrg) ?> STORE
                    </span>

                </div>


                <?php if ($organizationProducts !== []): ?>

                    <div class="organization-product-grid">

                        <?php foreach ($organizationProducts as $product): ?>

                            <article class="organization-product-card">

                                <div class="organization-product-image">
                                    <?php if (!empty($product['image'])): ?>
                                        <img
                                            src="../images/products/<?= foxify_e($product['image']) ?>"
                                            alt="<?= foxify_e($product['product_name']) ?>"
                                            loading="lazy"
                                        >
                                    <?php else: ?>
                                        <div class="organization-product-no-image">
                                            <?= foxify_e($preferredOrg) ?>
                                        </div>
                                    <?php endif; ?>
                                </div>

                                <div class="organization-product-info">

                                    <div class="organization-product-topline">
                                        <span><?= foxify_e($product['organization']) ?> / <?= foxify_e($product['category']) ?></span>
                                        <span><?= (int) $product['stock_quantity'] ?> IN STOCK</span>
                                    </div>

                                    <h3><?= foxify_e($product['product_name']) ?></h3>

                                    <?php if (!empty($product['description'])): ?>
                                        <p><?= foxify_e($product['description']) ?></p>
                                    <?php endif; ?>

                                    <div class="organization-product-bottom">
                                        <strong>₱<?= number_format((float) $product['price'], 2) ?></strong>
                                        <span>AVAILABLE</span>
                                    </div>

                                </div>

                            </article>

                        <?php endforeach; ?>

                    </div>

                <?php else: ?>

                    <div class="shop-empty-state">

                        <span class="empty-state-index">CATALOG / 01</span>

                        <h3>
                            No <?= foxify_e($preferredOrg) ?> merchandise yet.
                        </h3>

                        <p>
                            Products assigned to <?= foxify_e($organization['name']) ?>
                            will appear here automatically when they are available
                            and have stock.
                        </p>

                    </div>

                <?php endif; ?>

            </section>


            <!-- SHARED CITE MERCHANDISE -->

            <section class="shop-section cite-section">

                <div class="shop-section-heading">

                    <div>
                        <p class="shop-eyebrow">
                            02 / AVAILABLE TO EVERY ACCOUNT
                        </p>

                        <h2>
                            CITE <span>ESSENTIALS.</span>
                        </h2>
                    </div>

                    <span class="category-tag cite-tag">
                        ALL CITE
                    </span>

                </div>


                <p class="section-description">
                    CITE merchandise is included automatically,
                    regardless of which organization you select.
                </p>


                <div class="cite-product-grid">

                    <article class="cite-product-card">

                        <div class="cite-product-image">
                            <img
                                src="../images/cite-intrams.png"
                                alt="CITE intramural merchandise"
                                loading="lazy"
                            >
                        </div>

                        <div class="cite-product-info">
                            <p class="product-code">CITE / 001</p>
                            <h3>CITE INTRAMS</h3>
                            <p>Official CITE intramural merchandise.</p>
                            <span class="product-status">
                                CATALOG SETUP NEXT
                            </span>
                        </div>

                    </article>


                    <article class="cite-product-card">

                        <div class="cite-product-image">
                            <img
                                src="../images/cite-lanyard.png"
                                alt="CITE lanyard"
                                loading="lazy"
                            >
                        </div>

                        <div class="cite-product-info">
                            <p class="product-code">CITE / 002</p>
                            <h3>CITE LANYARD</h3>
                            <p>Official CITE lanyard.</p>
                            <span class="product-status">
                                CATALOG SETUP NEXT
                            </span>
                        </div>

                    </article>


                    <article class="cite-product-card">

                        <div class="cite-product-image">
                            <img
                                src="../images/cite-uniform.png"
                                alt="CITE uniform"
                                loading="lazy"
                            >
                        </div>

                        <div class="cite-product-info">
                            <p class="product-code">CITE / 003</p>
                            <h3>CITE UNIFORM</h3>
                            <p>Official CITE student uniform.</p>
                            <span class="product-status">
                                CATALOG SETUP NEXT
                            </span>
                        </div>

                    </article>

                </div>

                <p class="catalog-disclaimer">
                    These are merchandise previews. Prices, availability,
                    cart actions, and ordering are not connected yet.
                </p>

            </section>


        <?php elseif ($section === 'cart'): ?>

            <section class="account-section">

                <p class="shop-eyebrow">FOXIFY / YOUR ITEMS</p>

                <h1>MY CART<span>.</span></h1>

                <div class="shop-empty-state">

                    <span class="empty-state-index">CART / 001</span>

                    <h3>Your cart module is next.</h3>

                    <p>
                        Cart storage, quantity updates, size selections,
                        stock validation, and totals will be implemented
                        when we connect the product catalog.
                    </p>

                </div>

                <a class="shop-secondary-button" href="index.php">
                    CONTINUE BROWSING
                    <span aria-hidden="true">→</span>
                </a>

            </section>


        <?php elseif ($section === 'orders'): ?>

            <section class="account-section">

                <p class="shop-eyebrow">FOXIFY / PURCHASE HISTORY</p>

                <h1>MY ORDERS<span>.</span></h1>

                <div class="shop-empty-state">

                    <span class="empty-state-index">ORDERS / 001</span>

                    <h3>Your order history will appear here.</h3>

                    <p>
                        Order records and status tracking will be connected
                        after checkout and order processing are implemented.
                    </p>

                </div>

                <a class="shop-secondary-button" href="index.php">
                    CONTINUE BROWSING
                    <span aria-hidden="true">→</span>
                </a>

            </section>


        <?php elseif ($section === 'profile'): ?>

            <section class="account-section">

                <p class="shop-eyebrow">FOXIFY / PERSONAL INFORMATION</p>

                <h1>MY PROFILE<span>.</span></h1>

                <div class="profile-panel">

                    <div class="profile-row">
                        <span>FULL NAME</span>
                        <strong><?= foxify_e($user['full_name']) ?></strong>
                    </div>

                    <div class="profile-row">
                        <span>EMAIL ADDRESS</span>
                        <strong><?= foxify_e($user['email']) ?></strong>
                    </div>

                    <div class="profile-row">
                        <span>ACCOUNT TYPE</span>
                        <strong><?= foxify_e(ucfirst($user['role'])) ?></strong>
                    </div>

                    <div class="profile-row">
                        <span>ORGANIZATION</span>
                        <strong>
                            <?= foxify_e($preferredOrg) ?>
                            — <?= foxify_e($organization['name']) ?>
                        </strong>
                    </div>

                </div>

                <p class="section-description">
                    Profile editing will be implemented as part of
                    account management.
                </p>

            </section>


        <?php elseif ($section === 'settings'): ?>

            <section class="account-section">

                <p class="shop-eyebrow">FOXIFY / ACCOUNT PREFERENCES</p>

                <h1>SETTINGS<span>.</span></h1>

                <div class="settings-panel">

                    <p class="settings-label">SAVED ORGANIZATION</p>

                    <h2>
                        <?= foxify_e($preferredOrg) ?>
                    </h2>

                    <p>
                        <?= foxify_e($organization['name']) ?>
                    </p>

                    <a
                        class="shop-primary-button"
                        href="select-organization.php?change=1"
                    >
                        CHANGE ORGANIZATION
                        <span aria-hidden="true">→</span>
                    </a>

                </div>

                <p class="section-description">
                    Your selection is stored in your account and will
                    be remembered the next time you sign in.
                </p>

            </section>

        <?php endif; ?>

    </main>


    <footer class="shop-footer">
        <span>© 2026 FOXIFY</span>
        <span>CITE MERCHANDISE STORE</span>
        <span>BUILT FOR YOUR IDENTITY.</span>
    </footer>

</body>
</html>