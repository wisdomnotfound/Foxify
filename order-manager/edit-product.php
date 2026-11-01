<?php

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/auth.php';

$loginPath = '../login.php';

/*
|--------------------------------------------------------------------------
| Authentication
|--------------------------------------------------------------------------
*/

$user = foxify_require_active_user($pdo, $loginPath);

/*
|--------------------------------------------------------------------------
| Order Manager Permission
|--------------------------------------------------------------------------
*/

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

/*
|--------------------------------------------------------------------------
| Product ID
|--------------------------------------------------------------------------
*/

$productId = filter_input(
    INPUT_GET,
    'id',
    FILTER_VALIDATE_INT
);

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
| Load Product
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
| Load Uniform Variants
|--------------------------------------------------------------------------
*/

$variantStmt = $pdo->prepare("
    SELECT
        id,
        size,
        stock_quantity
    FROM foxify_product_variants
    WHERE product_id = :product_id
    ORDER BY
        FIELD(size, 'S', 'M', 'L', 'XL', 'XXL'),
        id ASC
");

$variantStmt->execute([
    ':product_id' => $productId,
]);

$variants = $variantStmt->fetchAll();

$existingVariants = [];

foreach ($variants as $variant) {
    $existingVariants[$variant['size']] =
        (int) $variant['stock_quantity'];
}

$hasVariants = !empty($existingVariants);

$sizes = [
    'S',
    'M',
    'L',
    'XL',
    'XXL',
];

/*
|--------------------------------------------------------------------------
| Form Defaults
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
    $variantStocks[$size] =
        $existingVariants[$size] ?? 0;
}

$errorMessage = '';

/*
|--------------------------------------------------------------------------
| Update Product
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    /*
    |--------------------------------------------------------------------------
    | CSRF
    |--------------------------------------------------------------------------
    */

    if (!foxify_csrf_valid($_POST['csrf_token'] ?? '')) {

        $errorMessage =
            'Your session expired. Please refresh the page and try again.';

    } else {

        /*
        |--------------------------------------------------------------------------
        | Collect Form Data
        |--------------------------------------------------------------------------
        */

        $productName = trim(
            (string) ($_POST['product_name'] ?? '')
        );

        $description = trim(
            (string) ($_POST['description'] ?? '')
        );

        $price = trim(
            (string) ($_POST['price'] ?? '')
        );

        $category = trim(
            (string) ($_POST['category'] ?? '')
        );

        $organization = strtoupper(
            trim(
                (string) ($_POST['organization'] ?? '')
            )
        );

        $status = trim(
            (string) ($_POST['status'] ?? '')
        );

        $stockQuantityInput = trim(
            (string) ($_POST['stock_quantity'] ?? '0')
        );

        $isUniform =
            strtolower($category) === 'uniform';

        /*
        |--------------------------------------------------------------------------
        | Basic Validation
        |--------------------------------------------------------------------------
        */

        if ($productName === '') {

            $errorMessage =
                'Product name is required.';

        } elseif (mb_strlen($productName) > 150) {

            $errorMessage =
                'Product name must not exceed 150 characters.';

        } elseif (
            $price === '' ||
            !is_numeric($price) ||
            (float) $price < 0
        ) {

            $errorMessage =
                'Please enter a valid price.';

        } elseif ($category === '') {

            $errorMessage =
                'Category is required.';

        } elseif (
            !in_array(
                $organization,
                ['CSS', 'FITS', 'AIMS'],
                true
            )
        ) {

            $errorMessage =
                'Please select a valid organization.';

        } elseif (
            !in_array(
                $status,
                ['available', 'unavailable'],
                true
            )
        ) {

            $errorMessage =
                'Please select a valid product status.';
        }

        /*
        |--------------------------------------------------------------------------
        | Regular Product Stock
        |--------------------------------------------------------------------------
        */

        if (
            $errorMessage === '' &&
            !$isUniform
        ) {

            if (
                $stockQuantityInput === '' ||
                filter_var(
                    $stockQuantityInput,
                    FILTER_VALIDATE_INT
                ) === false ||
                (int) $stockQuantityInput < 0
            ) {

                $errorMessage =
                    'Stock quantity must be a whole number of 0 or greater.';

            } else {

                $stockQuantity =
                    (int) $stockQuantityInput;
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Uniform Variant Stock
        |--------------------------------------------------------------------------
        */

        if (
            $errorMessage === '' &&
            $isUniform
        ) {

            $postedVariants =
                $_POST['variants'] ?? [];

            if (!is_array($postedVariants)) {
                $postedVariants = [];
            }

            foreach ($sizes as $size) {

                $value = trim(
                    (string) (
                        $postedVariants[$size] ?? ''
                    )
                );

                if (
                    $value === '' ||
                    filter_var(
                        $value,
                        FILTER_VALIDATE_INT
                    ) === false ||
                    (int) $value < 0
                ) {

                    $errorMessage =
                        "Stock quantity for size {$size} must be a whole number of 0 or greater.";

                    break;
                }

                $variantStocks[$size] =
                    (int) $value;
            }

            $stockQuantity = 0;
        }

        /*
        |--------------------------------------------------------------------------
        | Image Upload
        |--------------------------------------------------------------------------
        */

        $newImageFilename = null;
        $newImagePath = null;

        if (
            $errorMessage === '' &&
            isset($_FILES['image']) &&
            (
                $_FILES['image']['error'] ??
                UPLOAD_ERR_NO_FILE
            ) !== UPLOAD_ERR_NO_FILE
        ) {

            $uploadError =
                (int) (
                    $_FILES['image']['error'] ??
                    UPLOAD_ERR_NO_FILE
                );

            if ($uploadError !== UPLOAD_ERR_OK) {

                $uploadMessages = [

                    UPLOAD_ERR_INI_SIZE =>
                        'The uploaded image is too large.',

                    UPLOAD_ERR_FORM_SIZE =>
                        'The uploaded image is too large.',

                    UPLOAD_ERR_PARTIAL =>
                        'The image upload was incomplete.',

                    UPLOAD_ERR_NO_TMP_DIR =>
                        'The server is missing its temporary upload directory.',

                    UPLOAD_ERR_CANT_WRITE =>
                        'The server could not save the uploaded image.',

                    UPLOAD_ERR_EXTENSION =>
                        'The image upload was blocked by the server.',
                ];

                $errorMessage =
                    $uploadMessages[$uploadError]
                    ?? 'The image could not be uploaded.';

            } else {

                $imageFile =
                    $_FILES['image'];

                if (
                    ($imageFile['size'] ?? 0)
                    > 5 * 1024 * 1024
                ) {

                    $errorMessage =
                        'Image must be 5 MB or smaller.';

                } elseif (
                    !is_uploaded_file(
                        $imageFile['tmp_name']
                    )
                ) {

                    $errorMessage =
                        'Invalid image upload.';

                } else {

                    $finfo =
                        new finfo(FILEINFO_MIME_TYPE);

                    $mime =
                        $finfo->file(
                            $imageFile['tmp_name']
                        );

                    $extension =
                        product_image_extension($mime);

                    if ($extension === '') {

                        $errorMessage =
                            'Only JPG, PNG, and WEBP images are allowed.';

                    } else {

                        $uploadDirectory =
                            __DIR__ .
                            '/../images/products';

                        if (!is_dir($uploadDirectory)) {

                            if (
                                !mkdir(
                                    $uploadDirectory,
                                    0755,
                                    true
                                ) &&
                                !is_dir($uploadDirectory)
                            ) {

                                $errorMessage =
                                    'The product image directory could not be created.';
                            }
                        }

                        if ($errorMessage === '') {

                            $newImageFilename =
                                'product_' .
                                bin2hex(
                                    random_bytes(12)
                                ) .
                                '.' .
                                $extension;

                            $newImagePath =
                                $uploadDirectory .
                                DIRECTORY_SEPARATOR .
                                $newImageFilename;

                            if (
                                !move_uploaded_file(
                                    $imageFile['tmp_name'],
                                    $newImagePath
                                )
                            ) {

                                $errorMessage =
                                    'The new product image could not be saved.';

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
        | Database Update
        |--------------------------------------------------------------------------
        */

        if ($errorMessage === '') {

            $oldImageFilename =
                $currentImage;

            try {

                $pdo->beginTransaction();

                $finalImage =
                    $newImageFilename ??
                    $currentImage;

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

                    ':product_name' =>
                        $productName,

                    ':description' =>
                        $description !== ''
                            ? $description
                            : null,

                    ':price' =>
                        number_format(
                            (float) $price,
                            2,
                            '.',
                            ''
                        ),

                    ':category' =>
                        $category,

                    ':organization' =>
                        $organization,

                    ':image' =>
                        $finalImage,

                    ':stock_quantity' =>
                        $isUniform
                            ? 0
                            : $stockQuantity,

                    ':status' =>
                        $status,

                    ':id' =>
                        $productId,
                ]);

                /*
                |--------------------------------------------------------------------------
                | Uniform Variants
                |--------------------------------------------------------------------------
                */

                if ($isUniform) {

                    $variantUpsert = $pdo->prepare("
                        INSERT INTO foxify_product_variants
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
                            )
                        ON DUPLICATE KEY UPDATE
                            stock_quantity =
                                VALUES(stock_quantity),
                            updated_at =
                                CURRENT_TIMESTAMP
                    ");

                    foreach ($sizes as $size) {

                        $variantUpsert->execute([

                            ':product_id' =>
                                $productId,

                            ':size' =>
                                $size,

                            ':stock_quantity' =>
                                $variantStocks[$size],
                        ]);
                    }

                } else {

                    $deleteVariants = $pdo->prepare("
                        DELETE FROM foxify_product_variants
                        WHERE product_id = :product_id
                    ");

                    $deleteVariants->execute([
                        ':product_id' =>
                            $productId,
                    ]);
                }

                $pdo->commit();

                /*
                |--------------------------------------------------------------------------
                | Delete Old Physical Image
                |--------------------------------------------------------------------------
                */

                if (
                    $newImageFilename !== null &&
                    $oldImageFilename !== null &&
                    $oldImageFilename !== '' &&
                    $oldImageFilename !== $newImageFilename
                ) {

                    $oldImagePath =
                        __DIR__ .
                        '/../images/products/' .
                        basename(
                            $oldImageFilename
                        );

                    if (is_file($oldImagePath)) {
                        @unlink($oldImagePath);
                    }
                }

                $_SESSION['order_manager_success'] =
                    'Product updated successfully.';

                product_edit_redirect(
                    'products.php'
                );

            } catch (Throwable $e) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                if (
                    $newImagePath !== null &&
                    is_file($newImagePath)
                ) {

                    @unlink($newImagePath);
                }

                error_log(
                    'FOXIFY product edit error: ' .
                    $e->getMessage()
                );

                $errorMessage =
                    'The product could not be updated. Please try again.';
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| Refresh Uniform State
|--------------------------------------------------------------------------
*/

$isUniform =
    strtolower($category) === 'uniform';

/*
|--------------------------------------------------------------------------
| CSRF
|--------------------------------------------------------------------------
*/

$csrfToken =
    foxify_csrf_token();

?>
<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>FOXIFY — Edit Product</title>

    <link
        rel="stylesheet"
        href="css/order-manager-orders.css?v=1000"
    >

</head>

<body class="shop-body order-manager-body edit-product-body">

<header class="shop-header">

    <div class="shop-header-inner">

        <a
            href="index.php"
            class="shop-brand"
        >

            <span class="shop-brand-mark">
                F
            </span>

            <span class="shop-brand-name">
                FOXIFY
            </span>

            <span class="shop-brand-divider"></span>

            <span class="shop-brand-section">
                ORDER MANAGER
            </span>

        </a>

        <nav class="order-manager-nav">

            <a href="index.php">
                Dashboard
            </a>

            <a href="orders.php">
                Orders
            </a>

            <a
                href="products.php"
                class="active"
            >
                Products
            </a>

        </nav>

        <form
            action="../logout.php"
            method="POST"
        >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= foxify_e($csrfToken) ?>"
            >

            <button
                type="submit"
                class="shop-logout-button"
            >
                LOGOUT
            </button>

        </form>

    </div>

</header>

<main class="edit-product-page">

    <div class="edit-product-container">

        <div class="edit-product-heading">

            <div>

                <p class="edit-product-eyebrow">
                    FOXIFY / ORDER MANAGER
                </p>

                <h1>
                    EDIT PRODUCT
                </h1>

                <p>
                    Update product information, inventory,
                    variants, and imagery.
                </p>

            </div>

            <a
                href="products.php"
                class="edit-product-back"
            >
                ← BACK TO PRODUCTS
            </a>

        </div>

        <?php if ($errorMessage !== ''): ?>

            <div class="edit-product-error">

                <?= foxify_e($errorMessage) ?>

            </div>

        <?php endif; ?>

        <form
            action="edit-product.php?id=<?= (int) $productId ?>"
            method="POST"
            enctype="multipart/form-data"
            class="edit-product-form-card"
        >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= foxify_e($csrfToken) ?>"
            >

            <section class="edit-product-section">

                <div class="edit-product-section-heading">

                    <p>
                        01 / PRODUCT
                    </p>

                    <h2>
                        Product Information
                    </h2>

                    <span>
                        Basic information displayed throughout
                        the FOXIFY store.
                    </span>

                </div>

                <div class="edit-product-grid">

                    <div class="edit-product-field edit-product-full">

                        <label for="product_name">
                            PRODUCT NAME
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

                    <div class="edit-product-field edit-product-full">

                        <label for="description">
                            DESCRIPTION
                        </label>

                        <textarea
                            id="description"
                            name="description"
                            rows="5"
                            placeholder="Describe the product..."
                        ><?= foxify_e($description) ?></textarea>

                    </div>

                    <div class="edit-product-field">

                        <label for="price">
                            PRICE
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

                    <div class="edit-product-field">

                        <label for="category">
                            CATEGORY
                        </label>

                        <input
                            type="text"
                            id="category"
                            name="category"
                            value="<?= foxify_e($category) ?>"
                            required
                        >

                        <small>
                            Use <strong>Uniform</strong>
                            for size-based inventory.
                        </small>

                    </div>

                    <div class="edit-product-field">

                        <label for="organization">
                            ORGANIZATION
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

                        </select>

                    </div>

                    <div class="edit-product-field">

                        <label for="status">
                            STATUS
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

                </div>

            </section>

            <section class="edit-product-section">

                <div class="edit-product-section-heading">

                    <p>
                        02 / INVENTORY
                    </p>

                    <h2>
                        Inventory
                    </h2>

                    <span>
                        Regular products use one quantity.
                        Uniforms use individual size inventory.
                    </span>

                </div>

                <div
                    id="regular-stock"
                    class="edit-product-field
                        edit-product-regular-stock
                        <?= $isUniform ? 'hidden' : '' ?>"
                >

                    <label for="stock_quantity">
                        STOCK QUANTITY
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
                    class="edit-product-variant-panel
                        <?= $isUniform ? 'visible' : '' ?>"
                >

                    <div class="edit-product-variant-heading">

                        <p>
                            UNIFORM INVENTORY
                        </p>

                        <h3>
                            Size Stock
                        </h3>

                    </div>

                    <div class="edit-product-variant-grid">

                        <?php foreach ($sizes as $size): ?>

                            <div class="edit-product-variant">

                                <label
                                    for="variant_<?= foxify_e($size) ?>"
                                >
                                    <?= foxify_e($size) ?>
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

            <section class="edit-product-section">

                <div class="edit-product-section-heading">

                    <p>
                        03 / IMAGE
                    </p>

                    <h2>
                        Product Image
                    </h2>

                    <span>
                        Replace the current product image.
                    </span>

                </div>

                <?php if (
                    $currentImage !== null &&
                    $currentImage !== ''
                ): ?>

                    <div class="edit-product-current-image">

                        <div class="edit-product-image-preview">

                            <img
                                src="../images/products/<?= foxify_e(
                                    basename($currentImage)
                                ) ?>"
                                alt="<?= foxify_e($productName) ?>"
                            >

                        </div>

                        <div class="edit-product-image-info">

                            <span>
                                CURRENT IMAGE
                            </span>

                            <strong>
                                <?= foxify_e(
                                    basename($currentImage)
                                ) ?>
                            </strong>

                        </div>

                    </div>

                <?php else: ?>

                    <div class="edit-product-no-image">

                        NO CURRENT IMAGE

                    </div>

                <?php endif; ?>

                <div class="edit-product-field">

                    <label for="image">
                        REPLACE IMAGE
                    </label>

                    <input
                        type="file"
                        id="image"
                        name="image"
                        accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                    >

                    <small>
                        Optional. Maximum 5 MB.
                        JPG, PNG, and WEBP only.
                    </small>

                </div>

            </section>

            <div class="edit-product-actions">

                <a
                    href="products.php"
                    class="edit-product-cancel"
                >
                    CANCEL
                </a>

                <button
                    type="submit"
                    class="edit-product-save"
                >
                    SAVE CHANGES
                </button>

            </div>

        </form>

    </div>

</main>

<script>

document.addEventListener(
    'DOMContentLoaded',
    function () {

        const categoryInput =
            document.getElementById('category');

        const regularStock =
            document.getElementById('regular-stock');

        const variantPanel =
            document.getElementById('variant-panel');

        function updateInventoryMode() {

            const isUniform =
                categoryInput.value
                    .trim()
                    .toLowerCase() === 'uniform';

            if (isUniform) {

                regularStock.classList.add('hidden');

                variantPanel.classList.add('visible');

            } else {

                regularStock.classList.remove('hidden');

                variantPanel.classList.remove('visible');

            }

        }

        categoryInput.addEventListener(
            'input',
            updateInventoryMode
        );

        categoryInput.addEventListener(
            'change',
            updateInventoryMode
        );

        updateInventoryMode();

    }

);

</script>

</body>
</html>