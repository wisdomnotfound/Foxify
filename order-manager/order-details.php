<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/auth.php';

if (empty($_SESSION['user_id'])) {
    header('Location: ../login.php');
    exit;
}

$currentUserId = (int)($_SESSION['user_id'] ?? 0);

/*
|--------------------------------------------------------------------------
| Verify Order Manager Permission
|--------------------------------------------------------------------------
*/
$permissionStmt = $pdo->prepare("
    SELECT status
    FROM foxify_order_manager_permissions
    WHERE user_id = :user_id
    LIMIT 1
");

$permissionStmt->execute([
    'user_id' => $currentUserId,
]);

$permission = $permissionStmt->fetch();

if (!$permission || $permission['status'] !== 'active') {
    http_response_code(403);
    exit('Access denied.');
}

/*
|--------------------------------------------------------------------------
| Get Order ID
|--------------------------------------------------------------------------
*/
$orderId = filter_input(
    INPUT_GET,
    'id',
    FILTER_VALIDATE_INT
);

if (!$orderId || $orderId < 1) {
    http_response_code(400);
    exit('Invalid order ID.');
}

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/
function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function status_label(string $status): string
{
    return match ($status) {
        'pending' => 'Pending',
        'preparing' => 'Processing',
        'ready' => 'Ready',
        'collected' => 'Collected',
        'cancelled' => 'Cancelled',
        default => ucfirst($status),
    };
}

function payment_label(string $status): string
{
    return match ($status) {
        'unpaid' => 'Unpaid',
        'paid' => 'Paid',
        default => ucfirst($status),
    };
}

function format_datetime(?string $date): string
{
    if (!$date) {
        return '—';
    }

    $timestamp = strtotime($date);

    if ($timestamp === false) {
        return e($date);
    }

    return date('M d, Y', $timestamp)
        . '<br>'
        . '<span class="om-detail-time">'
        . date('h:i A', $timestamp)
        . '</span>';
}

/*
|--------------------------------------------------------------------------
| Flash Message
|--------------------------------------------------------------------------
*/
$flashMessage = $_SESSION['om_flash_message'] ?? null;
$flashType = $_SESSION['om_flash_type'] ?? 'success';

unset(
    $_SESSION['om_flash_message'],
    $_SESSION['om_flash_type']
);

/*
|--------------------------------------------------------------------------
| Handle POST Actions
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!foxify_csrf_valid($_POST['csrf_token'] ?? '')) {

        $_SESSION['om_flash_message'] = 'Invalid security token. Please try again.';
        $_SESSION['om_flash_type'] = 'error';

        header('Location: order-details.php?id=' . $orderId);
        exit;
    }

    $action = (string)($_POST['action'] ?? '');

    /*
    |--------------------------------------------------------------------------
    | ORDER STATUS
    |--------------------------------------------------------------------------
    */
    if ($action === 'update_order_status') {

        $newStatus = (string)($_POST['new_status'] ?? '');

        /*
        |--------------------------------------------------------------------------
        | STRICT LINEAR WORKFLOW
        |--------------------------------------------------------------------------
        |
        | Pending
        |    ↓
        | Processing
        |    ↓
        | Ready
        |    ↓
        | Collected
        |
        | Cancellation:
        |
        | Pending → Cancelled
        | Processing → Cancelled
        |
        |--------------------------------------------------------------------------
        */
        $allowedTransitions = [
            'pending' => [
                'preparing',
                'cancelled',
            ],

            'preparing' => [
                'ready',
                'cancelled',
            ],

            'ready' => [
                'collected',
            ],

            'collected' => [],

            'cancelled' => [],
        ];

        try {

            $pdo->beginTransaction();

            $orderLockStmt = $pdo->prepare("
                SELECT
                    id,
                    order_number,
                    order_status,
                    user_id
                FROM foxify_orders
                WHERE id = :id
                LIMIT 1
                FOR UPDATE
            ");

            $orderLockStmt->execute([
                'id' => $orderId,
            ]);

            $lockedOrder = $orderLockStmt->fetch();

            if (!$lockedOrder) {
                throw new RuntimeException('Order not found.');
            }

            $currentStatus = (string)$lockedOrder['order_status'];

            if (
                !isset($allowedTransitions[$currentStatus])
                || !in_array(
                    $newStatus,
                    $allowedTransitions[$currentStatus],
                    true
                )
            ) {
                throw new RuntimeException(
                    'That status change is not allowed.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Processing
            |--------------------------------------------------------------------------
            */
            if ($newStatus === 'preparing') {

                $updateStmt = $pdo->prepare("
                    UPDATE foxify_orders
                    SET
                        order_status = 'preparing',
                        confirmed_by = :confirmed_by,
                        updated_at = NOW()
                    WHERE id = :id
                ");

                $updateStmt->execute([
                    'confirmed_by' => $currentUserId,
                    'id' => $orderId,
                ]);

                /*
                |--------------------------------------------------------------------------
                | Notification
                |--------------------------------------------------------------------------
                */
                $notificationCheck = $pdo->prepare("
                    SELECT id
                    FROM foxify_notifications
                    WHERE
                        order_id = :order_id
                        AND user_id = :user_id
                        AND notification_type = 'order_preparing'
                    LIMIT 1
                ");

                $notificationCheck->execute([
                    'order_id' => $orderId,
                    'user_id' => (int)$lockedOrder['user_id'],
                ]);

                if (!$notificationCheck->fetch()) {

                    $notificationInsert = $pdo->prepare("
                        INSERT INTO foxify_notifications (
                            user_id,
                            order_id,
                            notification_type,
                            title,
                            message,
                            is_read,
                            email_status,
                            created_at
                        )
                        VALUES (
                            :user_id,
                            :order_id,
                            'order_preparing',
                            :title,
                            :message,
                            0,
                            'pending',
                            NOW()
                        )
                    ");

                    $notificationInsert->execute([
                        'user_id' => (int)$lockedOrder['user_id'],
                        'order_id' => $orderId,
                        'title' => 'Your order is being processed',
                        'message' => 'Your FOXIFY order '
                            . $lockedOrder['order_number']
                            . ' is now being prepared.',
                    ]);
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Ready
            |--------------------------------------------------------------------------
            */
            elseif ($newStatus === 'ready') {

                $updateStmt = $pdo->prepare("
                    UPDATE foxify_orders
                    SET
                        order_status = 'ready',
                        ready_at = NOW(),
                        updated_at = NOW()
                    WHERE id = :id
                ");

                $updateStmt->execute([
                    'id' => $orderId,
                ]);

                $notificationCheck = $pdo->prepare("
                    SELECT id
                    FROM foxify_notifications
                    WHERE
                        order_id = :order_id
                        AND user_id = :user_id
                        AND notification_type = 'order_ready'
                    LIMIT 1
                ");

                $notificationCheck->execute([
                    'order_id' => $orderId,
                    'user_id' => (int)$lockedOrder['user_id'],
                ]);

                if (!$notificationCheck->fetch()) {

                    $notificationInsert = $pdo->prepare("
                        INSERT INTO foxify_notifications (
                            user_id,
                            order_id,
                            notification_type,
                            title,
                            message,
                            is_read,
                            email_status,
                            created_at
                        )
                        VALUES (
                            :user_id,
                            :order_id,
                            'order_ready',
                            :title,
                            :message,
                            0,
                            'pending',
                            NOW()
                        )
                    ");

                    $notificationInsert->execute([
                        'user_id' => (int)$lockedOrder['user_id'],
                        'order_id' => $orderId,
                        'title' => 'Your order is ready',
                        'message' => 'Your FOXIFY order '
                            . $lockedOrder['order_number']
                            . ' is ready for collection.',
                    ]);
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Collected
            |--------------------------------------------------------------------------
            */
            elseif ($newStatus === 'collected') {

                $updateStmt = $pdo->prepare("
                    UPDATE foxify_orders
                    SET
                        order_status = 'collected',
                        collected_by = :collected_by,
                        collected_at = NOW(),
                        updated_at = NOW()
                    WHERE id = :id
                ");

                $updateStmt->execute([
                    'collected_by' => $currentUserId,
                    'id' => $orderId,
                ]);

                $notificationCheck = $pdo->prepare("
                    SELECT id
                    FROM foxify_notifications
                    WHERE
                        order_id = :order_id
                        AND user_id = :user_id
                        AND notification_type = 'order_collected'
                    LIMIT 1
                ");

                $notificationCheck->execute([
                    'order_id' => $orderId,
                    'user_id' => (int)$lockedOrder['user_id'],
                ]);

                if (!$notificationCheck->fetch()) {

                    $notificationInsert = $pdo->prepare("
                        INSERT INTO foxify_notifications (
                            user_id,
                            order_id,
                            notification_type,
                            title,
                            message,
                            is_read,
                            email_status,
                            created_at
                        )
                        VALUES (
                            :user_id,
                            :order_id,
                            'order_collected',
                            :title,
                            :message,
                            0,
                            'pending',
                            NOW()
                        )
                    ");

                    $notificationInsert->execute([
                        'user_id' => (int)$lockedOrder['user_id'],
                        'order_id' => $orderId,
                        'title' => 'Order collected',
                        'message' => 'Your FOXIFY order '
                            . $lockedOrder['order_number']
                            . ' has been collected.',
                    ]);
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Cancelled
            |--------------------------------------------------------------------------
            */
            elseif ($newStatus === 'cancelled') {

                $cancellationReason = trim(
                    (string)($_POST['cancellation_reason'] ?? '')
                );

                if (mb_strlen($cancellationReason) > 500) {
                    $cancellationReason = mb_substr(
                        $cancellationReason,
                        0,
                        500
                    );
                }

                $updateStmt = $pdo->prepare("
                    UPDATE foxify_orders
                    SET
                        order_status = 'cancelled',
                        cancelled_by = :cancelled_by,
                        cancelled_at = NOW(),
                        cancellation_reason = :cancellation_reason,
                        updated_at = NOW()
                    WHERE id = :id
                ");

                $updateStmt->execute([
                    'cancelled_by' => $currentUserId,
                    'cancellation_reason' => $cancellationReason !== ''
                        ? $cancellationReason
                        : null,
                    'id' => $orderId,
                ]);

                $notificationCheck = $pdo->prepare("
                    SELECT id
                    FROM foxify_notifications
                    WHERE
                        order_id = :order_id
                        AND user_id = :user_id
                        AND notification_type = 'order_cancelled'
                    LIMIT 1
                ");

                $notificationCheck->execute([
                    'order_id' => $orderId,
                    'user_id' => (int)$lockedOrder['user_id'],
                ]);

                if (!$notificationCheck->fetch()) {

                    $message = 'Your FOXIFY order '
                        . $lockedOrder['order_number']
                        . ' has been cancelled.';

                    if ($cancellationReason !== '') {
                        $message .= ' Reason: '
                            . $cancellationReason;
                    }

                    $notificationInsert = $pdo->prepare("
                        INSERT INTO foxify_notifications (
                            user_id,
                            order_id,
                            notification_type,
                            title,
                            message,
                            is_read,
                            email_status,
                            created_at
                        )
                        VALUES (
                            :user_id,
                            :order_id,
                            'order_cancelled',
                            :title,
                            :message,
                            0,
                            'pending',
                            NOW()
                        )
                    ");

                    $notificationInsert->execute([
                        'user_id' => (int)$lockedOrder['user_id'],
                        'order_id' => $orderId,
                        'title' => 'Order cancelled',
                        'message' => $message,
                    ]);
                }
            }

            $pdo->commit();

            $_SESSION['om_flash_message'] =
                'Order status updated successfully.';

            $_SESSION['om_flash_type'] = 'success';

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log(
                'FOXIFY order status update error: '
                . $e->getMessage()
            );

            $_SESSION['om_flash_message'] =
                $e->getMessage();

            $_SESSION['om_flash_type'] = 'error';
        }

        header('Location: order-details.php?id=' . $orderId);
        exit;
    }

    /*
    |--------------------------------------------------------------------------
    | PAYMENT STATUS
    |--------------------------------------------------------------------------
    */
    if ($action === 'update_payment_status') {

        $newPaymentStatus = (string)(
            $_POST['payment_status'] ?? ''
        );

        if (!in_array(
            $newPaymentStatus,
            ['unpaid', 'paid'],
            true
        )) {

            $_SESSION['om_flash_message'] =
                'Invalid payment status.';

            $_SESSION['om_flash_type'] = 'error';

            header('Location: order-details.php?id=' . $orderId);
            exit;
        }

        try {

            $pdo->beginTransaction();

            $paymentLockStmt = $pdo->prepare("
                SELECT
                    id,
                    order_number,
                    user_id,
                    payment_status
                FROM foxify_orders
                WHERE id = :id
                LIMIT 1
                FOR UPDATE
            ");

            $paymentLockStmt->execute([
                'id' => $orderId,
            ]);

            $lockedOrder = $paymentLockStmt->fetch();

            if (!$lockedOrder) {
                throw new RuntimeException('Order not found.');
            }

            $previousPaymentStatus =
                (string)$lockedOrder['payment_status'];

            if ($newPaymentStatus === 'paid') {

                $updateStmt = $pdo->prepare("
                    UPDATE foxify_orders
                    SET
                        payment_status = 'paid',
                        paid_at = COALESCE(paid_at, NOW()),
                        updated_at = NOW()
                    WHERE id = :id
                ");

                $updateStmt->execute([
                    'id' => $orderId,
                ]);

                if ($previousPaymentStatus !== 'paid') {

                    $notificationCheck = $pdo->prepare("
                        SELECT id
                        FROM foxify_notifications
                        WHERE
                            order_id = :order_id
                            AND user_id = :user_id
                            AND notification_type = 'payment_confirmed'
                        LIMIT 1
                    ");

                    $notificationCheck->execute([
                        'order_id' => $orderId,
                        'user_id' => (int)$lockedOrder['user_id'],
                    ]);

                    if (!$notificationCheck->fetch()) {

                        $notificationInsert = $pdo->prepare("
                            INSERT INTO foxify_notifications (
                                user_id,
                                order_id,
                                notification_type,
                                title,
                                message,
                                is_read,
                                email_status,
                                created_at
                            )
                            VALUES (
                                :user_id,
                                :order_id,
                                'payment_confirmed',
                                :title,
                                :message,
                                0,
                                'pending',
                                NOW()
                            )
                        ");

                        $notificationInsert->execute([
                            'user_id' => (int)$lockedOrder['user_id'],
                            'order_id' => $orderId,
                            'title' => 'Payment confirmed',
                            'message' => 'Payment for FOXIFY order '
                                . $lockedOrder['order_number']
                                . ' has been confirmed.',
                        ]);
                    }
                }

            } else {

                $updateStmt = $pdo->prepare("
                    UPDATE foxify_orders
                    SET
                        payment_status = 'unpaid',
                        paid_at = NULL,
                        updated_at = NOW()
                    WHERE id = :id
                ");

                $updateStmt->execute([
                    'id' => $orderId,
                ]);
            }

            $pdo->commit();

            $_SESSION['om_flash_message'] =
                'Payment status updated successfully.';

            $_SESSION['om_flash_type'] = 'success';

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log(
                'FOXIFY payment update error: '
                . $e->getMessage()
            );

            $_SESSION['om_flash_message'] =
                $e->getMessage();

            $_SESSION['om_flash_type'] = 'error';
        }

        header('Location: order-details.php?id=' . $orderId);
        exit;
    }
}

/*
|--------------------------------------------------------------------------
| Get Order
|--------------------------------------------------------------------------
*/
$orderStmt = $pdo->prepare("
    SELECT
        o.*,

        u.full_name,
        u.email,
        u.student_id

    FROM foxify_orders o

    INNER JOIN users u
        ON u.id = o.user_id

    WHERE o.id = :id

    LIMIT 1
");

$orderStmt->execute([
    'id' => $orderId,
]);

$order = $orderStmt->fetch();

if (!$order) {
    http_response_code(404);
    exit('Order not found.');
}

/*
|--------------------------------------------------------------------------
| Get Order Items
|--------------------------------------------------------------------------
*/
$itemStmt = $pdo->prepare("
    SELECT
        oi.*,
        p.image AS current_product_image

    FROM foxify_order_items oi

    LEFT JOIN foxify_products p
        ON p.id = oi.product_id

    WHERE oi.order_id = :order_id

    ORDER BY oi.id ASC
");

$itemStmt->execute([
    'order_id' => $orderId,
]);

$items = $itemStmt->fetchAll();

/*
|--------------------------------------------------------------------------
| Calculated Subtotal
|--------------------------------------------------------------------------
*/
$calculatedSubtotal = 0.0;

foreach ($items as $item) {
    $calculatedSubtotal +=
        (float)$item['subtotal'];
}

/*
|--------------------------------------------------------------------------
| Current Status
|--------------------------------------------------------------------------
*/
$currentStatus = (string)$order['order_status'];

$statusLabel = status_label($currentStatus);

/*
|--------------------------------------------------------------------------
| Workflow
|--------------------------------------------------------------------------
*/
$workflowSteps = [
    'pending' => [
        'label' => 'Pending',
        'description' => 'Order received',
    ],

    'preparing' => [
        'label' => 'Processing',
        'description' => 'Order is being prepared',
    ],

    'ready' => [
        'label' => 'Ready',
        'description' => 'Ready for collection',
    ],

    'collected' => [
        'label' => 'Collected',
        'description' => 'Order completed',
    ],
];

$statusOrder = [
    'pending' => 1,
    'preparing' => 2,
    'ready' => 3,
    'collected' => 4,
];

$currentStep = $statusOrder[$currentStatus] ?? 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>
        Order <?= e((string)$order['order_number']) ?> — FOXIFY
    </title>

 
<link rel="stylesheet" href="css/order-details.css?v=3">
</head>

<body class="order-manager-body">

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

        </a>

        <nav class="shop-nav">

            <a href="index.php">
                Dashboard
            </a>

            <a
                href="orders.php"
                class="active"
            >
                Orders
            </a>

            <a href="products.php">
                Products
            </a>

        </nav>

       <form
    action="../logout.php"
    method="POST"
    class="shop-logout-form"
>
    <input
        type="hidden"
        name="csrf_token"
        value="<?= e(foxify_csrf_token()) ?>"
    >

    <button
        type="submit"
        class="shop-logout"
    >
        Logout
    </button>
</form>

    </div>

</header>

<main class="om-main">

<div class="om-details-page">

    <!-- =========================================================
         PAGE HEADER
    ========================================================== -->

    <section class="om-details-heading">

        <div>

            <a
                href="orders.php"
                class="om-back-link"
            >
                ← Back to Orders
            </a>

            <h1>
                <?= e((string)$order['order_number']) ?>
            </h1>

            <p>
                Placed
                <?= format_datetime((string)$order['created_at']) ?>
            </p>

        </div>

        <span class="om-status-badge
            <?= match ($currentStatus) {
                'pending' => 'status-pending',
                'preparing' => 'status-processing',
                'ready' => 'status-ready',
                'collected' => 'status-collected',
                'cancelled' => 'status-cancelled',
                default => '',
            } ?>
        ">
            <?= e($statusLabel) ?>
        </span>

    </section>

    <!-- =========================================================
         FLASH MESSAGE
    ========================================================== -->

    <?php if ($flashMessage): ?>

        <div class="om-flash
            <?= $flashType === 'error'
                ? 'om-flash-error'
                : 'om-flash-success' ?>
        ">
            <?= e((string)$flashMessage) ?>
        </div>

    <?php endif; ?>

    <div class="om-details-grid">

        <!-- =====================================================
             LEFT
        ====================================================== -->

        <div class="om-details-left">

            <!-- ORDER INFORMATION -->

            <section class="om-detail-panel">

                <div class="om-detail-panel-header">

                    <h2>
                        Order Information
                    </h2>

                </div>

                <div class="om-detail-panel-body">

                    <div class="om-info-grid">

                        <div class="om-info-item">

                            <span class="om-info-label">
                                Customer
                            </span>

                            <div class="om-info-value">
                                <?= e((string)$order['full_name']) ?>
                            </div>

                        </div>

                        <div class="om-info-item">

                            <span class="om-info-label">
                                Student ID
                            </span>

                            <div class="om-info-value">
                                <?= !empty($order['student_id'])
                                    ? e((string)$order['student_id'])
                                    : '—' ?>
                            </div>

                        </div>

                        <div class="om-info-item">

                            <span class="om-info-label">
                                Email
                            </span>

                            <div class="om-info-value">
                                <?= e((string)$order['email']) ?>
                            </div>

                        </div>

                        <div class="om-info-item">

                            <span class="om-info-label">
                                Payment Method
                            </span>

                            <div class="om-info-value">
                                <?= e(
                                    ucfirst(
                                        (string)$order['payment_method']
                                    )
                                ) ?>
                            </div>

                        </div>

                        <div class="om-info-item">

                            <span class="om-info-label">
                                Payment Status
                            </span>

                            <div class="om-info-value">

                                <span class="om-payment-badge
                                    <?= $order['payment_status'] === 'paid'
                                        ? 'payment-paid'
                                        : 'payment-unpaid' ?>
                                ">
                                    <?= e(
                                        payment_label(
                                            (string)$order['payment_status']
                                        )
                                    ) ?>
                                </span>

                            </div>

                        </div>

                        <div class="om-info-item">

                            <span class="om-info-label">
                                Order Date
                            </span>

                            <div class="om-info-value">
                                <?= format_datetime(
                                    (string)$order['created_at']
                                ) ?>
                            </div>

                        </div>

                        <div class="om-info-item">

                            <span class="om-info-label">
                                Paid At
                            </span>

                            <div class="om-info-value">
                                <?= format_datetime(
                                    $order['paid_at']
                                ) ?>
                            </div>

                        </div>

                        <div class="om-info-item">

                            <span class="om-info-label">
                                Ready At
                            </span>

                            <div class="om-info-value">
                                <?= format_datetime(
                                    $order['ready_at']
                                ) ?>
                            </div>

                        </div>

                        <div class="om-info-item">

                            <span class="om-info-label">
                                Collected At
                            </span>

                            <div class="om-info-value">
                                <?= format_datetime(
                                    $order['collected_at']
                                ) ?>
                            </div>

                        </div>

                        <?php if ($currentStatus === 'cancelled'): ?>

                            <div class="om-info-item">

                                <span class="om-info-label">
                                    Cancelled At
                                </span>

                                <div class="om-info-value">
                                    <?= format_datetime(
                                        $order['cancelled_at']
                                    ) ?>
                                </div>

                            </div>

                        <?php endif; ?>

                    </div>

                    <?php if (
                        $currentStatus === 'cancelled'
                        && !empty($order['cancellation_reason'])
                    ): ?>

                        <div class="om-cancellation-box">

                            <div class="om-cancellation-title">
                                Cancellation Reason
                            </div>

                            <div class="om-cancellation-reason">
                                <?= e(
                                    (string)$order['cancellation_reason']
                                ) ?>
                            </div>

                        </div>

                    <?php endif; ?>

                </div>

            </section>

            <!-- ORDERED PRODUCTS -->

            <section class="om-detail-panel">

                <div class="om-detail-panel-header">

                    <h2>
                        Ordered Products
                    </h2>

                </div>

                <div class="om-detail-panel-body">

                    <div class="om-products-table-wrapper">

                        <table class="om-products-table">

                            <thead>

                                <tr>
                                    <th>PRODUCT</th>
                                    <th>SIZE</th>
                                    <th>QTY</th>
                                    <th>UNIT PRICE</th>
                                    <th>TOTAL</th>
                                </tr>

                            </thead>

                            <tbody>

                            <?php foreach ($items as $item): ?>

                                <?php
                                $image = trim(
                                    (string)(
                                        $item['current_product_image']
                                        ?? ''
                                    )
                                );

                                $size = trim(
                                    (string)(
                                        $item['size']
                                        ?? ''
                                    )
                                );
                                ?>

                                <tr>

                                    <td>

                                        <div class="om-product-cell">

                                            <?php if ($image !== ''): ?>

                                                <img
                                                    src="../images/products/<?= e($image) ?>"
                                                    alt=""
                                                    class="om-product-image"
                                                >

                                            <?php else: ?>

                                                <div class="om-product-image om-product-image-empty">
                                                    NO IMAGE
                                                </div>

                                            <?php endif; ?>

                                            <div>

                                                <div class="om-product-name">
                                                    <?= e(
                                                        (string)$item['product_name']
                                                    ) ?>
                                                </div>

                                                <div class="om-product-meta">
                                                    <?= e(
                                                        (string)$item['category']
                                                    ) ?>
                                                    ·
                                                    <?= e(
                                                        (string)$item['organization']
                                                    ) ?>
                                                </div>

                                            </div>

                                        </div>

                                    </td>

                                    <td>
                                        <?= $size !== ''
                                            ? e($size)
                                            : '—' ?>
                                    </td>

                                    <td>
                                        <?= (int)$item['quantity'] ?>
                                    </td>

                                    <td class="om-product-price">
                                        ₱<?= number_format(
                                            (float)$item['unit_price'],
                                            2
                                        ) ?>
                                    </td>

                                    <td class="om-product-price">
                                        ₱<?= number_format(
                                            (float)$item['subtotal'],
                                            2
                                        ) ?>
                                    </td>

                                </tr>

                            <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                    <div class="om-order-total">

                        <span class="om-order-total-label">
                            Order Total
                        </span>

                        <strong class="om-order-total-value">
                            ₱<?= number_format(
                                (float)$order['total_amount'],
                                2
                            ) ?>
                        </strong>

                    </div>

                </div>

            </section>

        </div>

        <!-- =====================================================
             RIGHT
        ====================================================== -->

        <div class="om-details-right">

            <!-- ORDER WORKFLOW -->

            <section class="om-detail-panel">

                <div class="om-detail-panel-header">

                    <h2>
                        Order Workflow
                    </h2>

                </div>

                <div class="om-workflow">

                    <?php if ($currentStatus !== 'cancelled'): ?>

                        <div class="om-workflow-track">

                            <?php
                            $stepNumber = 1;
                            ?>

                            <?php foreach ($workflowSteps as $stepKey => $step): ?>

                                <?php
                                $stepPosition =
                                    $statusOrder[$stepKey];

                                $stepClass = '';

                                if ($stepPosition < $currentStep) {
                                    $stepClass = 'completed';
                                } elseif ($stepPosition === $currentStep) {
                                    $stepClass = 'current';
                                }
                                ?>

                                <div
                                    class="om-workflow-step <?= $stepClass ?>"
                                >

                                    <div class="om-workflow-dot">

                                        <?php if (
                                            $stepPosition < $currentStep
                                        ): ?>

                                            ✓

                                        <?php else: ?>

                                            <?= $stepNumber ?>

                                        <?php endif; ?>

                                    </div>

                                    <div class="om-workflow-label">
                                        <?= e($step['label']) ?>
                                    </div>

                                    <div class="om-workflow-description">
                                        <?= e($step['description']) ?>
                                    </div>

                                </div>

                                <?php
                                $stepNumber++;
                                ?>

                            <?php endforeach; ?>

                        </div>

                    <?php endif; ?>

                    <!-- NEXT ACTION -->

                    <div class="om-next-action">

                        <div class="om-next-action-label">
                            Next Action
                        </div>

                        <?php if ($currentStatus === 'pending'): ?>

                            <div class="om-action-buttons">

                                <form
                                    method="POST"
                                    action="order-details.php?id=<?= $orderId ?>"
                                >

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= e(
                                            foxify_csrf_token()
                                        ) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="action"
                                        value="update_order_status"
                                    >

                                    <input
                                        type="hidden"
                                        name="new_status"
                                        value="preparing"
                                    >

                                    <button
                                        type="submit"
                                        class="om-workflow-button om-button-primary"
                                    >
                                        Start Processing
                                    </button>

                                </form>

                                <button
                                    type="button"
                                    class="om-workflow-button om-button-cancel"
                                    onclick="toggleCancelForm()"
                                >
                                    Cancel Order
                                </button>

                            </div>

                            <form
                                method="POST"
                                action="order-details.php?id=<?= $orderId ?>"
                                class="om-cancel-form"
                                id="cancel-form"
                            >

                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?= e(
                                        foxify_csrf_token()
                                    ) ?>"
                                >

                                <input
                                    type="hidden"
                                    name="action"
                                    value="update_order_status"
                                >

                                <input
                                    type="hidden"
                                    name="new_status"
                                    value="cancelled"
                                >

                                <label for="cancellation-reason">
                                    Cancellation reason
                                </label>

                                <textarea
                                    name="cancellation_reason"
                                    id="cancellation-reason"
                                    maxlength="500"
                                    placeholder="Optional reason..."
                                ></textarea>

                                <button
                                    type="submit"
                                    class="om-workflow-button om-cancel-confirm"
                                >
                                    Confirm Cancellation
                                </button>

                            </form>

                        <?php elseif ($currentStatus === 'preparing'): ?>

                            <div class="om-action-buttons">

                                <form
                                    method="POST"
                                    action="order-details.php?id=<?= $orderId ?>"
                                >

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= e(
                                            foxify_csrf_token()
                                        ) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="action"
                                        value="update_order_status"
                                    >

                                    <input
                                        type="hidden"
                                        name="new_status"
                                        value="ready"
                                    >

                                    <button
                                        type="submit"
                                        class="om-workflow-button om-button-green"
                                    >
                                        Mark Ready
                                    </button>

                                </form>

                                <button
                                    type="button"
                                    class="om-workflow-button om-button-cancel"
                                    onclick="toggleCancelForm()"
                                >
                                    Cancel Order
                                </button>

                            </div>

                            <form
                                method="POST"
                                action="order-details.php?id=<?= $orderId ?>"
                                class="om-cancel-form"
                                id="cancel-form"
                            >

                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?= e(
                                        foxify_csrf_token()
                                    ) ?>"
                                >

                                <input
                                    type="hidden"
                                    name="action"
                                    value="update_order_status"
                                >

                                <input
                                    type="hidden"
                                    name="new_status"
                                    value="cancelled"
                                >

                                <label for="cancellation-reason">
                                    Cancellation reason
                                </label>

                                <textarea
                                    name="cancellation_reason"
                                    id="cancellation-reason"
                                    maxlength="500"
                                    placeholder="Optional reason..."
                                ></textarea>

                                <button
                                    type="submit"
                                    class="om-workflow-button om-cancel-confirm"
                                >
                                    Confirm Cancellation
                                </button>

                            </form>

                        <?php elseif ($currentStatus === 'ready'): ?>

                            <form
                                method="POST"
                                action="order-details.php?id=<?= $orderId ?>"
                            >

                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?= e(
                                        foxify_csrf_token()
                                    ) ?>"
                                >

                                <input
                                    type="hidden"
                                    name="action"
                                    value="update_order_status"
                                >

                                <input
                                    type="hidden"
                                    name="new_status"
                                    value="collected"
                                >

                                <button
                                    type="submit"
                                    class="om-workflow-button om-button-green"
                                >
                                    Mark Collected
                                </button>

                            </form>

                        <?php elseif ($currentStatus === 'collected'): ?>

                            <div class="om-completed-message">
                                ✓ Order completed and collected.
                            </div>

                        <?php elseif ($currentStatus === 'cancelled'): ?>

                            <div class="om-cancelled-message">
                                This order has been cancelled.
                            </div>

                        <?php endif; ?>

                    </div>

                </div>

            </section>

            <!-- PAYMENT -->

            <section class="om-detail-panel">

                <div class="om-detail-panel-header">

                    <h2>
                        Payment Status
                    </h2>

                </div>

                <div class="om-detail-panel-body">

                    <div class="om-payment-status">

                        <span class="om-info-label">
                            Current Status
                        </span>

                        <strong
                            class="om-payment-current
                            <?= $order['payment_status'] === 'paid'
                                ? 'om-payment-paid'
                                : 'om-payment-unpaid' ?>"
                        >
                            <?= e(
                                payment_label(
                                    (string)$order['payment_status']
                                )
                            ) ?>
                        </strong>

                    </div>

                    <form
                        method="POST"
                        action="order-details.php?id=<?= $orderId ?>"
                        class="om-payment-form"
                    >

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e(
                                foxify_csrf_token()
                            ) ?>"
                        >

                        <input
                            type="hidden"
                            name="action"
                            value="update_payment_status"
                        >

                        <select name="payment_status">

                            <option
                                value="unpaid"
                                <?= $order['payment_status'] === 'unpaid'
                                    ? 'selected'
                                    : '' ?>
                            >
                                Unpaid
                            </option>

                            <option
                                value="paid"
                                <?= $order['payment_status'] === 'paid'
                                    ? 'selected'
                                    : '' ?>
                            >
                                Paid
                            </option>

                        </select>

                        <button type="submit">
                            Update
                        </button>

                    </form>

                </div>

            </section>

            <!-- QUICK SUMMARY -->

            <section class="om-detail-panel">

                <div class="om-detail-panel-header">

                    <h2>
                        Quick Summary
                    </h2>

                </div>

                <div class="om-detail-panel-body">

                    <div class="om-summary-list">

                        <div class="om-summary-row">

                            <span>
                                Order
                            </span>

                            <span>
                                <?= e(
                                    (string)$order['order_number']
                                ) ?>
                            </span>

                        </div>

                        <div class="om-summary-row">

                            <span>
                                Products
                            </span>

                            <span>
                                <?= count($items) ?>
                            </span>

                        </div>

                        <div class="om-summary-row">

                            <span>
                                Quantity
                            </span>

                            <span>
                                <?php
                                $totalQuantity = 0;

                                foreach ($items as $item) {
                                    $totalQuantity +=
                                        (int)$item['quantity'];
                                }

                                echo $totalQuantity;
                                ?>
                            </span>

                        </div>

                        <div class="om-summary-row">

                            <span>
                                Payment
                            </span>

                            <span>
                                <?= e(
                                    ucfirst(
                                        (string)$order['payment_method']
                                    )
                                ) ?>
                            </span>

                        </div>

                        <div class="om-summary-row">

                            <span>
                                Status
                            </span>

                            <span>
                                <?= e($statusLabel) ?>
                            </span>

                        </div>

                        <div class="om-summary-row">

                            <span>
                                Total
                            </span>

                            <span>
                                ₱<?= number_format(
                                    (float)$order['total_amount'],
                                    2
                                ) ?>
                            </span>

                        </div>

                    </div>

                </div>

            </section>

        </div>

    </div>

</div>

</main>

<script>

function toggleCancelForm() {

    const form = document.getElementById('cancel-form');

    if (!form) {
        return;
    }

    form.classList.toggle('active');

    if (form.classList.contains('active')) {

        const textarea =
            document.getElementById('cancellation-reason');

        if (textarea) {
            textarea.focus();
        }
    }
}

</script>

</body>
</html>