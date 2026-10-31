
<?php

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/auth.php';

$user = foxify_require_active_user(
    $pdo,
    '../login/login.php'
);

/*
|--------------------------------------------------------------------------
| ORDER MANAGER PERMISSION
|--------------------------------------------------------------------------
*/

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

/*
|--------------------------------------------------------------------------
| INITIAL VALUES
|--------------------------------------------------------------------------
*/

$errors = [];

$productName = '';
$description = '';
$price = '';
$category = '';
$organization = $user['preferred_org'] ?? '';
$stockQuantity = '0';
$status = 'available';

$sizes = ['S', 'M', 'L', 'XL', 'XXL'];

$variantStocks = [
    'S' => '0',
    'M' => '0',
    'L' => '0',
    'XL' => '0',
    'XXL' => '0',
];

$isUniform = false;

/*
|--------------------------------------------------------------------------
| FORM SUBMISSION
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    /*
    | CSRF VALIDATION
    */

    if (!foxify_csrf_valid($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid security token. Please try again.';
    }

    /*
    | GET FORM VALUES
    */

    $productName = trim($_POST['product_name'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $price = trim($_POST['price'] ?? '');
    $category = trim($_POST['category'] ?? '');
    $organization = trim($_POST['organization'] ?? '');
    $stockQuantity = trim($_POST['stock_quantity'] ?? '0');
    $status = trim($_POST['status'] ?? 'available');

    $isUniform = strtolower($category) === 'uniform';

    /*
    | GET SIZE STOCK VALUES
    */

    $submittedVariants = $_POST['variants'] ?? [];

    foreach ($sizes as $size) {
        $variantStocks[$size] = trim(
            (string) ($submittedVariants[$size] ?? '0')
        );
    }

    /*
    | VALIDATE PRODUCT INFORMATION
    */

    if ($productName === '') {
        $errors[] = 'Product name is required.';
    }

    if (
        $price === '' ||
        !is_numeric($price) ||
        (float) $price < 0
    ) {
        $errors[] = 'Price must be a valid number greater than or equal to 0.';
    }

    if ($category === '') {
        $errors[] = 'Category is required.';
    }

    if (!in_array($organization, ['CSS', 'FITS', 'AIMS'], true)) {
        $errors[] = 'Please select a valid organization.';
    }

    if (!in_array($status, ['available', 'unavailable'], true)) {
        $errors[] = 'Please select a valid product status.';
    }

    /*
    | VALIDATE STOCK
    |
    | Uniforms use individual size stock.
    | Accessories use foxify_products.stock_quantity.
    */

    if ($isUniform) {

        foreach ($sizes as $size) {

            if (
                $variantStocks[$size] === '' ||
                filter_var(
                    $variantStocks[$size],
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 0]]
                ) === false
            ) {
                $errors[] = "Stock for size {$size} must be a whole number of 0 or greater.";
            }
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
            $errors[] = 'Stock quantity must be a whole number greater than or equal to 0.';
        }
    }

    /*
    |--------------------------------------------------------------------------
    | IMAGE VALIDATION
    |--------------------------------------------------------------------------
    */

    $imageName = null;
    $imageWasSaved = false;

    $uploadDirectory = __DIR__ . '/../images/products/';

    if (
        isset($_FILES['product_image']) &&
        $_FILES['product_image']['error'] !== UPLOAD_ERR_NO_FILE
    ) {

        if ($_FILES['product_image']['error'] !== UPLOAD_ERR_OK) {

            $errors[] = 'There was a problem uploading the image.';

        } elseif ($_FILES['product_image']['size'] > 5 * 1024 * 1024) {

            $errors[] = 'Product image must be 5 MB or smaller.';

        } else {

            $allowedTypes = [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
            ];

            $fileInfo = finfo_open(FILEINFO_MIME_TYPE);

            $mimeType = finfo_file(
                $fileInfo,
                $_FILES['product_image']['tmp_name']
            );

            finfo_close($fileInfo);

            if (!isset($allowedTypes[$mimeType])) {

                $errors[] = 'Product image must be JPG, PNG, or WEBP.';

            } else {

                $imageName =
                    'product_' .
                    bin2hex(random_bytes(12)) .
                    '.' .
                    $allowedTypes[$mimeType];
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | SAVE PRODUCT AND VARIANTS
    |--------------------------------------------------------------------------
    */

    if (empty($errors)) {

        try {

            /*
             * Save uploaded image.
             */

            if ($imageName !== null) {

                if (
                    !is_dir($uploadDirectory) &&
                    !mkdir($uploadDirectory, 0755, true)
                ) {
                    throw new RuntimeException(
                        'Could not create the product image directory.'
                    );
                }

                $imagePath = $uploadDirectory . $imageName;

                if (
                    !move_uploaded_file(
                        $_FILES['product_image']['tmp_name'],
                        $imagePath
                    )
                ) {
                    throw new RuntimeException(
                        'The product image could not be saved.'
                    );
                }

                $imageWasSaved = true;
            }

            /*
             * Start database transaction.
             */

            $pdo->beginTransaction();

            /*
             * Uniforms store their inventory in the variants table.
             * Accessories store inventory in foxify_products.
             */

            $mainStock = $isUniform
                ? 0
                : (int) $stockQuantity;

            /*
             * Insert product.
             */

            $statement = $pdo->prepare(
                'INSERT INTO foxify_products
                (
                    product_name,
                    description,
                    price,
                    category,
                    organization,
                    image,
                    stock_quantity,
                    status
                )
                VALUES
                (
                    :product_name,
                    :description,
                    :price,
                    :category,
                    :organization,
                    :image,
                    :stock_quantity,
                    :status
                )'
            );

            $statement->execute([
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
                'image' => $imageName,
                'stock_quantity' => $mainStock,
                'status' => $status,
            ]);

            $productId = (int) $pdo->lastInsertId();

            /*
             * Insert size variants for uniforms.
             */

            if ($isUniform) {

                $variantStatement = $pdo->prepare(
                    'INSERT INTO foxify_product_variants
                    (
                        product_id,
                        size,
                        stock_quantity
                    )
                    VALUES
                    (
                        :product_id,
                        :size,
                        :stock_quantity
                    )'
                );

                foreach ($sizes as $size) {

                    $variantStatement->execute([
                        'product_id' => $productId,
                        'size' => $size,
                        'stock_quantity' => (int) $variantStocks[$size],
                    ]);
                }
            }

            /*
             * Commit database changes.
             */

            $pdo->commit();

            $_SESSION['flash_success'] =
                'Product added successfully.';

            foxify_redirect('products.php');

        } catch (Throwable $exception) {

            /*
             * Roll back database changes if necessary.
             */

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            /*
             * Remove uploaded image if saving failed.
             */

            if ($imageWasSaved && $imageName !== null) {

                $savedImagePath = $uploadDirectory . $imageName;

                if (is_file($savedImagePath)) {
                    unlink($savedImagePath);
                }
            }

            error_log(
                'FOXIFY add product error: ' . $exception->getMessage()
            );

            $errors[] =
                'The product could not be saved. Please try again.';
        }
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

    <title>Add Product | FOXIFY</title>

    <link
        rel="stylesheet"
        href="../shop/shop.css"
    >

    <link
        rel="stylesheet"
        href="order-manager.css"
    >

    <link
        rel="stylesheet"
        href="product.css"
    >

    <style>

        body.order-manager-body {
            min-height: 100vh;
            margin: 0;
            background: #f5efe3;
            color: #171717;
            font-family: Arial, Helvetica, sans-serif;
        }

        body.order-manager-body .shop-page {
            min-height: 100vh;
            padding: 40px 30px 70px;
            box-sizing: border-box;
        }

        body.order-manager-body .shop-container {
            width: 100%;
            max-width: 1100px;
            margin: 0 auto;
        }

        body.order-manager-body .shop-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 25px;
            margin-bottom: 25px;
            padding: 28px 30px;
            box-sizing: border-box;
            background: #fffaf0;
            border: 1px solid rgba(0, 0, 0, 0.12);
            border-radius: 12px;
        }

        body.order-manager-body .shop-header .eyebrow {
            margin: 0 0 8px;
            color: #e87518;
            font-size: 12px;
            font-weight: 800;
            letter-spacing: 1.5px;
        }

        body.order-manager-body .shop-header h1 {
            margin: 4px 0 8px;
            color: #171717;
            font-size: 34px;
            line-height: 1.15;
            font-weight: 800;
        }

        body.order-manager-body .shop-header p:not(.eyebrow) {
            margin: 0;
            color: #666;
            font-size: 14px;
        }

        body.order-manager-body .secondary-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 11px 18px;
            box-sizing: border-box;
            border: 1px solid rgba(0, 0, 0, 0.15);
            border-radius: 7px;
            background: #fffaf0;
            color: #222;
            text-decoration: none;
            font-size: 14px;
            font-weight: 700;
            white-space: nowrap;
        }

        body.order-manager-body .secondary-button:hover {
            background: #eee7da;
        }

        body.order-manager-body .error-message {
            margin-bottom: 20px;
            padding: 15px 18px;
            background: #fff0ed;
            border: 1px solid #e2a39a;
            border-radius: 9px;
            color: #9d2518;
        }

        body.order-manager-body .error-message p {
            margin: 0 0 6px;
        }

        body.order-manager-body .error-message p:last-child {
            margin-bottom: 0;
        }

        body.order-manager-body .auth-form {
            width: 100%;
            max-width: 100%;
            margin: 0;
            padding: 30px;
            box-sizing: border-box;
            background: #fffaf0;
            border: 1px solid rgba(0, 0, 0, 0.12);
            border-radius: 12px;
        }

        body.order-manager-body .auth-form .form-group {
            display: flex;
            flex-direction: column;
            gap: 7px;
            margin-bottom: 20px;
        }

        body.order-manager-body .auth-form label {
            color: #222;
            font-size: 14px;
            font-weight: 700;
        }

        body.order-manager-body .auth-form input,
        body.order-manager-body .auth-form textarea,
        body.order-manager-body .auth-form select {
            width: 100%;
            box-sizing: border-box;
            padding: 12px 14px;
            border: 1px solid #cfc7b8;
            border-radius: 7px;
            background: #fff;
            color: #222;
            font-family: inherit;
            font-size: 14px;
            outline: none;
        }

        body.order-manager-body .auth-form input:focus,
        body.order-manager-body .auth-form textarea:focus,
        body.order-manager-body .auth-form select:focus {
            border-color: #e87518;
            box-shadow: 0 0 0 3px rgba(232, 117, 24, 0.12);
        }

        body.order-manager-body .auth-form textarea {
            min-height: 120px;
            resize: vertical;
        }

        body.order-manager-body .auth-form input[type="file"] {
            padding: 9px;
            background: #faf6ee;
            cursor: pointer;
        }

        body.order-manager-body .auth-form small {
            color: #777;
            font-size: 12px;
        }

        body.order-manager-body .auth-form .primary-button {
            display: block;
            width: 100%;
            padding: 14px 20px;
            border: none;
            border-radius: 7px;
            background: #e87518;
            color: #fff;
            font-family: inherit;
            font-size: 15px;
            font-weight: 800;
            cursor: pointer;
        }

        body.order-manager-body .auth-form .primary-button:hover {
            background: #cf6411;
        }

        .inventory-panel {
            margin-bottom: 22px;
            padding: 20px;
            border: 1px solid #e1d6c5;
            border-radius: 9px;
            background: #faf6ee;
        }

        .inventory-panel h2 {
            margin: 0 0 8px;
            font-size: 18px;
        }

        .inventory-panel > p {
            margin: 0 0 18px;
            color: #666;
            font-size: 13px;
        }

        .variant-grid {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: 12px;
        }

        .variant-grid .form-group {
            margin-bottom: 0 !important;
        }

        .variant-grid label {
            font-size: 13px !important;
        }

        .variant-grid input {
            text-align: center;
        }

        .inventory-note {
            margin-top: 12px !important;
            margin-bottom: 0 !important;
            color: #777;
            font-size: 12px;
        }

        @media (max-width: 700px) {

            body.order-manager-body .shop-page {
                padding: 20px 15px 50px;
            }

            body.order-manager-body .shop-header {
                flex-direction: column;
                align-items: flex-start;
                padding: 22px;
            }

            body.order-manager-body .shop-header h1 {
                font-size: 28px;
            }

            body.order-manager-body .secondary-button {
                width: 100%;
            }

            body.order-manager-body .auth-form {
                padding: 22px;
            }

            .variant-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

    </style>

</head>

<body class="order-manager-body">

    <main class="shop-page">

        <section class="shop-container">

            <div class="shop-header">

                <div>

                    <p class="eyebrow">
                        FOXIFY ORDER MANAGER
                    </p>

                    <h1>
                        Add Product
                    </h1>

                    <p>
                        Create a new product for the FOXIFY shop.
                    </p>

                </div>

                <a
                    href="products.php"
                    class="secondary-button"
                >
                    Back to Products
                </a>

            </div>

            <?php if (!empty($errors)): ?>

                <div class="error-message">

                    <?php foreach ($errors as $error): ?>

                        <p>
                            <?= foxify_e($error) ?>
                        </p>

                    <?php endforeach; ?>

                </div>

            <?php endif; ?>

            <form
                method="POST"
                enctype="multipart/form-data"
                class="auth-form"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= foxify_e(foxify_csrf_token()) ?>"
                >

                <div class="form-group">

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

                <div class="form-group">

                    <label for="description">
                        Description
                    </label>

                    <textarea
                        id="description"
                        name="description"
                        rows="4"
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
                        value="<?= foxify_e($price) ?>"
                        min="0"
                        step="0.01"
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
                        maxlength="100"
                        value="<?= foxify_e($category) ?>"
                        placeholder="Example: Uniform or Lanyard"
                        required
                    >

                    <small>
                        Enter exactly "Uniform" to enable size-based inventory.
                    </small>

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

                        <option
                            value="CSS"
                            <?= $organization === 'CSS' ? 'selected' : '' ?>
                        >
                            CSS
                        </option>

                        <option
                            value="FITS"
                            <?= $organization === 'FITS' ? 'selected' : '' ?>
                        >
                            FITS
                        </option>

                        <option
                            value="AIMS"
                            <?= $organization === 'AIMS' ? 'selected' : '' ?>
                        >
                            AIMS
                        </option>

                    </select>

                </div>

                <!-- ACCESSORY STOCK -->

                <div
                    class="form-group"
                    id="regular-stock-group"
                >

                    <label for="stock_quantity">
                        Stock Quantity
                    </label>

                    <input
                        type="number"
                        id="stock_quantity"
                        name="stock_quantity"
                        value="<?= foxify_e($stockQuantity) ?>"
                        min="0"
                        step="1"
                    >

                    <small>
                        Used for accessories and products without sizes.
                    </small>

                </div>

                <!-- UNIFORM SIZE STOCK -->

                <div
                    class="inventory-panel"
                    id="uniform-stock-panel"
                    hidden
                >

                    <h2>
                        Uniform Size Inventory
                    </h2>

                    <p>
                        Enter the available stock for each uniform size.
                    </p>

                    <div class="variant-grid">

                        <?php foreach ($sizes as $size): ?>

                            <div class="form-group">

                                <label for="variant_<?= foxify_e($size) ?>">
                                    Size <?= foxify_e($size) ?>
                                </label>

                                <input
                                    type="number"
                                    id="variant_<?= foxify_e($size) ?>"
                                    name="variants[<?= foxify_e($size) ?>]"
                                    value="<?= foxify_e($variantStocks[$size]) ?>"
                                    min="0"
                                    step="1"
                                >

                            </div>

                        <?php endforeach; ?>

                    </div>

                    <p class="inventory-note">
                        Each size has its own stock quantity. You can enter 0 for unavailable sizes.
                    </p>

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

                <div class="form-group">

                    <label for="product_image">
                        Product Image
                    </label>

                    <input
                        type="file"
                        id="product_image"
                        name="product_image"
                        accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                    >

                    <small>
                        JPG, PNG, or WEBP. Maximum 5 MB.
                    </small>

                </div>

                <button
                    type="submit"
                    class="primary-button"
                >
                    Add Product
                </button>

            </form>

        </section>

    </main>

    <script>

        const categoryInput = document.getElementById('category');
        const regularStockGroup = document.getElementById('regular-stock-group');
        const uniformStockPanel = document.getElementById('uniform-stock-panel');
        const regularStockInput = document.getElementById('stock_quantity');

        function updateInventoryFields() {

            const isUniform =
                categoryInput.value.trim().toLowerCase() === 'uniform';

            uniformStockPanel.hidden = !isUniform;
            regularStockGroup.hidden = isUniform;

            regularStockInput.required = !isUniform;

            document
                .querySelectorAll('#uniform-stock-panel input')
                .forEach((input) => {
                    input.required = isUniform;
                });
        }

        categoryInput.addEventListener('input', updateInventoryFields);

        updateInventoryFields();

    </script>

</body>

</html>