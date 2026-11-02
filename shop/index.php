
<?php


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
|--------------------------------------------------------------------------
| LOAD ORGANIZATION PRODUCTS
|--------------------------------------------------------------------------
|
| Inventory rules:
|
| 1. Products with variants use variant stock.
| 2. Products without variants use product stock.
| 3. Products only appear when they have available stock.
|
|--------------------------------------------------------------------------
*/

$productStatement = $pdo->prepare(
    "SELECT
        p.id,
        p.product_name,
        p.description,
        p.price,
        p.category,
        p.organization,
        p.image,
        p.stock_quantity,
        p.status,

        CASE
            WHEN variant_totals.product_id IS NOT NULL
                THEN variant_totals.total_stock
            ELSE p.stock_quantity
        END AS display_stock,

        CASE
            WHEN variant_totals.product_id IS NOT NULL
                THEN 1
            ELSE 0
        END AS has_variants

     FROM foxify_products p

     LEFT JOIN (
        SELECT
            product_id,
            SUM(stock_quantity) AS total_stock
        FROM foxify_product_variants
        GROUP BY product_id
     ) AS variant_totals
        ON variant_totals.product_id = p.id

     WHERE p.organization = :organization
       AND p.status = 'available'

       AND (
            (
                variant_totals.product_id IS NOT NULL
                AND variant_totals.total_stock > 0
            )
            OR
            (
                variant_totals.product_id IS NULL
                AND p.stock_quantity > 0
            )
       )

     ORDER BY p.created_at DESC, p.id DESC"
);

$productStatement->execute([
    'organization' => $preferredOrg,
]);

$organizationProducts = $productStatement->fetchAll();
/*
|--------------------------------------------------------------------------
| LOAD SHARED CITE PRODUCTS
|--------------------------------------------------------------------------
|
| CITE merchandise is available to every student regardless of their
| selected organization.
|
| Inventory rules are the same as organization merchandise:
|
| 1. Products with variants use variant stock.
| 2. Products without variants use product stock.
| 3. Products only appear when they have available stock.
|
|--------------------------------------------------------------------------
*/

$citeProductStatement = $pdo->prepare(
    "SELECT
        p.id,
        p.product_name,
        p.description,
        p.price,
        p.category,
        p.organization,
        p.image,
        p.stock_quantity,
        p.status,

        CASE
            WHEN variant_totals.product_id IS NOT NULL
                THEN variant_totals.total_stock
            ELSE p.stock_quantity
        END AS display_stock,

        CASE
            WHEN variant_totals.product_id IS NOT NULL
                THEN 1
            ELSE 0
        END AS has_variants

     FROM foxify_products p

     LEFT JOIN (
        SELECT
            product_id,
            SUM(stock_quantity) AS total_stock
        FROM foxify_product_variants
        GROUP BY product_id
     ) AS variant_totals
        ON variant_totals.product_id = p.id

     WHERE p.organization = 'CITE'
       AND p.status = 'available'

       AND (
            (
                variant_totals.product_id IS NOT NULL
                AND variant_totals.total_stock > 0
            )
            OR
            (
                variant_totals.product_id IS NULL
                AND p.stock_quantity > 0
            )
       )

     ORDER BY p.created_at DESC, p.id DESC"
);

$citeProductStatement->execute();

$citeProducts = $citeProductStatement->fetchAll();

/*
|--------------------------------------------------------------------------
| LOAD PRODUCT VARIANTS
|--------------------------------------------------------------------------
|
| Variants are loaded separately so each uniform can display:
|
| S / M / L / XL / XXL
|
| with its actual stock quantity.
|
|--------------------------------------------------------------------------
*/

$productVariants = [];

if ($organizationProducts !== [] || $citeProducts !== []) {

  $productIds = array_map(
    static fn(array $product): int => (int) $product['id'],
    array_merge(
        $organizationProducts,
        $citeProducts
    )
);
    $placeholders = implode(
        ',',
        array_fill(0, count($productIds), '?')
    );

    $variantStatement = $pdo->prepare(
        "SELECT
            id,
            product_id,
            size,
            stock_quantity
         FROM foxify_product_variants
         WHERE product_id IN ($placeholders)
         ORDER BY
            product_id ASC,
            FIELD(size, 'S', 'M', 'L', 'XL', 'XXL')"
    );

    $variantStatement->execute($productIds);

    foreach ($variantStatement->fetchAll() as $variant) {

        $productId = (int) $variant['product_id'];

        if (!isset($productVariants[$productId])) {
            $productVariants[$productId] = [];
        }

        $productVariants[$productId][] = $variant;
    }
}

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
| LOAD STUDENT ORDERS
|--------------------------------------------------------------------------
*/

