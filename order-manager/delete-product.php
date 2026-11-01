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

/*
|--------------------------------------------------------------------------
| POST only
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    foxify_redirect('products.php');
}

/*
|--------------------------------------------------------------------------
| CSRF protection
|--------------------------------------------------------------------------
*/
if (!foxify_csrf_valid($_POST['csrf_token'] ?? '')) {
    $_SESSION['flash_error'] =
        'Invalid security token. Please try again.';

    foxify_redirect('products.php');
}

/*
|--------------------------------------------------------------------------
| Validate product ID
|--------------------------------------------------------------------------
*/
$productId = filter_var(
    $_POST['id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($productId === false) {
    $_SESSION['flash_error'] = 'Invalid product.';
    foxify_redirect('products.php');
}

try {
    /*
    |--------------------------------------------------------------------------
    | Load product before deletion
    |--------------------------------------------------------------------------
    */
    $productStatement = $pdo->prepare(
        "SELECT id, product_name, image
         FROM foxify_products
         WHERE id = :id
         LIMIT 1"
    );

    $productStatement->execute([
        'id' => $productId,
    ]);

    $product = $productStatement->fetch();

    if (!$product) {
        $_SESSION['flash_error'] = 'Product not found.';
        foxify_redirect('products.php');
    }

    $productName = (string) $product['product_name'];
    $oldImage = !empty($product['image'])
        ? (string) $product['image']
        : null;

    /*
    |--------------------------------------------------------------------------
    | Delete product
    |--------------------------------------------------------------------------
    |
    | Existing foreign keys handle related records:
    |
    | product variants -> CASCADE
    | cart items       -> CASCADE
    | order items      -> SET NULL
    |
    | Historical orders therefore remain intact.
    |
    */
    $pdo->beginTransaction();

    $deleteStatement = $pdo->prepare(
        "DELETE FROM foxify_products
         WHERE id = :id
         LIMIT 1"
    );

    $deleteStatement->execute([
        'id' => $productId,
    ]);

    if ($deleteStatement->rowCount() !== 1) {
        throw new RuntimeException(
            'Product could not be deleted.'
        );
    }

    $pdo->commit();

    /*
    |--------------------------------------------------------------------------
    | Delete physical image only after successful DB deletion
    |--------------------------------------------------------------------------
    */
    if ($oldImage !== null) {
        $imagePath =
            __DIR__ . '/../images/products/' . basename($oldImage);

        if (is_file($imagePath)) {
            @unlink($imagePath);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Success
    |--------------------------------------------------------------------------
    */
    $_SESSION['flash_success'] =
        'Product "' . $productName . '" deleted successfully.';

    foxify_redirect('products.php');

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'FOXIFY delete product error: '
        . $e->getMessage()
        . ' | Product ID: '
        . $productId
    );

    $_SESSION['flash_error'] =
        'The product could not be deleted. Please try again.';

    foxify_redirect('products.php');
}
?>