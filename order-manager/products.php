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

$statement = $pdo->query(
    'SELECT
        id,
        product_name,
        description,
        price,
        category,
        organization,
        stock_quantity,
        status,
        created_at,
        updated_at
     FROM foxify_products
     ORDER BY created_at DESC, id DESC'
);

$products = $statement->fetchAll();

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

    <form
        action="../logout.php"
        method="POST"
    >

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

    <section class="shop-section">

        <div class="section-heading">

            <div>

                <p class="eyebrow">
                    ORDER MANAGER
                </p>

                <h1>
                    Products
                </h1>

                <p>
                    Manage FOXIFY merchandise products.
                </p>

            </div>

            <a
                href="add-product.php"
                class="shop-button"
            >
                Add Product
            </a>

        </div>

        <?php if ($successMessage !== null): ?>

            <div class="shop-card">
                <?= foxify_e($successMessage) ?>
            </div>

        <?php endif; ?>

        <?php if ($errorMessage !== null): ?>

            <div class="shop-card">
                <?= foxify_e($errorMessage) ?>
            </div>

        <?php endif; ?>

        <?php if (empty($products)): ?>

            <div class="shop-card">

                <h2>
                    No products yet
                </h2>

                <p>
                    Add your first FOXIFY merchandise product.
                </p>

                <a
                    href="add-product.php"
                    class="shop-button"
                >
                    Add Product
                </a>

            </div>

        <?php else: ?>

            <div class="shop-card">

                <div class="product-table-wrapper">

                    <table class="product-table">

                        <thead>

                            <tr>

                                <th>
                                    Product
                                </th>

                                <th>
                                    Category
                                </th>

                                <th>
                                    Organization
                                </th>

                                <th>
                                    Price
                                </th>

                                <th>
                                    Stock
                                </th>

                                <th>
                                    Status
                                </th>

                                <th>
                                    Actions
                                </th>

                            </tr>

                        </thead>

                        <tbody>

                        <?php foreach ($products as $product): ?>

                            <tr>

                                <td>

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
                                    <?= foxify_e($product['category']) ?>
                                </td>

                                <td>
                                    <?= foxify_e($product['organization']) ?>
                                </td>

                                <td>
                                    ₱<?= number_format((float) $product['price'], 2) ?>
                                </td>

                                <td>
                                    <?= (int) $product['stock_quantity'] ?>
                                </td>

                                <td>

                                    <?= $product['status'] === 'available'
                                        ? 'Available'
                                        : 'Unavailable'
                                    ?>

                                </td>

                                <td>

                                    <a
                                        href="edit-product.php?id=<?= (int) $product['id'] ?>"
                                        class="shop-button"
                                    >
                                        Edit
                                    </a>

                                    <form
                                        action="delete-product.php"
                                        method="POST"
                                        style="display:inline;"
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
                                            onclick="return confirm('Delete this product?');"
                                        >
                                            Delete
                                        </button>

                                    </form>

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