$studentOrders = [];

if ($section === 'orders') {

    $orderStatement = $pdo->prepare(
        "SELECT
            o.id,
            o.order_number,
            o.total_amount,
            o.payment_method,
            o.payment_status,
            o.order_status,
            o.created_at,
            o.ready_at,
            o.collected_at,
            o.cancelled_at,
            COUNT(oi.id) AS item_count

         FROM foxify_orders o

         LEFT JOIN foxify_order_items oi
            ON oi.order_id = o.id

         WHERE o.user_id = :user_id

         GROUP BY
            o.id,
            o.order_number,
            o.total_amount,
            o.payment_method,
            o.payment_status,
            o.order_status,
            o.created_at,
            o.ready_at,
            o.collected_at,
            o.cancelled_at

         ORDER BY o.created_at DESC, o.id DESC"
    );

    $orderStatement->execute([
        'user_id' => (int) $user['id'],
    ]);

    $studentOrders = $orderStatement->fetchAll();
}

/*
|--------------------------------------------------------------------------
| CART DATA
|--------------------------------------------------------------------------
*/

// Get the current user's cart.
$cartStatement = $pdo->prepare(
    'SELECT id
     FROM foxify_carts
     WHERE user_id = :user_id
     LIMIT 1'
);

$cartStatement->execute([
    'user_id' => (int) $user['id'],
]);

$cartId = $cartStatement->fetchColumn();

$cartId = $cartId !== false ? (int) $cartId : null;

// Load cart items.
$cartItems = [];

if ($cartId !== null) {
    $cartStatement = $pdo->prepare(
        'SELECT
            ci.id AS cart_item_id,
            ci.product_id,
            ci.variant_id,
            ci.quantity,
            ci.unit_price,
            p.product_name,
            p.category,
            p.image,
            pv.size

         FROM foxify_cart_items ci

         INNER JOIN foxify_products p
            ON p.id = ci.product_id

         LEFT JOIN foxify_product_variants pv
            ON pv.id = ci.variant_id

         WHERE ci.cart_id = :cart_id

         ORDER BY ci.created_at DESC'
    );

    $cartStatement->execute([
        'cart_id' => $cartId,
    ]);

    $cartItems = $cartStatement->fetchAll();
}

$cartCount = array_sum(
    array_map(
        static fn(array $item): int => (int) $item['quantity'],
        $cartItems
    )
);

$cartSubtotal = 0;

foreach ($cartItems as $item) {
    $cartSubtotal +=
        (float) $item['unit_price'] *
        (int) $item['quantity'];
}

/*
|--------------------------------------------------------------------------
| SHOP FLASH MESSAGE
|--------------------------------------------------------------------------
*/

$shopFlash = $_SESSION['shop_flash'] ?? null;
unset($_SESSION['shop_flash']);

$flashMessage = '';
$flashType = 'success';

if (is_array($shopFlash)) {
    $flashMessage = (string) ($shopFlash['message'] ?? '');
    $flashType = (string) ($shopFlash['type'] ?? 'success');
}
?>

<!DOCTYPE html>
<html lang="en">
<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <meta
        name="theme-color"
        content="#111111"
    >

    <title>
        FOXIFY — <?= foxify_e($organization['name']) ?>
    </title>

    <link
        rel="stylesheet"
        href="shop.css?v=3"
    >

</head>

<body class="shop-body">

<header class="shop-header">

    <a
        class="shop-brand"
        href="index.php"
        aria-label="Foxify store home"
    >
        <span class="shop-brand-mark">F</span>
        <span>FOXIFY</span>
    </a>

    <nav
        class="shop-navigation"
        aria-label="Account navigation"
    >

        <a
    href="index.php?section=cart"
    class="<?= $section === 'cart' ? 'is-active' : '' ?>"
    <?= $section === 'cart'
        ? 'aria-current="page"'
        : '' ?>
