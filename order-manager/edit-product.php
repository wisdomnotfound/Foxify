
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

$productId = filter_input(
    INPUT_GET,
    'id',
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($productId === false || $productId === null) {
    foxify_redirect('products.php');
}

$statement = $pdo->prepare(
    'SELECT
        id,
        product_name,
        description,
        price,
        category,
        organization,
        stock_quantity,
        status
     FROM foxify_products
     WHERE id = :id
     LIMIT 1'
);

$statement->execute([
    'id' => $productId,
]);

$product = $statement->fetch();

if (!is_array($product)) {
    $_SESSION['flash_error'] = 'Product not found.';
    foxify_redirect('products.php');
}

$sizes = ['S', 'M', 'L', 'XL', 'XXL'];

$variantStatement = $pdo->prepare(
    'SELECT size, stock_quantity
     FROM foxify_product_variants
     WHERE product_id = :product_id'
);

$variantStatement->execute([
    'product_id' => $productId,
]);

$existingVariants = [];

foreach ($variantStatement->fetchAll(PDO::FETCH_ASSOC) as $variant) {
    $existingVariants[$variant['size']] = (int) $variant['stock_quantity'];
}

$hasVariants = !empty($existingVariants);

$errors = [];

$productName = $product['product_name'];
$description = $product['description'] ?? '';
$price = $product['price'];
$category = $product['category'];
$organization = $product['organization'];
$stockQuantity = (string) $product['stock_quantity'];
$status = $product['status'];

$variantStocks = [];

foreach ($sizes as $size) {
    $variantStocks[$size] = $existingVariants[$size] ?? 0;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!foxify_csrf_valid($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid security token. Please try again.';
    }

    $productName = trim($_POST['product_name'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $price = trim($_POST['price'] ?? '');
    $category = trim($_POST['category'] ?? '');
    $organization = trim($_POST['organization'] ?? '');
    $stockQuantity = trim($_POST['stock_quantity'] ?? '');
    $status = trim($_POST['status'] ?? 'available');

    $isUniform = strtolower($category) === 'uniform';

    if ($productName === '') {
        $errors[] = 'Product name is required.';
    }

    if (
        $price === '' ||
        !is_numeric($price) ||
        (float) $price < 0
    ) {
        $errors[] = 'Enter a valid price.';
    }

    if ($category === '') {
        $errors[] = 'Category is required.';
    }

    if (!in_array($organization, ['CSS', 'FITS', 'AIMS'], true)) {
        $errors[] = 'Select a valid organization.';
    }

    if ($isUniform) {

        $submittedStocks = $_POST['variant_stock'] ?? [];

        foreach ($sizes as $size) {

            $value = trim((string) ($submittedStocks[$size] ?? ''));

            if (
                $value === '' ||
                filter_var(
                    $value,
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 0]]
                ) === false
            ) {
                $errors[] = "Stock for size {$size} must be a whole number of 0 or greater.";
                continue;
            }

            $variantStocks[$size] = (int) $value;
        }

    } else {

        if (
            $stockQuantity === '' ||
            filter_var(
                $stockQuantity,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 0]]
            ) === false
        ) {
            $errors[] = 'Stock quantity must be a whole number of 0 or greater.';
        }
    }

    if (!in_array($status, ['available', 'unavailable'], true)) {
        $errors[] = 'Select a valid product status.';
    }

    if (empty($errors)) {

        try {

            $pdo->beginTransaction();

            $updateStatement = $pdo->prepare(
                'UPDATE foxify_products
                 SET
                    product_name = :product_name,
                    description = :description,
                    price = :price,
                    category = :category,
                    organization = :organization,
                    stock_quantity = :stock_quantity,
                    status = :status
                 WHERE id = :id
                 LIMIT 1'
            );

            $updateStatement->execute([
                'product_name' => $productName,
                'description' => $description !== ''
                    ? $description
                    : null,
                'price' => number_format(
                    (float) $price,
                    2,
                    '.',
                    ''
                ),
                'category' => $category,
                'organization' => $organization,
                'stock_quantity' => $isUniform
                    ? 0
                    : (int) $stockQuantity,
                'status' => $status,
                'id' => $productId,
            ]);

            if ($isUniform) {

                $variantUpdate = $pdo->prepare(
                    'INSERT INTO foxify_product_variants
                        (product_id, size, stock_quantity)
                     VALUES
                        (:product_id, :size, :stock_quantity)
                     ON DUPLICATE KEY UPDATE
                        stock_quantity = VALUES(stock_quantity)'
                );

                foreach ($sizes as $size) {

                    $variantUpdate->execute([
                        'product_id' => $productId,
                        'size' => $size,
                        'stock_quantity' => $variantStocks[$size],
                    ]);
                }

            } elseif ($hasVariants) {

                $deleteVariants = $pdo->prepare(
                    'DELETE FROM foxify_product_variants
                     WHERE product_id = :product_id'
                );

                $deleteVariants->execute([
                    'product_id' => $productId,
                ]);
            }

            $pdo->commit();

            $_SESSION['flash_success'] =
                'Product updated successfully.';

            foxify_redirect('products.php');

        } catch (Throwable $exception) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log(
                'FOXIFY product update error: ' .
                $exception->getMessage()
            );

            $errors[] =
                'Unable to update the product. Please try again.';
        }
    }
}

