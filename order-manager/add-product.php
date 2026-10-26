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

$errors = [];

$productName = '';
$description = '';
$price = '';
$category = '';
$organization = $user['preferred_org'] ?? '';
$stockQuantity = '0';
$status = 'available';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!foxify_csrf_valid($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid security token. Please try again.';
    }

    $productName = trim($_POST['product_name'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $price = trim($_POST['price'] ?? '');
    $category = trim($_POST['category'] ?? '');
    $organization = $_POST['organization'] ?? '';
    $stockQuantity = trim($_POST['stock_quantity'] ?? '0');
    $status = $_POST['status'] ?? 'available';

    if ($productName === '') {
        $errors[] = 'Product name is required.';
    }

    if ($price === '' || !is_numeric($price) || (float) $price < 0) {
        $errors[] = 'Price must be a valid number greater than or equal to 0.';
    }

    if ($category === '') {
        $errors[] = 'Category is required.';
    }

    if (!in_array($organization, ['CSS', 'FITS', 'AIMS'], true)) {
        $errors[] = 'Please select a valid organization.';
    }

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

    if (!in_array($status, ['available', 'unavailable'], true)) {
        $errors[] = 'Please select a valid product status.';
    }

    /*
     * IMAGE
     */
    $imageName = null;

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
     * SAVE IMAGE
     */
    $uploadDirectory = __DIR__ . '/../images/products/';

    if (!$errors && $imageName !== null) {

        if (!is_dir($uploadDirectory)) {
            mkdir($uploadDirectory, 0755, true);
        }

        $imagePath = $uploadDirectory . $imageName;

        if (
            !move_uploaded_file(
                $_FILES['product_image']['tmp_name'],
                $imagePath
            )
        ) {
            $errors[] = 'The product image could not be saved.';
        }
    }

    /*
     * SAVE PRODUCT
     */
    if (!$errors) {

        try {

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
                'description' => $description !== '' ? $description : null,
                'price' => number_format((float) $price, 2, '.', ''),
                'category' => $category,
                'organization' => $organization,
                'image' => $imageName,
                'stock_quantity' => (int) $stockQuantity,
                'status' => $status,
            ]);

            $_SESSION['product_success'] = 'Product added successfully.';

            foxify_redirect('products.php');

        } catch (PDOException $exception) {

            if ($imageName !== null) {
                $savedImagePath = $uploadDirectory . $imageName;

                if (is_file($savedImagePath)) {
                    unlink($savedImagePath);
                }
            }

            $errors[] = 'The product could not be saved.';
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
/* FOXIFY - ADD PRODUCT PAGE */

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

            <?php if ($errors): ?>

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
                        value="<?= foxify_e($category) ?>"
                        required
                    >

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


                <div class="form-group">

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
                        required
                    >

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


                <!-- NEW: PRODUCT IMAGE -->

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

</body>

</html>