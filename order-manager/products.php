
<?php

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/auth.php';

$user = foxify_require_active_user(
    $pdo,
    '../login/login.php'
);

$permissionStatement = $pdo->prepare(
    "SELECT status
     FROM foxify_order_manager_permissions
     WHERE user_id = :user_id
     LIMIT 1"
);

$permissionStatement->execute([
    'user_id' => (int) $user['id'],
]);

if ($permissionStatement->fetchColumn() !== 'active') {
    if ($user['preferred_org'] === null) {
        foxify_redirect('../shop/select-organization.php');
    }

    foxify_redirect('../shop/index.php');
}

$successMessage = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_success']);

$errorMessage = $_SESSION['flash_error'] ?? null;
unset($_SESSION['flash_error']);

// Get every product and calculate its inventory.
// Products with size variants use the sum of their variant stock.
// Products without variants use their regular stock_quantity.
$statement = $pdo->query(
    'SELECT
        p.id,
        p.product_name,
        p.description,
        p.price,
        p.category,
        p.organization,
        p.stock_quantity,
        p.status,
        p.created_at,
        p.updated_at,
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
     ORDER BY p.created_at DESC, p.id DESC'
);

$products = $statement->fetchAll(PDO::FETCH_ASSOC);

$totalProducts = count($products);
$availableProducts = 0;
$unavailableProducts = 0;
$totalUnits = 0;

foreach ($products as $product) {

    $stock = (int) $product['display_stock'];

    $totalUnits += $stock;

    if ($product['status'] === 'available') {
        $availableProducts++;
    } else {
        $unavailableProducts++;
    }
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

    <title>FOXIFY - Products</title>

    <link
        rel="stylesheet"
        href="../shop/shop.css"
    >

    <link
        rel="stylesheet"
        href="order-manager.css"
    >

</head>

<body class="shop-body order-manager-body">

<header class="shop-header">

    <div>
        <strong>FOXIFY</strong>
        <span>/ ORDER MANAGER</span>
    </div>

    <form action="../logout.php" method="POST">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= foxify_e(foxify_csrf_token()) ?>"
        >

        <button type="submit">
            Logout
        </button>

    </form>

</header>

<main class="shop-main">

    <section class="shop-section products-management">

        <div class="section-heading">

            <div>

                <p class="eyebrow">
                    ORDER MANAGER / INVENTORY
                </p>

                <h1>
                    Products
                </h1>

                <p>
                    Manage FOXIFY merchandise, pricing, and inventory.
                </p>

            </div>

            <a
                href="add-product.php"
                class="shop-button"
            >
                + Add Product
            </a>

        </div>

        <div class="product-summary-grid">

            <article class="product-summary-card">

                <span class="summary-label">
                    TOTAL PRODUCTS
                </span>

                <strong>
                    <?= $totalProducts ?>
                </strong>

            </article>

            <article class="product-summary-card">

                <span class="summary-label">
                    AVAILABLE
                </span>

                <strong class="summary-available">
                    <?= $availableProducts ?>
                </strong>

            </article>

            <article class="product-summary-card">

                <span class="summary-label">
                    UNAVAILABLE
                </span>

                <strong class="summary-unavailable">
                    <?= $unavailableProducts ?>
                </strong>

            </article>

            <article class="product-summary-card">

                <span class="summary-label">
                    TOTAL STOCK UNITS
                </span>

                <strong>
                    <?= number_format($totalUnits) ?>
                </strong>

            </article>

        </div>

        <?php if ($successMessage !== null): ?>

            <div class="product-notice product-notice-success">
                <?= foxify_e($successMessage) ?>
            </div>

        <?php endif; ?>

        <?php if ($errorMessage !== null): ?>

            <div class="product-notice product-notice-error">
                <?= foxify_e($errorMessage) ?>
            </div>

        <?php endif; ?>

        <div class="products-list-heading">

            <div>
                <h2>Product Inventory</h2>

                <p>
                    <?= $totalProducts ?>
                    <?= $totalProducts === 1 ? 'product' : 'products' ?>
                    registered in FOXIFY.
                </p>
            </div>

        </div>

        <?php if (empty($products)): ?>

            <div class="shop-card products-empty-state">

                <h2>
                    No products yet
                </h2>

                <p>
                    Add your first FOXIFY merchandise product to get started.
                </p>

                <a
                    href="add-product.php"
                    class="shop-button"
                >
                    + Add Product
                </a>

            </div>

        <?php else: ?>

            <div class="shop-card products-table-card">

                <div class="product-table-wrapper">

                    <table class="product-table">

                        <thead>

                            <tr>

                                <th>Product</th>
                                <th>Category</th>
                                <th>Organization</th>
                                <th>Price</th>
                                <th>Stock</th>
                                <th>Status</th>
                                <th>Actions</th>

                            </tr>

                        </thead>

                        <tbody>

                        <?php foreach ($products as $product): ?>

                            <?php
                                $stock = (int) $product['display_stock'];
                                $isAvailable = $product['status'] === 'available';

                                $organizationClass = strtolower(
                                    $product['organization']
                                );
                            ?>

                            <tr>

                                <td class="product-name-cell">

                                    <strong>
                                        <?= foxify_e($product['product_name']) ?>
                                    </strong>

                                    <?php if (!empty($product['description'])): ?>

                                        <small>
                                            <?= foxify_e($product['description']) ?>
                                        </small>

                                    <?php endif; ?>

                                </td>

                                <td>
                                    <span class="product-category">
                                        <?= foxify_e($product['category']) ?>
                                    </span>
                                </td>

                                <td>

                                    <span class="organization-badge organization-<?= foxify_e($organizationClass) ?>">
                                        <?= foxify_e($product['organization']) ?>
                                    </span>

                                </td>

                                <td class="product-price">
                                    ₱<?= number_format((float) $product['price'], 2) ?>
                                </td>

                                <td>

                                    <div class="product-stock-cell">

                                        <strong class="<?= $stock > 0 ? 'stock-positive' : 'stock-zero' ?>">
                                            <?= number_format($stock) ?>
                                        </strong>

                                        <small>
                                            <?= (int) $product['has_variants'] === 1
                                                ? 'Across all sizes'
                                                : 'Units'
                                            ?>
                                        </small>

                                    </div>

                                </td>

                                <td>

                                    <span class="product-status <?= $isAvailable
                                        ? 'status-available'
                                        : 'status-unavailable'
                                    ?>">
                                        <?= $isAvailable
                                            ? 'Available'
                                            : 'Unavailable'
                                        ?>
                                    </span>

                                </td>

                                <td>

                                    <div class="product-actions">

                                        <a
                                            href="edit-product.php?id=<?= (int) $product['id'] ?>"
                                            class="product-action-edit"
                                        >
                                            Edit
                                        </a>

                                        <form
                                            action="delete-product.php"
                                            method="POST"
                                            onsubmit="return confirm('Are you sure you want to delete this product? This action cannot be undone.');"
                                        >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= foxify_e(foxify_csrf_token()) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="id"
                                                value="<?= (int) $product['id'] ?>"
                                            >

                                            <button
                                                type="submit"
                                                class="product-action-delete"
                                            >
                                                Delete
                                            </button>

                                        </form>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

            </div>

        <?php endif; ?>

    </section>

</main>

<footer class="shop-footer">

    <p>
        FOXIFY &copy; <?= date('Y') ?>
    </p>

</footer>

</body>

</html>