$showVariantFields = strtolower($category) === 'uniform';

?>
<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>FOXIFY - Edit Product</title>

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

    <section class="shop-section">

        <div class="section-heading">

            <div>

                <p class="eyebrow">
                    ORDER MANAGER
                </p>

                <h1>
                    Edit Product
                </h1>

                <p>
                    Update FOXIFY merchandise information.
                </p>

            </div>

            <a
                href="products.php"
                class="shop-button"
            >
                Back to Products
            </a>

        </div>

        <?php if (!empty($errors)): ?>

            <div class="shop-card">

                <h2>Please fix the following:</h2>

                <ul>

                    <?php foreach ($errors as $error): ?>

                        <li>
                            <?= foxify_e($error) ?>
                        </li>

                    <?php endforeach; ?>

                </ul>

            </div>

        <?php endif; ?>

        <div class="shop-card">

            <form method="POST">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= foxify_e(foxify_csrf_token()) ?>"
                >

                <div>

                    <label for="product_name">
                        Product Name
                    </label>

                    <input
                        type="text"
                        id="product_name"
                        name="product_name"
                        maxlength="150"
                        value="<?= foxify_e($productName) ?>"
                        required
                    >

                </div>

                <br>

                <div>

                    <label for="description">
                        Description
                    </label>

                    <textarea
                        id="description"
                        name="description"
                        rows="5"
                    ><?= foxify_e($description) ?></textarea>

                </div>

                <br>

                <div>

                    <label for="price">
                        Price
                    </label>

                    <input
                        type="number"
                        id="price"
                        name="price"
                        min="0"
                        step="0.01"
                        value="<?= foxify_e($price) ?>"
                        required
                    >

                </div>

                <br>

                <div>

                    <label for="category">
                        Category
                    </label>

                    <input
                        type="text"
                        id="category"
                        name="category"
                        maxlength="100"
                        value="<?= foxify_e($category) ?>"
                        required
                    >

                </div>

                <br>

                <div>

                    <label for="organization">
                        Organization
                    </label>

                    <select
                        id="organization"
                        name="organization"
                        required
                    >

                        <?php foreach (['CSS', 'FITS', 'AIMS'] as $org): ?>

                            <option
                                value="<?= $org ?>"
                                <?= $organization === $org ? 'selected' : '' ?>
                            >
                                <?= $org ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <br>

                <div
                    id="regular-stock-field"
                    <?= $showVariantFields ? 'hidden' : '' ?>
                >

                    <label for="stock_quantity">
                        Stock Quantity
                    </label>

                    <input
                        type="number"
                        id="stock_quantity"
                        name="stock_quantity"
                        min="0"
                        step="1"
                        value="<?= foxify_e($stockQuantity) ?>"
                        <?= $showVariantFields ? '' : 'required' ?>
                    >

                </div>

                <div
                    id="variant-stock-fields"
                    <?= $showVariantFields ? '' : 'hidden' ?>
                >

                    <h2>Uniform Stock by Size</h2>

                    <p>
                        Enter the available quantity for each uniform size.
                    </p>

                    <?php foreach ($sizes as $size): ?>

                        <div>

                            <label for="variant_stock_<?= $size ?>">
                                Size <?= $size ?>
                            </label>

                            <input
                                type="number"
                                id="variant_stock_<?= $size ?>"
                                name="variant_stock[<?= $size ?>]"
                                min="0"
                                step="1"
                                value="<?= foxify_e($variantStocks[$size]) ?>"
                            >

                        </div>

                        <br>

                    <?php endforeach; ?>

                </div>

                <br>

                <div>

                    <label for="status">
                        Status
                    </label>

                    <select
                        id="status"
                        name="status"
                        required
                    >

                        <option
                            value="available"
                            <?= $status === 'available' ? 'selected' : '' ?>
                        >
                            Available
                        </option>

                        <option
                            value="unavailable"
                            <?= $status === 'unavailable' ? 'selected' : '' ?>
                        >
                            Unavailable
                        </option>

                    </select>

                </div>

                <br>

                <button
                    type="submit"
                    class="shop-button"
                >
                    Save Changes
                </button>

            </form>

        </div>

    </section>

</main>

<footer class="shop-footer">

    <p>
        FOXIFY &copy; <?= date('Y') ?>
    </p>

</footer>

<script>
document.addEventListener('DOMContentLoaded', function () {

    const categoryInput = document.getElementById('category');
    const regularStockField = document.getElementById('regular-stock-field');
    const variantStockFields = document.getElementById('variant-stock-fields');
    const regularStockInput = document.getElementById('stock_quantity');

    function updateStockFields() {

        const isUniform =
            categoryInput.value.trim().toLowerCase() === 'uniform';

        regularStockField.hidden = isUniform;
        variantStockFields.hidden = !isUniform;

        regularStockInput.required = !isUniform;

        document.querySelectorAll('[name^="variant_stock"]').forEach(function (input) {
            input.required = isUniform;
        });
    }

    categoryInput.addEventListener('input', updateStockFields);

    updateStockFields();

});
</script>

</body>
</html>
