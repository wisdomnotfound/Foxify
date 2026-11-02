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
    |--------------------------------------------------------------------------
    | CSRF VALIDATION
    |--------------------------------------------------------------------------
    */

    if (!foxify_csrf_valid($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid security token. Please try again.';
    }

    /*
    |--------------------------------------------------------------------------
    | GET FORM VALUES
    |--------------------------------------------------------------------------
    */

    $productName = trim($_POST['product_name'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $price = trim($_POST['price'] ?? '');
    $category = trim($_POST['category'] ?? '');
    $organization = trim($_POST['organization'] ?? '');
    $stockQuantity = trim($_POST['stock_quantity'] ?? '0');
    $status = trim($_POST['status'] ?? 'available');
    
$isUniform = in_array(
    strtolower(trim($category)),
    ['uniform', 'intrams'],
    true
);

    /*
    |--------------------------------------------------------------------------
    | GET SIZE STOCK VALUES
    |--------------------------------------------------------------------------
    */

    $submittedVariants = $_POST['variants'] ?? [];

    foreach ($sizes as $size) {
        $variantStocks[$size] = trim(
            (string) ($submittedVariants[$size] ?? '0')
        );
    }

    /*
    |--------------------------------------------------------------------------
    | VALIDATE PRODUCT INFORMATION
    |--------------------------------------------------------------------------
    */

    if ($productName === '') {
        $errors[] = 'Product name is required.';
    }

    if (
        $price === '' ||
        !is_numeric($price) ||
        (float) $price < 0
    ) {
        $errors[] =
            'Price must be a valid number greater than or equal to 0.';
    }

    if ($category === '') {
        $errors[] = 'Category is required.';
    }

    if (!in_array($organization, ['CSS', 'FITS', 'AIMS', 'CITE'], true)) {
        $errors[] = 'Please select a valid organization.';
    }

    if (!in_array($status, ['available', 'unavailable'], true)) {
        $errors[] = 'Please select a valid product status.';
    }

    /*
    |--------------------------------------------------------------------------
    | VALIDATE STOCK
    |
    | Uniforms use individual size stock.
    | Accessories use foxify_products.stock_quantity.
    |--------------------------------------------------------------------------
    */

    if ($isUniform) {

        foreach ($sizes as $size) {

            if (
                $variantStocks[$size] === '' ||
                filter_var(
                    $variantStocks[$size],
                    FILTER_VALIDATE_INT,
                    [
                        'options' => [
                            'min_range' => 0,
                        ],
                    ]
                ) === false
            ) {
                $errors[] =
                    "Stock for size {$size} must be a whole number of 0 or greater.";
            }
        }

    } else {

        if (
            $stockQuantity === '' ||
            filter_var(
                $stockQuantity,
                FILTER_VALIDATE_INT,
                [
                    'options' => [
                        'min_range' => 0,
                    ],
                ]
            ) === false
        ) {
            $errors[] =
                'Stock quantity must be a whole number greater than or equal to 0.';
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

            $errors[] =
                'There was a problem uploading the image.';

        } elseif (
            $_FILES['product_image']['size'] > 5 * 1024 * 1024
        ) {

            $errors[] =
                'Product image must be 5 MB or smaller.';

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

                $errors[] =
                    'Product image must be JPG, PNG, or WEBP.';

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

                        'stock_quantity' =>
                            (int) $variantStocks[$size],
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

            if (
                $imageWasSaved &&
                $imageName !== null
            ) {

                $savedImagePath =
                    $uploadDirectory . $imageName;

                if (is_file($savedImagePath)) {
                    unlink($savedImagePath);
                }
            }

            error_log(
                'FOXIFY add product error: ' .
                $exception->getMessage()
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

    <!-- Shared storefront reset/base -->
    <link
        rel="stylesheet"
        href="../shop/shop.css"
    >

    <!-- Dedicated Add Product stylesheet -->
    <link
        rel="stylesheet"
        href="css/add-product.css?v=1"
    >

</head>

<body class="order-manager-body add-product-body">

    <main class="add-product-page">

        <section class="add-product-container">

            <!-- =====================================================
                 PAGE HEADER
            ====================================================== -->

            <header class="add-product-header">

                <div class="add-product-heading">

                    <p class="add-product-eyebrow">
                        FOXIFY / ORDER MANAGER
                    </p>

                    <h1>
                        Add Product
                    </h1>

                    <p class="add-product-description">
                        Create a new product for the FOXIFY shop.
                    </p>

                </div>

                <a
                    href="products.php"
                    class="add-product-back"
                >
                    <span aria-hidden="true">←</span>
                    Back to Products
                </a>

            </header>


            <!-- =====================================================
                 ERRORS
            ====================================================== -->

            <?php if (!empty($errors)): ?>

                <div
                    class="add-product-error"
                    role="alert"
                >

                    <div class="add-product-error-title">
                        Unable to add product
                    </div>

                    <div class="add-product-error-list">

                        <?php foreach ($errors as $error): ?>

                            <p>
                                <?= foxify_e($error) ?>
                            </p>

                        <?php endforeach; ?>

                    </div>

                </div>

            <?php endif; ?>


            <!-- =====================================================
                 PRODUCT FORM
            ====================================================== -->

            <form
                method="POST"
                enctype="multipart/form-data"
                class="add-product-form"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= foxify_e(foxify_csrf_token()) ?>"
                >


                <!-- =================================================
                     BASIC INFORMATION
                ================================================== -->

                <section class="add-product-card">

                    <div class="add-product-card-header">

                        <div>

                            <p class="add-product-card-label">
                                01 / PRODUCT
                            </p>

                            <h2>
                                Basic Information
                            </h2>

                        </div>

                    </div>


                    <div class="add-product-field">

                        <label for="product_name">
                            Product Name
                        </label>

                        <input
                            type="text"
                            id="product_name"
                            name="product_name"
                            maxlength="150"
                            value="<?= foxify_e($productName) ?>"
                            placeholder="Enter product name"
                            required
                        >

                    </div>


                    <div class="add-product-field">

                        <label for="description">
                            Description
                        </label>

                        <textarea
                            id="description"
                            name="description"
                            rows="5"
                            placeholder="Describe the product..."
                        ><?= foxify_e($description) ?></textarea>

                    </div>


                    <div class="add-product-grid">

                        <div class="add-product-field">

                            <label for="price">
                                Price
                            </label>

                            <div class="add-product-input-prefix">

                                <span>
                                    ₱
                                </span>

                                <input
                                    type="number"
                                    id="price"
                                    name="price"
                                    value="<?= foxify_e($price) ?>"
                                    min="0"
                                    step="0.01"
                                    placeholder="0.00"
                                    required
                                >

                            </div>

                        </div>


                        <div class="add-product-field">

                            <label for="category">
                                Category
                            </label>

                            <input
                                type="text"
                                id="category"
                                name="category"
                                maxlength="100"
                                value="<?= foxify_e($category) ?>"
                                placeholder="Uniform, Lanyard, etc."
                                required
                            >

                            <small>
                                Enter exactly "Uniform" to enable
                                size-based inventory.
                            </small>

                        </div>

                    </div>

                </section>


                <!-- =================================================
                     ORGANIZATION
                ================================================== -->

                <section class="add-product-card">

                    <div class="add-product-card-header">

                        <div>

                            <p class="add-product-card-label">
                                02 / ORGANIZATION
                            </p>

                            <h2>
                                Merchandise Assignment
                            </h2>

                        </div>

                    </div>


                    <div class="add-product-field">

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
                                <?= $organization === 'CSS'
                                    ? 'selected'
                                    : '' ?>
                            >
                                CSS
                            </option>

                            <option
                                value="FITS"
                                <?= $organization === 'FITS'
                                    ? 'selected'
                                    : '' ?>
                            >
                                FITS
                            </option>

                            <option
                                value="AIMS"
                                <?= $organization === 'AIMS'
                                    ? 'selected'
                                    : '' ?>
                            >
                                AIMS
                            </option>

                             <option
                                value="CITE"
                                <?= $organization === 'CITE'
                                   ? 'selected'
                                   : '' ?>
                            >
                                  CITE
                            </option>
                            

                        </select>

                        <small>
                            The product will appear in the selected
                            organization's storefront.
                        </small>

                    </div>

                </section>


                <!-- =================================================
                     INVENTORY
                ================================================== -->

                <section class="add-product-card">

                    <div class="add-product-card-header">

                        <div>

                            <p class="add-product-card-label">
                                03 / INVENTORY
                            </p>

                            <h2>
                                Stock Management
                            </h2>

                            <p>
                                Choose between general stock or
                                size-based uniform inventory.
                            </p>

                        </div>

                    </div>


                    <!-- ACCESSORY STOCK -->

                    <div
                        class="add-product-field"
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
                            Used for accessories and products
                            without sizes.
                        </small>

                    </div>


                    <!-- UNIFORM SIZE STOCK -->

                    <div
                        class="uniform-stock-panel"
                        id="uniform-stock-panel"
                        hidden
                    >

                        <div class="uniform-stock-header">

                            <div>

                                <p class="uniform-stock-label">
                                    UNIFORM INVENTORY
                                </p>

                                <h3>
                                    Size Stock
                                </h3>

                            </div>

                            <span class="uniform-stock-badge">
                                S / M / L / XL / XXL
                            </span>

                        </div>


                        <p class="uniform-stock-description">
                            Enter the available stock for each
                            uniform size.
                        </p>


                        <div class="variant-grid">

                            <?php foreach ($sizes as $size): ?>

                                <div class="variant-field">

                                    <label
                                        for="variant_<?= foxify_e($size) ?>"
                                    >
                                        <?= foxify_e($size) ?>
                                    </label>

                                    <input
                                        type="number"
                                        id="variant_<?= foxify_e($size) ?>"
                                        name="variants[<?= foxify_e($size) ?>]"
                                        value="<?= foxify_e(
                                            $variantStocks[$size]
                                        ) ?>"
                                        min="0"
                                        step="1"
                                    >

                                </div>

                            <?php endforeach; ?>

                        </div>


                        <p class="inventory-note">
                            Each size has its own stock quantity.
                            Enter 0 for unavailable sizes.
                        </p>

                    </div>

                </section>


                <!-- =================================================
                     STATUS + IMAGE
                ================================================== -->

                <section class="add-product-card">

                    <div class="add-product-card-header">

                        <div>

                            <p class="add-product-card-label">
                                04 / CATALOG
                            </p>

                            <h2>
                                Catalog Settings
                            </h2>

                        </div>

                    </div>


                    <div class="add-product-grid">

                        <div class="add-product-field">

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
                                    <?= $status === 'available'
                                        ? 'selected'
                                        : '' ?>
                                >
                                    Available
                                </option>

                                <option
                                    value="unavailable"
                                    <?= $status === 'unavailable'
                                        ? 'selected'
                                        : '' ?>
                                >
                                    Unavailable
                                </option>

                            </select>

                        </div>


                        <div class="add-product-field">

                            <label for="product_image">
                                Product Image
                            </label>

                            <input
                                type="file"
                                id="product_image"
                                name="product_image"
                                accept="
                                    .jpg,
                                    .jpeg,
                                    .png,
                                    .webp,
                                    image/jpeg,
                                    image/png,
                                    image/webp
                                "
                            >

                            <small>
                                JPG, PNG, or WEBP. Maximum 5 MB.
                            </small>

                        </div>

                    </div>

                </section>


                <!-- =================================================
                     SUBMIT
                ================================================== -->

                <div class="add-product-actions">

                    <a
                        href="products.php"
                        class="add-product-cancel"
                    >
                        Cancel
                    </a>

                    <button
                        type="submit"
                        class="add-product-submit"
                    >
                        Add Product
                        <span aria-hidden="true">→</span>
                    </button>

                </div>

            </form>

        </section>

    </main>


    <!-- =========================================================
         INVENTORY JAVASCRIPT
    ========================================================== -->

    <script>

        const categoryInput =
            document.getElementById('category');

        const regularStockGroup =
            document.getElementById('regular-stock-group');

        const uniformStockPanel =
            document.getElementById('uniform-stock-panel');

        const regularStockInput =
            document.getElementById('stock_quantity');

        function updateInventoryFields() {

           const isUniform = ['uniform', 'intrams'].includes(
    categoryInput.value.trim().toLowerCase()
);

uniformStockPanel.hidden = !isUniform;
regularStockGroup.hidden = isUniform;

            regularStockInput.required = !isUniform;

            document
                .querySelectorAll(
                    '#uniform-stock-panel input'
                )
                .forEach((input) => {

                    input.required = isUniform;

                });
        }

        categoryInput.addEventListener(
            'input',
            updateInventoryFields
        );

        updateInventoryFields();

    </script>

</body>

</html>