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

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    foxify_redirect('products.php');
}

if (!foxify_csrf_valid($_POST['csrf_token'] ?? '')) {
    $_SESSION['flash_error'] =
        'Invalid security token. Please try again.';

    foxify_redirect('products.php');
}

$productId = filter_var(
    $_POST['id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($productId === false) {
    $_SESSION['flash_error'] = 'Invalid product.';
    foxify_redirect('products.php');
}

$statement = $pdo->prepare(
    'DELETE FROM foxify_products
     WHERE id = :id
     LIMIT 1'
);

$statement->execute([
    'id' => $productId,
]);

if ($statement->rowCount() === 0) {
    $_SESSION['flash_error'] = 'Product not found.';
    foxify_redirect('products.php');
}

$_SESSION['flash_success'] =
    'Product deleted successfully.';

foxify_redirect('products.php');