>
    <span class="nav-icon" aria-hidden="true">□</span>

    My Cart

    <span class="cart-count">
        <?= (int) $cartCount ?>
    </span>
</a>

        <a
            href="index.php?section=orders"
            class="<?= $section === 'orders' ? 'is-active' : '' ?>"
            <?= $section === 'orders'
                ? 'aria-current="page"'
                : '' ?>
        >
            <span
                class="nav-icon"
                aria-hidden="true"
            >
                ↗
            </span>

            Orders
        </a>

        <a
            href="index.php?section=profile"
            class="<?= $section === 'profile' ? 'is-active' : '' ?>"
            <?= $section === 'profile'
                ? 'aria-current="page"'
                : '' ?>
        >
            <span
                class="nav-icon"
                aria-hidden="true"
            >
                ◯
            </span>

            Profile
        </a>

        <a
            href="index.php?section=settings"
            class="<?= $section === 'settings' ? 'is-active' : '' ?>"
            <?= $section === 'settings'
                ? 'aria-current="page"'
                : '' ?>
        >
            <span
                class="nav-icon"
                aria-hidden="true"
            >
                ⚙
            </span>

            Settings
        </a>

    </nav>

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

        <div
            class="shop-success"
            role="status"
        >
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
                    Welcome,
                    <?= foxify_e($user['full_name']) ?>.
                    This is your
                    <?= foxify_e($preferredOrg) ?> store.
                </p>

                <div class="current-organization">

                    <span class="organization-dot"></span>

                    <span>
                        <?= foxify_e($organization['name']) ?>
                    </span>

                </div>

            </div>

            <div
                class="store-hero-mark"
                aria-hidden="true"
            >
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

                        <?php
                        $productId = (int) $product['id'];

                        $hasVariants = (bool) $product['has_variants'];

                        $variants = $productVariants[$productId] ?? [];

                        $isUniform = in_array(
    strtolower(trim((string) $product['category'])),
    ['uniform', 'intrams'],
    true
);
                        ?>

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

                                    <span>
                                        <?= foxify_e($product['organization']) ?>
                                        /
                                        <?= foxify_e($product['category']) ?>
                                    </span>

                                    <span>
                                        <?= (int) $product['display_stock'] ?>
                                        IN STOCK
                                    </span>

                                </div>


                                <h3>
                                    <?= foxify_e($product['product_name']) ?>
                                </h3>


                                <?php if (!empty($product['description'])): ?>

                                    <p>
                                        <?= foxify_e($product['description']) ?>
                                    </p>

                                <?php endif; ?>


                                <?php if ($isUniform && $hasVariants && $variants !== []): ?>

                                    <div class="product-size-section">

                                        <div class="product-size-heading">

                                            <span>
                                                SIZE AVAILABILITY
                                            </span>

                                            <span>
                                                <?= count($variants) ?> SIZES
                                            </span>

                                        </div>


                                        <div class="product-size-grid">

                                            <?php foreach ($variants as $variant): ?>

                                                <?php
                                                $variantStock =
                                                    (int) $variant['stock_quantity'];

                                                $variantSize =
                                                    (string) $variant['size'];

                                                $isInStock =
                                                    $variantStock > 0;
                                                ?>

                                                <div
                                                    class="product-size-item <?= $isInStock
                                                        ? 'is-in-stock'
                                                        : 'is-out-of-stock' ?>"
                                                >

                                                    <strong>
                                                        <?= foxify_e($variantSize) ?>
                                                    </strong>

                                                    <span>
                                                        <?php if ($isInStock): ?>

                                                            <?= $variantStock ?>
                                                            available

                                                        <?php else: ?>

                                                            OUT OF STOCK

                                                        <?php endif; ?>
                                                    </span>

                                                </div>

                                            <?php endforeach; ?>

                                        </div>

                                    </div>

                                <?php endif; ?>


                                <div class="organization-product-bottom">

    <strong>
        ₱<?= number_format(
            (float) $product['price'],
            2
        ) ?>
    </strong>

    <span>
        AVAILABLE
    </span>

</div>

<form
    class="add-to-cart-form"
    action="cart-actions.php"
    method="post"
