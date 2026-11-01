<?php

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/auth.php';

$loginPath = '../login.php';

$user = foxify_require_active_user($pdo, $loginPath);

$permissionStmt = $pdo->prepare("
    SELECT status
    FROM foxify_order_manager_permissions
    WHERE user_id = :user_id
    LIMIT 1
");
$permissionStmt->execute([
    ':user_id' => (int) $user['id'],
]);

$permission = $permissionStmt->fetchColumn();

if ($permission !== 'active') {
    foxify_redirect('../shop/index.php');
}

$productId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$productId || $productId < 1) {
    $_SESSION['order_manager_error'] = 'Invalid product ID.';
    foxify_redirect('products.php');
}

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

function product_edit_redirect(string $location): never
{
    foxify_redirect($location);
}

function product_image_extension(string $mime): string
{
    return match ($mime) {
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        default      => '',
    };
}

/*
|--------------------------------------------------------------------------
| Load product
|--------------------------------------------------------------------------
*/

$productStmt = $pdo->prepare("
    SELECT
        id,
        product_name,
        description,
        price,
        category,
        organization,
        image,
        stock_quantity,
        status
    FROM foxify_products
    WHERE id = :id
    LIMIT 1
");

$productStmt->execute([
    ':id' => $productId,
]);

$product = $productStmt->fetch();

if (!$product) {
    $_SESSION['order_manager_error'] = 'Product not found.';
    product_edit_redirect('products.php');
}

/*
|--------------------------------------------------------------------------
| Load variants
|--------------------------------------------------------------------------
*/

$variantStmt = $pdo->prepare("
    SELECT
        id,
        size,
        stock_quantity
    FROM foxify_product_variants
    WHERE product_id = :product_id
    ORDER BY FIELD(size, 'S', 'M', 'L', 'XL', 'XXL'), id ASC
");

$variantStmt->execute([
    ':product_id' => $productId,
]);

$variants = $variantStmt->fetchAll();

$existingVariants = [];

foreach ($variants as $variant) {
    $existingVariants[$variant['size']] = (int) $variant['stock_quantity'];
}

$hasVariants = !empty($existingVariants);

$sizes = ['S', 'M', 'L', 'XL', 'XXL'];

/*
|--------------------------------------------------------------------------
| Form defaults
|--------------------------------------------------------------------------
*/

$productName = $product['product_name'];
$description = $product['description'] ?? '';
$price = $product['price'];
$category = $product['category'];
$organization = $product['organization'];
$stockQuantity = (int) $product['stock_quantity'];
$status = $product['status'];
$currentImage = $product['image'];

$variantStocks = [];

foreach ($sizes as $size) {
    $variantStocks[$size] = $existingVariants[$size] ?? 0;
}

$errorMessage = '';

/*
|--------------------------------------------------------------------------
| Update product
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!foxify_csrf_valid($_POST['csrf_token'] ?? '')) {
        $errorMessage = 'Your session expired. Please refresh the page and try again.';
    } else {
        $productName = trim((string) ($_POST['product_name'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));
        $price = trim((string) ($_POST['price'] ?? ''));
        $category = trim((string) ($_POST['category'] ?? ''));
        $organization = strtoupper(trim((string) ($_POST['organization'] ?? '')));
        $status = trim((string) ($_POST['status'] ?? ''));
        $stockQuantityInput = trim((string) ($_POST['stock_quantity'] ?? '0'));

        $isUniform = strtolower($category) === 'uniform';

        /*
        |--------------------------------------------------------------------------
        | Basic validation
        |--------------------------------------------------------------------------
        */

        if ($productName === '') {
            $errorMessage = 'Product name is required.';
        } elseif (mb_strlen($productName) > 150) {
            $errorMessage = 'Product name must not exceed 150 characters.';
        } elseif ($price === '' || !is_numeric($price) || (float) $price < 0) {
            $errorMessage = 'Please enter a valid price.';
        } elseif ($category === '') {
            $errorMessage = 'Category is required.';
        } elseif (!in_array($organization, ['CSS', 'FITS', 'AIMS'], true)) {
            $errorMessage = 'Please select a valid organization.';
        } elseif (!in_array($status, ['available', 'unavailable'], true)) {
            $errorMessage = 'Please select a valid product status.';
        }

        /*
        |--------------------------------------------------------------------------
        | Normal product stock
        |--------------------------------------------------------------------------
        */

        if ($errorMessage === '' && !$isUniform) {
            if (
                $stockQuantityInput === '' ||
                filter_var($stockQuantityInput, FILTER_VALIDATE_INT) === false ||
                (int) $stockQuantityInput < 0
            ) {
                $errorMessage = 'Stock quantity must be a whole number of 0 or greater.';
            } else {
                $stockQuantity = (int) $stockQuantityInput;
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Uniform variant stock
        |--------------------------------------------------------------------------
        */

        if ($errorMessage === '' && $isUniform) {
            $postedVariants = $_POST['variants'] ?? [];

            if (!is_array($postedVariants)) {
                $postedVariants = [];
            }

            foreach ($sizes as $size) {
                $value = trim((string) ($postedVariants[$size] ?? ''));

                if (
                    $value === '' ||
                    filter_var($value, FILTER_VALIDATE_INT) === false ||
                    (int) $value < 0
                ) {
                    $errorMessage = "Stock quantity for size {$size} must be a whole number of 0 or greater.";
                    break;
                }

                $variantStocks[$size] = (int) $value;
            }

            $stockQuantity = 0;
        }

        /*
        |--------------------------------------------------------------------------
        | Image validation
        |--------------------------------------------------------------------------
        */

        $newImageFilename = null;
        $newImagePath = null;

        if (
            $errorMessage === '' &&
            isset($_FILES['image']) &&
            ($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
        ) {
            $uploadError = (int) ($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE);

            if ($uploadError !== UPLOAD_ERR_OK) {
                $uploadMessages = [
                    UPLOAD_ERR_INI_SIZE   => 'The uploaded image is too large.',
                    UPLOAD_ERR_FORM_SIZE  => 'The uploaded image is too large.',
                    UPLOAD_ERR_PARTIAL    => 'The image upload was incomplete.',
                    UPLOAD_ERR_NO_TMP_DIR => 'The server is missing its temporary upload directory.',
                    UPLOAD_ERR_CANT_WRITE => 'The server could not save the uploaded image.',
                    UPLOAD_ERR_EXTENSION  => 'The image upload was blocked by the server.',
                ];

                $errorMessage = $uploadMessages[$uploadError] ?? 'The image could not be uploaded.';
            } else {
                $imageFile = $_FILES['image'];

                if (($imageFile['size'] ?? 0) > 5 * 1024 * 1024) {
                    $errorMessage = 'Image must be 5 MB or smaller.';
                } elseif (!is_uploaded_file($imageFile['tmp_name'])) {
                    $errorMessage = 'Invalid image upload.';
                } else {
                    $finfo = new finfo(FILEINFO_MIME_TYPE);
                    $mime = $finfo->file($imageFile['tmp_name']);

                    $extension = product_image_extension($mime);

                    if ($extension === '') {
                        $errorMessage = 'Only JPG, PNG, and WEBP images are allowed.';
                    } else {
                        $uploadDirectory = __DIR__ . '/../images/products';

                        if (!is_dir($uploadDirectory)) {
                            if (!mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
                                $errorMessage = 'The product image directory could not be created.';
                            }
                        }

                        if ($errorMessage === '') {
                            $newImageFilename = 'product_' . bin2hex(random_bytes(12)) . '.' . $extension;
                            $newImagePath = $uploadDirectory . DIRECTORY_SEPARATOR . $newImageFilename;

                            if (!move_uploaded_file($imageFile['tmp_name'], $newImagePath)) {
                                $errorMessage = 'The new product image could not be saved.';
                                $newImageFilename = null;
                                $newImagePath = null;
                            }
                        }
                    }
                }
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Database update
        |--------------------------------------------------------------------------
        */

        if ($errorMessage === '') {
            $oldImageFilename = $currentImage;

            try {
                $pdo->beginTransaction();

                /*
                |--------------------------------------------------------------------------
                | Update product
                |--------------------------------------------------------------------------
                */

                $finalImage = $newImageFilename ?? $currentImage;

                $updateProduct = $pdo->prepare("
                    UPDATE foxify_products
                    SET
                        product_name = :product_name,
                        description = :description,
                        price = :price,
                        category = :category,
                        organization = :organization,
                        image = :image,
                        stock_quantity = :stock_quantity,
                        status = :status,
                        updated_at = CURRENT_TIMESTAMP
                    WHERE id = :id
                    LIMIT 1
                ");

                $updateProduct->execute([
                    ':product_name' => $productName,
                    ':description' => $description !== '' ? $description : null,
                    ':price' => number_format((float) $price, 2, '.', ''),
                    ':category' => $category,
                    ':organization' => $organization,
                    ':image' => $finalImage,
                    ':stock_quantity' => $isUniform ? 0 : $stockQuantity,
                    ':status' => $status,
                    ':id' => $productId,
                ]);

                /*
                |--------------------------------------------------------------------------
                | Uniform variants
                |--------------------------------------------------------------------------
                */

                if ($isUniform) {
                    /*
                    |--------------------------------------------------------------------------
                    | Existing variant rows are updated.
                    |
                    | The unique_product_size constraint guarantees one row per
                    | product + size combination.
                    |--------------------------------------------------------------------------
                    */

                    $variantUpsert = $pdo->prepare("
                        INSERT INTO foxify_product_variants
                            (product_id, size, stock_quantity)
                        VALUES
                            (:product_id, :size, :stock_quantity)
                        ON DUPLICATE KEY UPDATE
                            stock_quantity = VALUES(stock_quantity),
                            updated_at = CURRENT_TIMESTAMP
                    ");

                    foreach ($sizes as $size) {
                        $variantUpsert->execute([
                            ':product_id' => $productId,
                            ':size' => $size,
                            ':stock_quantity' => $variantStocks[$size],
                        ]);
                    }
                } else {
                    /*
                    |--------------------------------------------------------------------------
                    | Product is no longer a uniform.
                    |
                    | Remove old variant rows.
                    |--------------------------------------------------------------------------
                    */

                    $deleteVariants = $pdo->prepare("
                        DELETE FROM foxify_product_variants
                        WHERE product_id = :product_id
                    ");

                    $deleteVariants->execute([
                        ':product_id' => $productId,
                    ]);
                }

                $pdo->commit();

                /*
                |--------------------------------------------------------------------------
                | Delete old physical image AFTER successful DB update
                |--------------------------------------------------------------------------
                */

                if (
                    $newImageFilename !== null &&
                    $oldImageFilename !== null &&
                    $oldImageFilename !== '' &&
                    $oldImageFilename !== $newImageFilename
                ) {
                    $oldImagePath = __DIR__ . '/../images/products/' . basename($oldImageFilename);

                    if (is_file($oldImagePath)) {
                        @unlink($oldImagePath);
                    }
                }

                $_SESSION['order_manager_success'] = 'Product updated successfully.';

                product_edit_redirect('products.php');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                /*
                |--------------------------------------------------------------------------
                | Remove newly uploaded image if DB update failed
                |--------------------------------------------------------------------------
                */

                if ($newImagePath !== null && is_file($newImagePath)) {
                    @unlink($newImagePath);
                }

                error_log(
                    'FOXIFY product edit error: ' .
                    $e->getMessage()
                );

                $errorMessage = 'The product could not be updated. Please try again.';
            }
        }
    }
}

$isUniform = strtolower($category) === 'uniform';

$csrfToken = foxify_csrf_token();

$organizationNames = [
    'CSS' => 'Computer Science Society',
    'FITS' => 'Future Information Technologist Society',
    'AIMS' => 'Analyst and Information Managers Society',
];

$organizationColors = [
    'CSS' => '#39d353',
    'FITS' => '#3b82f6',
    'AIMS' => '#14b8a6',
];

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Edit Product — FOXIFY</title>

    <link rel="stylesheet" href="../shop/shop.css">
    <link rel="stylesheet" href="order-manager.css">

    <style>
        .product-edit-page {
            padding: 34px 24px 60px;
        }

        .product-edit-container {
            width: min(900px, 100%);
            margin: 0 auto;
        }

        .product-edit-heading {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 28px;
        }

        .product-edit-heading h1 {
            margin: 0;
            color: var(--om-cream);
            font-size: 32px;
            line-height: 1.1;
            letter-spacing: -0.03em;
        }

        .product-edit-heading p {
            margin: 8px 0 0;
            color: var(--om-muted);
            font-size: 14px;
        }

        .product-edit-back {
            color: var(--om-muted);
            text-decoration: none;
            font-size: 13px;
            white-space: nowrap;
        }

        .product-edit-back:hover {
            color: var(--om-cream);
        }

        .product-form-card {
            background: var(--om-surface);
            border: 1px solid var(--om-border);
            border-radius: 14px;
            padding: 28px;
        }

        .form-section {
            padding-bottom: 28px;
            margin-bottom: 28px;
            border-bottom: 1px solid var(--om-border);
        }

        .form-section:last-of-type {
            padding-bottom: 0;
            margin-bottom: 0;
            border-bottom: 0;
        }

        .form-section-title {
            margin: 0 0 6px;
            color: var(--om-cream);
            font-size: 16px;
            font-weight: 700;
        }

        .form-section-description {
            margin: 0 0 20px;
            color: var(--om-muted);
            font-size: 13px;
            line-height: 1.6;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .form-group.full-width {
            grid-column: 1 / -1;
        }

        .form-group label {
            color: var(--om-cream);
            font-size: 13px;
            font-weight: 600;
        }

        .form-group input,
        .form-group textarea,
        .form-group select {
            width: 100%;
            box-sizing: border-box;
            padding: 12px 13px;
            border: 1px solid var(--om-border-strong);
            border-radius: 8px;
            background: var(--om-surface-2);
            color: var(--om-cream);
            font: inherit;
            outline: none;
            transition:
                border-color 0.15s ease,
                background 0.15s ease;
        }

        .form-group input:focus,
        .form-group textarea:focus,
        .form-group select:focus {
            border-color: var(--om-orange);
            background: var(--om-surface-3);
        }

        .form-group textarea {
            min-height: 120px;
            resize: vertical;
        }

        .field-help {
            margin: 0;
            color: var(--om-muted-2);
            font-size: 12px;
            line-height: 1.5;
        }

        .current-image {
            display: flex;
            align-items: center;
            gap: 18px;
            margin-bottom: 16px;
            padding: 14px;
            background: var(--om-surface-2);
            border: 1px solid var(--om-border);
            border-radius: 10px;
        }

        .current-image-preview {
            width: 86px;
            height: 86px;
            border-radius: 8px;
            overflow: hidden;
            flex-shrink: 0;
            background: var(--om-surface-3);
            border: 1px solid var(--om-border);
        }

        .current-image-preview img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
        }

        .current-image-info strong {
            display: block;
            color: var(--om-cream);
            font-size: 13px;
            margin-bottom: 4px;
        }

        .current-image-info span {
            color: var(--om-muted);
            font-size: 12px;
        }

        .variant-panel {
            display: none;
            margin-top: 18px;
            padding: 18px;
            background: var(--om-surface-2);
            border: 1px solid var(--om-border);
            border-radius: 10px;
        }

        .variant-panel.visible {
            display: block;
        }

        .variant-grid {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: 12px;
        }

        .variant-item {
            display: flex;
            flex-direction: column;
            gap: 7px;
        }

        .variant-item label {
            color: var(--om-muted);
            font-size: 12px;
            font-weight: 700;
        }

        .variant-item input {
            width: 100%;
            box-sizing: border-box;
            padding: 11px;
            border: 1px solid var(--om-border-strong);
            border-radius: 7px;
            background: var(--om-surface-3);
            color: var(--om-cream);
            font: inherit;
        }

        .regular-stock {
            display: block;
        }

        .regular-stock.hidden {
            display: none;
        }

        .variant-panel.hidden {
            display: none;
        }

        .form-actions {
            display: flex;
            justify-content: flex-end;
            align-items: center;
            gap: 12px;
            margin-top: 28px;
            padding-top: 24px;
            border-top: 1px solid var(--om-border);
        }

        .secondary-button,
        .primary-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 42px;
            padding: 0 18px;
            border-radius: 8px;
            font: inherit;
            font-size: 13px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            transition:
                transform 0.15s ease,
                background 0.15s ease,
                border-color 0.15s ease;
        }

        .secondary-button {
            border: 1px solid var(--om-border-strong);
            background: transparent;
            color: var(--om-cream);
        }

        .secondary-button:hover {
            background: var(--om-surface-2);
        }

        .primary-button {
            border: 1px solid var(--om-orange);
            background: var(--om-orange);
            color: #111;
        }

        .primary-button:hover {
            background: var(--om-orange-light);
            border-color: var(--om-orange-light);
            transform: translateY(-1px);
        }

        .error-message {
            margin-bottom: 20px;
            padding: 13px 15px;
            border: 1px solid rgba(255, 101, 101, 0.25);
            border-radius: 9px;
            background: rgba(255, 101, 101, 0.08);
            color: #ff8b8b;
            font-size: 13px;
            line-height: 1.5;
        }

        @media (max-width: 700px) {
            .product-edit-page {
                padding: 24px 16px 45px;
            }

            .product-form-card {
                padding: 20px;
            }

            .product-edit-heading {
                align-items: flex-start;
                flex-direction: column;
            }

            .form-grid {
                grid-template-columns: 1fr;
            }

            .form-group.full-width {
                grid-column: auto;
            }

            .variant-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .form-actions {
                flex-direction: column-reverse;
            }

            .form-actions a,
            .form-actions button {
                width: 100%;
            }
        }
    </style>
</head>

<body class="shop-body order-manager-body">

<header class="shop-header">
    <div class="shop-header-inner">

        <a href="index.php" class="shop-brand">
            <span class="shop-brand-mark">F</span>
            <span class="shop-brand-name">FOXIFY</span>
            <span class="shop-brand-divider"></span>
            <span class="shop-brand-section">ORDER MANAGER</span>
        </a>

        <nav class="order-manager-nav">
            <a href="index.php">Dashboard</a>
            <a href="orders.php">Orders</a>
            <a href="products.php" class="active">Products</a>
        </nav>

        <form action="../logout.php" method="POST">
            <input
                type="hidden"
                name="csrf_token"
                value="<?= foxify_e($csrfToken) ?>"
            >

            <button type="submit" class="shop-logout-button">
                LOGOUT
            </button>
        </form>

    </div>
</header>

<main class="product-edit-page">

    <div class="product-edit-container">

        <div class="product-edit-heading">
            <div>
                <h1>Edit Product</h1>
                <p>
                    Update product information, inventory, variants, and imagery.
                </p>
            </div>

            <a href="products.php" class="product-edit-back">
                ← Back to Products
            </a>
        </div>

        <?php if ($errorMessage !== ''): ?>
            <div class="error-message">
                <?= foxify_e($errorMessage) ?>
            </div>
        <?php endif; ?>

        <form
            action="edit-product.php?id=<?= (int) $productId ?>"
            method="POST"
            enctype="multipart/form-data"
            class="product-form-card"
        >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= foxify_e($csrfToken) ?>"
            >

            <section class="form-section">

                <h2 class="form-section-title">
                    Product Information
                </h2>

                <p class="form-section-description">
                    Basic information displayed throughout the FOXIFY store.
                </p>

                <div class="form-grid">

                    <div class="form-group full-width">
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

                    <div class="form-group full-width">
                        <label for="description">
                            Description
                        </label>

                        <textarea
                            id="description"
                            name="description"
                            placeholder="Describe the product..."
                        ><?= foxify_e($description) ?></textarea>
                    </div>

                    <div class="form-group">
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

                    <div class="form-group">
                        <label for="category">
                            Category
                        </label>

                        <input
                            type="text"
                            id="category"
                            name="category"
                            value="<?= foxify_e($category) ?>"
                            required
                        >

                        <p class="field-help">
                            Use <strong>Uniform</strong> when this product has size-based inventory.
                        </p>
                    </div>

                    <div class="form-group">
                        <label for="organization">
                            Organization
                        </label>

                        <select
                            id="organization"
                            name="organization"
                            required
                        >
                            <?php foreach ($organizationNames as $orgCode => $orgName): ?>
                                <option
                                    value="<?= foxify_e($orgCode) ?>"
                                    <?= $organization === $orgCode ? 'selected' : '' ?>
                                >
                                    <?= foxify_e($orgCode) ?> — <?= foxify_e($orgName) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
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

                </div>

            </section>

            <section class="form-section">

                <h2 class="form-section-title">
                    Inventory
                </h2>

                <p class="form-section-description">
                    Regular products use one stock quantity. Uniforms use individual size inventory.
                </p>

                <div
                    id="regular-stock"
                    class="form-group regular-stock <?= $isUniform ? 'hidden' : '' ?>"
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
                        value="<?= (int) $stockQuantity ?>"
                    >
                </div>

                <div
                    id="variant-panel"
                    class="variant-panel <?= $isUniform ? 'visible' : '' ?>"
                >

                    <strong class="form-section-title">
                        Uniform Size Inventory
                    </strong>

                    <p class="form-section-description">
                        Set the available quantity for each size.
                    </p>

                    <div class="variant-grid">

                        <?php foreach ($sizes as $size): ?>

                            <div class="variant-item">

                                <label for="variant_<?= foxify_e($size) ?>">
                                    Size <?= foxify_e($size) ?>
                                </label>

                                <input
                                    type="number"
                                    id="variant_<?= foxify_e($size) ?>"
                                    name="variants[<?= foxify_e($size) ?>]"
                                    min="0"
                                    step="1"
                                    value="<?= (int) $variantStocks[$size] ?>"
                                >

                            </div>

                        <?php endforeach; ?>

                    </div>

                </div>

            </section>

            <section class="form-section">

                <h2 class="form-section-title">
                    Product Image
                </h2>

                <p class="form-section-description">
                    Replace the current image or leave this field empty to keep it.
                </p>

                <?php if ($currentImage !== null && $currentImage !== ''): ?>

                    <div class="current-image">

                        <div class="current-image-preview">
                            <img
                                src="../images/products/<?= foxify_e(basename($currentImage)) ?>"
                                alt="<?= foxify_e($productName) ?>"
                            >
                        </div>

                        <div class="current-image-info">
                            <strong>Current Image</strong>
                            <span>
                                <?= foxify_e(basename($currentImage)) ?>
                            </span>
                        </div>

                    </div>

                <?php else: ?>

                    <div class="current-image">
                        <div class="current-image-info">
                            <strong>No image currently assigned</strong>
                            <span>
                                Upload a JPG, PNG, or WEBP image below.
                            </span>
                        </div>
                    </div>

                <?php endif; ?>

                <div class="form-group">

                    <label for="image">
                        Replace Image
                    </label>

                    <input
                        type="file"
                        id="image"
                        name="image"
                        accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                    >

                    <p class="field-help">
                        Optional. Maximum 5 MB. JPG, PNG, and WEBP only.
                    </p>

                </div>

            </section>

            <div class="form-actions">

                <a
                    href="products.php"
                    class="secondary-button"
                >
                    Cancel
                </a>

                <button
                    type="submit"
                    class="primary-button"
                >
                    Save Changes
                </button>

            </div>

        </form>

    </div>

</main>

<script>
document.addEventListener('DOMContentLoaded', function () {

    const categoryInput = document.getElementById('category');
    const regularStock = document.getElementById('regular-stock');
    const variantPanel = document.getElementById('variant-panel');

    function updateInventoryMode() {
        const isUniform =
            categoryInput.value.trim().toLowerCase() === 'uniform';

        if (isUniform) {
            regularStock.classList.add('hidden');
            variantPanel.classList.add('visible');
        } else {
            regularStock.classList.remove('hidden');
            variantPanel.classList.remove('visible');
        }
    }

    categoryInput.addEventListener('input', updateInventoryMode);

    updateInventoryMode();
});
</script>

</body>
</html>