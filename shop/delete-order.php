<?php

/*
|--------------------------------------------------------------------------
| FOXIFY - DELETE STUDENT ORDER
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/auth.php';

/*
|--------------------------------------------------------------------------
| REQUIRE AN ACTIVE ACCOUNT
|--------------------------------------------------------------------------
*/

$user = foxify_require_active_user(
    $pdo,
    '../login/login.php'
);

/*
|--------------------------------------------------------------------------
| POST ONLY
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    foxify_redirect('index.php?section=orders');
}

/*
|--------------------------------------------------------------------------
| CSRF PROTECTION
|--------------------------------------------------------------------------
*/

if (!foxify_csrf_valid($_POST['csrf_token'] ?? '')) {
    $_SESSION['shop_flash'] = [
        'type' => 'error',
        'message' => 'Invalid security token. Please try again.',
    ];

    foxify_redirect('index.php?section=orders');
}

/*
|--------------------------------------------------------------------------
| VALIDATE ORDER ID
|--------------------------------------------------------------------------
*/

$orderId = filter_var(
    $_POST['order_id'] ?? null,
    FILTER_VALIDATE_INT,
    [
        'options' => [
            'min_range' => 1,
        ],
    ]
);

if ($orderId === false) {
    $_SESSION['shop_flash'] = [
        'type' => 'error',
        'message' => 'Invalid order.',
    ];

    foxify_redirect('index.php?section=orders');
}

/*
|--------------------------------------------------------------------------
| LOAD THE STUDENT'S ORDER
|--------------------------------------------------------------------------
|
| The user_id condition is important.
| A student can only delete their own order.
|
|--------------------------------------------------------------------------
*/

$orderStatement = $pdo->prepare(
    "SELECT
        id,
        order_number,
        order_status
     FROM foxify_orders
     WHERE id = :order_id
       AND user_id = :user_id
     LIMIT 1"
);

$orderStatement->execute([
    'order_id' => $orderId,
    'user_id' => (int) $user['id'],
]);

$order = $orderStatement->fetch();

/*
|--------------------------------------------------------------------------
| ORDER NOT FOUND
|--------------------------------------------------------------------------
*/

if (!$order) {
    $_SESSION['shop_flash'] = [
        'type' => 'error',
        'message' => 'Order not found.',
    ];

    foxify_redirect('index.php?section=orders');
}

/*
|--------------------------------------------------------------------------
| ONLY ALLOW DELETING COMPLETED/CANCELLED ORDERS
|--------------------------------------------------------------------------
*/

$allowedStatuses = [
    'collected',
    'cancelled',
];

if (!in_array(
    strtolower((string) $order['order_status']),
    $allowedStatuses,
    true
)) {
    $_SESSION['shop_flash'] = [
        'type' => 'error',
        'message' => 'This order cannot be deleted yet.',
    ];

    foxify_redirect('index.php?section=orders');
}

/*
|--------------------------------------------------------------------------
| DELETE ORDER
|--------------------------------------------------------------------------
|
| foxify_order_items has:
|
| order_id -> foxify_orders.id
| ON DELETE CASCADE
|
| Therefore deleting the order also removes its order items.
|
|--------------------------------------------------------------------------
*/

try {

    $pdo->beginTransaction();

    $deleteStatement = $pdo->prepare(
        "DELETE FROM foxify_orders
         WHERE id = :order_id
           AND user_id = :user_id
           AND order_status IN ('collected', 'cancelled')
         LIMIT 1"
    );

    $deleteStatement->execute([
        'order_id' => $orderId,
        'user_id' => (int) $user['id'],
    ]);

    if ($deleteStatement->rowCount() !== 1) {
        throw new RuntimeException(
            'The order could not be deleted.'
        );
    }

    $pdo->commit();

    $_SESSION['shop_flash'] = [
        'type' => 'success',
        'message' => 'Order ' .
            $order['order_number'] .
            ' was deleted.',
    ];

} catch (Throwable $exception) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'FOXIFY delete order error: ' .
        $exception->getMessage()
    );

    $_SESSION['shop_flash'] = [
        'type' => 'error',
        'message' => 'Unable to delete the order. Please try again.',
    ];
}

foxify_redirect('index.php?section=orders');