>

    <input
        type="hidden"
        name="csrf_token"
        value="<?= foxify_e(foxify_csrf_token()) ?>"
    >

    <input
        type="hidden"
        name="action"
        value="add"
    >

    <input
        type="hidden"
        name="product_id"
        value="<?= $productId ?>"
    >

    <?php if ($isUniform && $hasVariants): ?>

        <?php
        $availableVariants = array_filter(
            $variants,
            static fn(array $variant): bool =>
                (int) $variant['stock_quantity'] > 0
        );
        ?>

        <label for="size-<?= $productId ?>">
            SELECT SIZE
        </label>

        <select
            id="size-<?= $productId ?>"
            name="variant_id"
            required
        >

            <option value="">
                Choose your size
            </option>

            <?php foreach ($availableVariants as $variant): ?>

                <option value="<?= (int) $variant['id'] ?>">
                    <?= foxify_e($variant['size']) ?>
                    — <?= (int) $variant['stock_quantity'] ?> available
                </option>

            <?php endforeach; ?>

        </select>

    <?php endif; ?>

    <label for="quantity-<?= $productId ?>">
        QUANTITY
    </label>

    <input
        id="quantity-<?= $productId ?>"
        type="number"
        name="quantity"
        value="1"
        min="1"
        max="<?= (int) $product['display_stock'] ?>"
        required
    >

    <button type="submit">
        ADD TO CART
        <span aria-hidden="true">+</span>
    </button>

</form>

                            </div>

                        </article>

                    <?php endforeach; ?>

                </div>

            <?php else: ?>

                <div class="shop-empty-state">

                    <span class="empty-state-index">
                        CATALOG / 01
                    </span>

                    <h3>
                        No
                        <?= foxify_e($preferredOrg) ?>
                        merchandise yet.
                    </h3>

                    <p>
                        Products assigned to
                        <?= foxify_e($organization['name']) ?>
                        will appear here automatically when they are
                        available and have stock.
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


    <?php if ($citeProducts !== []): ?>

        <div class="organization-product-grid">

            <?php foreach ($citeProducts as $product): ?>

                <?php
                $productId = (int) $product['id'];

                $hasVariants = (bool) $product['has_variants'];

                $variants = $productVariants[$productId] ?? [];

               $isUniform = in_array(
    strtolower(trim((string) $product['category'])),
    ['uniform', 'intrams'],
    true
);
                ?>

                <article class="organization-product-card cite-product-card">

                    <div class="organization-product-image cite-product-image">

                        <?php if (!empty($product['image'])): ?>

                           <img
    src="../images/products/<?= foxify_e($product['image']) ?>"
    alt="<?= foxify_e($product['product_name']) ?>"
    loading="lazy"
>

                        <?php else: ?>

                            <div class="organization-product-no-image">
                                CITE
                            </div>

                        <?php endif; ?>

                    </div>


                    <div class="organization-product-info cite-product-info">

                        <div class="organization-product-topline">

                            <span>
                                CITE
                                /
                                <?= foxify_e($product['category']) ?>
                            </span>

                            <span>
                                <?= (int) $product['display_stock'] ?>
                                IN STOCK
                            </span>

                        </div>


                        <h3>
                            <?= foxify_e($product['product_name']) ?>
                        </h3>


                        <?php if (!empty($product['description'])): ?>

                            <p>
                                <?= foxify_e($product['description']) ?>
                            </p>

                        <?php endif; ?>


                        <?php if ($isUniform && $hasVariants && $variants !== []): ?>

                            <div class="product-size-section">

                                <div class="product-size-heading">

                                    <span>
                                        SIZE AVAILABILITY
                                    </span>

                                    <span>
                                        <?= count($variants) ?> SIZES
                                    </span>

                                </div>


                                <div class="product-size-grid">

                                    <?php foreach ($variants as $variant): ?>

                                        <?php
                                        $variantStock =
                                            (int) $variant['stock_quantity'];

                                        $variantSize =
                                            (string) $variant['size'];

                                        $isInStock =
                                            $variantStock > 0;
                                        ?>

                                        <div
                                            class="product-size-item <?= $isInStock
                                                ? 'is-in-stock'
                                                : 'is-out-of-stock' ?>"
                                        >

                                            <strong>
                                                <?= foxify_e($variantSize) ?>
                                            </strong>

                                            <span>

                                                <?php if ($isInStock): ?>

                                                    <?= $variantStock ?>
                                                    available

                                                <?php else: ?>

                                                    OUT OF STOCK

                                                <?php endif; ?>

                                            </span>

                                        </div>

                                    <?php endforeach; ?>

                                </div>

                            </div>

                        <?php endif; ?>


                        <div class="organization-product-bottom">

                            <strong>
                                ₱<?= number_format(
                                    (float) $product['price'],
                                    2
                                ) ?>
                            </strong>

                            <span>
                                AVAILABLE
                            </span>

                        </div>


                        <form
                            class="add-to-cart-form"
                            action="cart-actions.php"
                            method="post"
                        >

                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?= foxify_e(foxify_csrf_token()) ?>"
                            >

                            <input
                                type="hidden"
                                name="action"
                                value="add"
                            >

                            <input
                                type="hidden"
                                name="product_id"
                                value="<?= $productId ?>"
                            >


                            <?php if ($isUniform && $hasVariants): ?>

                                <?php
                                $availableVariants = array_filter(
                                    $variants,
                                    static fn(array $variant): bool =>
                                        (int) $variant['stock_quantity'] > 0
                                );
                                ?>

                                <label for="cite-size-<?= $productId ?>">
                                    SELECT SIZE
                                </label>

                                <select
                                    id="cite-size-<?= $productId ?>"
                                    name="variant_id"
                                    required
                                >

                                    <option value="">
                                        Choose your size
                                    </option>

                                    <?php foreach ($availableVariants as $variant): ?>

                                        <option
                                            value="<?= (int) $variant['id'] ?>"
                                        >
                                            <?= foxify_e($variant['size']) ?>
                                            —
                                            <?= (int) $variant['stock_quantity'] ?>
                                            available
                                        </option>

                                    <?php endforeach; ?>

                                </select>

                            <?php endif; ?>


                            <label for="cite-quantity-<?= $productId ?>">
                                QUANTITY
                            </label>

                            <input
                                id="cite-quantity-<?= $productId ?>"
                                type="number"
                                name="quantity"
                                value="1"
                                min="1"
                                max="<?= (int) $product['display_stock'] ?>"
                                required
                            >


                            <button type="submit">
                                ADD TO CART
                                <span aria-hidden="true">+</span>
                            </button>

                        </form>

                    </div>

                </article>

            <?php endforeach; ?>

        </div>

    <?php else: ?>

        <div class="shop-empty-state">

            <span class="empty-state-index">
                CATALOG / 02
            </span>

            <h3>
                No CITE merchandise yet.
            </h3>

            <p>
                CITE merchandise will appear here automatically
                when an authorized Order Manager adds products
                and makes them available with stock.
            </p>

        </div>

    <?php endif; ?>

</section>
    
<?php elseif ($section === 'cart'): ?>

    <!-- SHOPPING CART -->

    <section class="account-section cart-page">

        <p class="shop-eyebrow">
            FOXIFY / YOUR ITEMS
        </p>

        <h1>
            MY CART<span>.</span>
        </h1>

        <p class="section-description">
            Review your selected merchandise before proceeding.
        </p>

        <?php if ($cartItems !== []): ?>

            <div class="cart-layout">

                <div class="cart-items-list">

                    <?php foreach ($cartItems as $item): ?>

                        <?php
                        $itemTotal =
                            (float) $item['unit_price'] *
                            (int) $item['quantity'];
                        ?>

                        <article class="cart-item">

                            <div class="cart-item-image">

                                <?php if (!empty($item['image'])): ?>

                                    <img
                                        src="../images/products/<?= foxify_e($item['image']) ?>"
                                        alt="<?= foxify_e($item['product_name']) ?>"
                                    >

                                <?php else: ?>

                                    <div class="organization-product-no-image">
                                        FOXIFY
                                    </div>

                                <?php endif; ?>

                            </div>

                            <div class="cart-item-details">

                                <p class="product-code">
                                    <?= foxify_e($item['category']) ?>
                                </p>

                                <h3>
                                    <?= foxify_e($item['product_name']) ?>
                                </h3>

                                <?php if ($item['variant_id'] !== null): ?>

                                    <p class="cart-item-size">
                                        SIZE:
                                        <strong>
                                            <?= foxify_e($item['size'] ?? 'Unknown') ?>
                                        </strong>
                                    </p>

                                <?php endif; ?>

                                <p class="cart-item-price">
                                    ₱<?= number_format(
                                        (float) $item['unit_price'],
                                        2
                                    ) ?>
                                    each
                                </p>

                                <div class="cart-item-actions">

                                    <form
                                        action="cart-actions.php"
                                        method="post"
                                        class="cart-update-form"
                                    >

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= foxify_e(foxify_csrf_token()) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="update"
                                        >

                                        <input
                                            type="hidden"
                                            name="item_id"
                                            value="<?= (int) $item['cart_item_id'] ?>"
                                        >

                                        <label
                                            for="cart-quantity-<?= (int) $item['cart_item_id'] ?>"
                                        >
                                            QTY
                                        </label>

                                        <input
                                            id="cart-quantity-<?= (int) $item['cart_item_id'] ?>"
                                            type="number"
                                            name="quantity"
                                            value="<?= (int) $item['quantity'] ?>"
                                            min="1"
                                            max="999"
                                            required
                                        >

                                        <button type="submit">
                                            UPDATE
                                        </button>

                                    </form>

                                    <form
                                        action="cart-actions.php"
                                        method="post"
                                        class="cart-remove-form"
                                        onsubmit="return confirm('Remove this item from your cart?');"
                                    >

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= foxify_e(foxify_csrf_token()) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="remove"
                                        >

                                        <input
                                            type="hidden"
                                            name="item_id"
                                            value="<?= (int) $item['cart_item_id'] ?>"
                                        >

                                        <button type="submit">
                                            REMOVE
                                        </button>

                                    </form>

                                </div>

                            </div>

                            <div class="cart-item-total">

                                <span>
                                    ITEM TOTAL
                                </span>

                                <strong>
                                    ₱<?= number_format($itemTotal, 2) ?>
                                </strong>

                            </div>

                        </article>

                    <?php endforeach; ?>

                </div>


                <!-- CART SUMMARY -->

                <aside class="cart-summary">

                    <p class="shop-eyebrow">
                        ORDER SUMMARY
                    </p>

                    <h2>
                        SUMMARY<span>.</span>
                    </h2>

                    <div class="cart-summary-row">

                        <span>
                            TOTAL ITEMS
                        </span>

                        <strong>
                            <?= (int) $cartCount ?>
                        </strong>

                    </div>

                    <div class="cart-summary-row cart-subtotal-row">

                        <span>
                            SUBTOTAL
                        </span>

                        <strong>
                            ₱<?= number_format($cartSubtotal, 2) ?>
                        </strong>

                    </div>

                   <p class="cart-summary-note">
    No shipping fees. Pay the Order Manager in cash
    and collect your merchandise directly.
</p>

                    <a
                        href="index.php"
                        class="shop-primary-button cart-continue-button"
                    >
                        CONTINUE SHOPPING
                        <span aria-hidden="true">→</span>
                    </a>

                    <a
    href="checkout.php"
    class="shop-primary-button cart-checkout-button"
>
    PROCEED TO CHECKOUT
    <span aria-hidden="true">→</span>
</a>

                </aside>

            </div>

        <?php else: ?>

            <div class="shop-empty-state">

                <span class="empty-state-index">
                    CART / 001
                </span>

                <h3>
                    Your cart is empty.
                </h3>

                <p>
                    Explore your organization's merchandise
                    and add something to your collection.
                </p>

                <a
                    class="shop-primary-button"
                    href="index.php"
                >
                    BROWSE MERCHANDISE
                    <span aria-hidden="true">→</span>
                </a>

            </div>

        <?php endif; ?>

    </section>


  <?php elseif ($section === 'orders'): ?>

    <section class="account-section orders-page">

        <p class="shop-eyebrow">
            FOXIFY / PURCHASE HISTORY
        </p>

        <h1>
            MY ORDERS<span>.</span>
        </h1>

        <?php if ($studentOrders === []): ?>

            <div class="shop-empty-state">

                <span class="empty-state-index">
                    ORDERS / 001
                </span>

                <h3>
                    No orders yet.
                </h3>

                <p>
                    Your completed purchases will appear here.
                </p>

            </div>

            <a
                class="shop-secondary-button"
                href="index.php"
            >
                CONTINUE BROWSING
                <span aria-hidden="true">→</span>
            </a>

        <?php else: ?>

            <div class="orders-list">

                <?php foreach ($studentOrders as $order): ?>

                    <?php
                    $orderStatus = strtolower(
                        (string) $order['order_status']
                    );

                    $paymentStatus = strtolower(
                        (string) $order['payment_status']
                    );

                    $itemCount = (int) $order['item_count'];

                    $orderDate = new DateTime(
                        (string) $order['created_at']
                    );
                    ?>

                    <article class="order-card">

                        <div class="order-card-top">

                            <div>
                                <span class="order-card-label">
                                    ORDER
                                </span>

                                <h2>
                                    <?= foxify_e(
                                        $order['order_number']
                                    ) ?>
                                </h2>
                            </div>

                            <span
                                class="order-status-badge order-status-<?= foxify_e(
                                    $orderStatus
                                ) ?>"
                            >
                                <?= foxify_e(
                                    strtoupper(
                                        $order['order_status']
                                    )
                                ) ?>
                            </span>

                        </div>

                        <div class="order-card-divider"></div>

                        <div class="order-card-details">

                            <div class="order-detail">
<?php if (
    in_array(
        $orderStatus,
        ['collected', 'cancelled'],
        true
    )
): ?>

    <div class="order-card-actions">

        <form
            action="delete-order.php"
            method="POST"
            onsubmit="return confirm('Are you sure you want to delete this order? This cannot be undone.');"
        >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= foxify_e(foxify_csrf_token()) ?>"
            >

            <input
                type="hidden"
                name="order_id"
                value="<?= (int) $order['id'] ?>"
            >

            <button
                type="submit"
                class="order-delete-button"
            >
                DELETE ORDER
            </button>

        </form>

    </div>

<?php endif; ?>
                                <span>
                                    DATE
                                </span>

                                <strong>
                                    <?= foxify_e(
                                        $orderDate->format(
                                            'M d, Y • h:i A'
                                        )
                                    ) ?>
                                </strong>

                            </div>

                            <div class="order-detail">

                                <span>
                                    ITEMS
                                </span>

                                <strong>
                                    <?= $itemCount ?>
                                    <?= $itemCount === 1
                                        ? 'ITEM'
                                        : 'ITEMS' ?>
                                </strong>

                            </div>

                            <div class="order-detail">

                                <span>
                                    PAYMENT
                                </span>

                                <strong>
                                    <?= foxify_e(
                                        strtoupper(
                                            $order['payment_status']
                                        )
                                    ) ?>
                                </strong>

                            </div>

                            <div class="order-detail">

                                <span>
                                    TOTAL
                                </span>

                                <strong class="order-total">
                                    ₱<?= number_format(
                                        (float) $order['total_amount'],
                                        2
                                    ) ?>
                                </strong>

                            </div>

                        </div>

                    </article>

                <?php endforeach; ?>

            </div>

            <a
                class="shop-secondary-button"
                href="index.php"
            >
                CONTINUE BROWSING
                <span aria-hidden="true">→</span>
            </a>

        <?php endif; ?>

    </section>


    <?php elseif ($section === 'profile'): ?>

        <section class="account-section">

            <p class="shop-eyebrow">
                FOXIFY / PERSONAL INFORMATION
            </p>

            <h1>
                MY PROFILE<span>.</span>
            </h1>

            <div class="profile-panel">

                <div class="profile-row">

                    <span>
                        FULL NAME
                    </span>

                    <strong>
                        <?= foxify_e($user['full_name']) ?>
                    </strong>

                </div>


                <div class="profile-row">

                    <span>
                        EMAIL ADDRESS
                    </span>

                    <strong>
                        <?= foxify_e($user['email']) ?>
                    </strong>

                </div>


                <div class="profile-row">

                    <span>
                        ACCOUNT TYPE
                    </span>

                    <strong>
                        <?= foxify_e(ucfirst($user['role'])) ?>
                    </strong>

                </div>


                <div class="profile-row">

                    <span>
                        ORGANIZATION
                    </span>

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

            <p class="shop-eyebrow">
                FOXIFY / ACCOUNT PREFERENCES
            </p>

            <h1>
                SETTINGS<span>.</span>
            </h1>

            <div class="settings-panel">

                <p class="settings-label">
                    SAVED ORGANIZATION
                </p>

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

    <span>
        © 2026 FOXIFY
    </span>

    <span>
        CITE MERCHANDISE STORE
    </span>

    <span>
        BUILT FOR YOUR IDENTITY.
    </span>

</footer>

</body>
</html>
```