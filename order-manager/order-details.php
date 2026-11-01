<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| FOXIFY - ORDER MANAGER - ORDER DETAILS
|--------------------------------------------------------------------------
| Displays a complete order and allows authorized Order Managers to
| update payment and order status.
|
| Bootstrap and authentication follow the same structure used by the
| Order Manager dashboard.
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/auth.php';


/*
|--------------------------------------------------------------------------
| REQUIRE ACTIVE USER
|--------------------------------------------------------------------------
*/

$user = foxify_require_active_user(
    $pdo,
    '../login/login.php'
);


/*
|--------------------------------------------------------------------------
| VERIFY ORDER MANAGER PERMISSION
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
| GET ORDER ID
|--------------------------------------------------------------------------
*/

$orderId = filter_input(
    INPUT_GET,
    'id',
    FILTER_VALIDATE_INT,
    [
        'options' => [
            'min_range' => 1,
        ],
    ]
);

if ($orderId === false || $orderId === null) {
    foxify_redirect('orders.php');
}


/*
|--------------------------------------------------------------------------
| HANDLE POST ACTIONS
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    /*
    |--------------------------------------------------------------------------
    | CSRF VALIDATION
    |--------------------------------------------------------------------------
    */

    if (
        !foxify_csrf_valid(
            $_POST['csrf_token'] ?? null
        )
    ) {
        http_response_code(403);

        exit(
            'Invalid request. Please return to the page and try again.'
        );
    }


    $action = $_POST['action'] ?? '';


    /*
    |--------------------------------------------------------------------------
    | UPDATE ORDER STATUS
    |--------------------------------------------------------------------------
    */

    if ($action === 'update_order_status') {

        $newStatus = $_POST['order_status'] ?? '';

        $allowedStatuses = [
            'pending',
            'preparing',
            'ready',
            'collected',
            'cancelled',
        ];

        if (!in_array($newStatus, $allowedStatuses, true)) {

            foxify_redirect(
                'order-details.php?id=' . (int) $orderId
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Check That Order Exists
        |--------------------------------------------------------------------------
        */

        $orderCheckStatement = $pdo->prepare(
            "SELECT id, order_status
             FROM foxify_orders
             WHERE id = :id
             LIMIT 1"
        );

        $orderCheckStatement->execute([
            'id' => (int) $orderId,
        ]);

        $existingOrder = $orderCheckStatement->fetch();


        if (!is_array($existingOrder)) {
            foxify_redirect('orders.php');
        }


        /*
        |--------------------------------------------------------------------------
        | Update Main Order Status
        |--------------------------------------------------------------------------
        */

        $updateStatement = $pdo->prepare(
            "UPDATE foxify_orders
             SET
                order_status = :order_status,
                updated_at = CURRENT_TIMESTAMP
             WHERE id = :id"
        );

        $updateStatement->execute([
            'order_status' => $newStatus,
            'id' => (int) $orderId,
        ]);


        /*
        |--------------------------------------------------------------------------
        | Update Status Timestamp / Manager
        |--------------------------------------------------------------------------
        */

        if ($newStatus === 'preparing') {

            $statusStatement = $pdo->prepare(
                "UPDATE foxify_orders
                 SET
                    confirmed_by = :user_id,
                    updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id"
            );

            $statusStatement->execute([
                'user_id' => (int) $user['id'],
                'id' => (int) $orderId,
            ]);

        } elseif ($newStatus === 'ready') {

            $statusStatement = $pdo->prepare(
                "UPDATE foxify_orders
                 SET
                    ready_at = CURRENT_TIMESTAMP,
                    updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id"
            );

            $statusStatement->execute([
                'id' => (int) $orderId,
            ]);

        } elseif ($newStatus === 'collected') {

            $statusStatement = $pdo->prepare(
                "UPDATE foxify_orders
                 SET
                    collected_by = :user_id,
                    collected_at = CURRENT_TIMESTAMP,
                    updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id"
            );

            $statusStatement->execute([
                'user_id' => (int) $user['id'],
                'id' => (int) $orderId,
            ]);

        } elseif ($newStatus === 'cancelled') {

            $statusStatement = $pdo->prepare(
                "UPDATE foxify_orders
                 SET
                    cancelled_by = :user_id,
                    cancelled_at = CURRENT_TIMESTAMP,
                    updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id"
            );

            $statusStatement->execute([
                'user_id' => (int) $user['id'],
                'id' => (int) $orderId,
            ]);
        }


        foxify_redirect(
            'order-details.php?id=' . (int) $orderId
        );
    }


    /*
    |--------------------------------------------------------------------------
    | UPDATE PAYMENT STATUS
    |--------------------------------------------------------------------------
    */

    if ($action === 'update_payment_status') {

        $newPaymentStatus = $_POST['payment_status'] ?? '';

        $allowedPaymentStatuses = [
            'unpaid',
            'paid',
        ];

        if (
            !in_array(
                $newPaymentStatus,
                $allowedPaymentStatuses,
                true
            )
        ) {
            foxify_redirect(
                'order-details.php?id=' . (int) $orderId
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Mark As Paid
        |--------------------------------------------------------------------------
        */

        if ($newPaymentStatus === 'paid') {

            $paymentStatement = $pdo->prepare(
                "UPDATE foxify_orders
                 SET
                    payment_status = 'paid',
                    paid_at = CURRENT_TIMESTAMP,
                    updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id"
            );

            $paymentStatement->execute([
                'id' => (int) $orderId,
            ]);

        } else {

            /*
            |--------------------------------------------------------------------------
            | Mark As Unpaid
            |--------------------------------------------------------------------------
            */

            $paymentStatement = $pdo->prepare(
                "UPDATE foxify_orders
                 SET
                    payment_status = 'unpaid',
                    paid_at = NULL,
                    updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id"
            );

            $paymentStatement->execute([
                'id' => (int) $orderId,
            ]);
        }


        foxify_redirect(
            'order-details.php?id=' . (int) $orderId
        );
    }
}


/*
|--------------------------------------------------------------------------
| GET ORDER
|--------------------------------------------------------------------------
*/

$orderStatement = $pdo->prepare(
    "SELECT
        o.id,
        o.order_number,
        o.user_id,
        o.total_amount,
        o.payment_method,
        o.payment_status,
        o.order_status,
        o.confirmed_by,
        o.collected_by,
        o.cancelled_by,
        o.paid_at,
        o.ready_at,
        o.collected_at,
        o.cancelled_at,
        o.cancellation_reason,
        o.created_at,
        o.updated_at,

        u.full_name,
        u.email,
        u.student_id

     FROM foxify_orders o

     INNER JOIN users u
        ON u.id = o.user_id

     WHERE o.id = :id

     LIMIT 1"
);

$orderStatement->execute([
    'id' => (int) $orderId,
]);

$order = $orderStatement->fetch();


if (!is_array($order)) {
    foxify_redirect('orders.php');
}


/*
|--------------------------------------------------------------------------
| GET ORDER ITEMS
|--------------------------------------------------------------------------
|
| IMPORTANT DATABASE STRUCTURE:
|
| foxify_order_items contains:
|
| product_name
| category
| organization
| size
| quantity
| unit_price
| subtotal
|
| There is NO "price" column.
|--------------------------------------------------------------------------
*/

$itemsStatement = $pdo->prepare(
    "SELECT
        oi.id,
        oi.order_id,
        oi.product_id,
        oi.variant_id,
        oi.product_name,
        oi.category,
        oi.organization,
        oi.size,
        oi.quantity,
        oi.unit_price,
        oi.subtotal,
        oi.created_at,

        p.image

     FROM foxify_order_items oi

     LEFT JOIN foxify_products p
        ON p.id = oi.product_id

     WHERE oi.order_id = :order_id

     ORDER BY oi.id ASC"
);

$itemsStatement->execute([
    'order_id' => (int) $orderId,
]);

$items = $itemsStatement->fetchAll();


/*
|--------------------------------------------------------------------------
| CALCULATE ITEM SUBTOTAL
|--------------------------------------------------------------------------
*/

$calculatedSubtotal = 0.00;

foreach ($items as $item) {
    $calculatedSubtotal += (float) $item['subtotal'];
}


/*
|--------------------------------------------------------------------------
| STATUS LABEL HELPER
|--------------------------------------------------------------------------
*/

function order_details_status_label(string $status): string
{
    return ucwords(
        str_replace(
            '_',
            ' ',
            $status
        )
    );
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

    <title>
        Order <?= foxify_e($order['order_number']) ?> | FOXIFY
    </title>

    <link
        rel="stylesheet"
        href="../shop/shop.css"
    >

    <link
        rel="stylesheet"
        href="order-manager.css"
    >

    <style>

        /*
        |--------------------------------------------------------------------------
        | ORDER DETAILS
        |--------------------------------------------------------------------------
        */

        .order-details-page {
            width: min(
                1400px,
                calc(100% - 40px)
            );

            margin: 0 auto;

            padding: 48px 0 80px;
        }


        .order-details-heading {
            display: flex;

            align-items: flex-start;
            justify-content: space-between;

            gap: 24px;

            margin-bottom: 32px;
        }


        .order-details-heading h1 {
            margin: 0;

            color: var(--om-cream, #f4eee8);

            font-size: clamp(
                28px,
                4vw,
                42px
            );

            line-height: 1.05;

            letter-spacing: -0.03em;
        }


        .order-details-heading p {
            margin: 10px 0 0;

            color: var(--om-muted, #a29a93);

            font-size: 13px;
        }


        .order-details-back {
            display: inline-flex;

            align-items: center;
            justify-content: center;

            min-height: 42px;

            padding: 0 18px;

            border: 1px solid
                var(
                    --om-border,
                    rgba(244, 238, 232, 0.12)
                );

            color: var(--om-cream, #f4eee8);

            text-decoration: none;

            font-size: 11px;
            font-weight: 800;

            letter-spacing: 0.08em;

            text-transform: uppercase;

            transition:
                background 0.2s ease,
                border-color 0.2s ease,
                color 0.2s ease;
        }


        .order-details-back:hover {
            background: var(--om-orange, #f26722);

            border-color: var(--om-orange, #f26722);

            color: #fff;
        }


        /*
        |--------------------------------------------------------------------------
        | GRID
        |--------------------------------------------------------------------------
        */

        .order-details-grid {
            display: grid;

            grid-template-columns:
                minmax(0, 1.65fr)
                minmax(280px, 0.75fr);

            gap: 24px;

            align-items: start;
        }


        .order-details-left,
        .order-details-right {
            display: flex;

            flex-direction: column;

            gap: 24px;
        }


        /*
        |--------------------------------------------------------------------------
        | PANELS
        |--------------------------------------------------------------------------
        */

        .order-details-panel {
            overflow: hidden;

            background:
                var(
                    --om-surface,
                    #151515
                );

            border: 1px solid
                var(
                    --om-border,
                    rgba(244, 238, 232, 0.12)
                );
        }


        .order-details-panel-header {
            display: flex;

            align-items: center;
            justify-content: space-between;

            gap: 16px;

            padding: 18px 20px;

            border-bottom: 1px solid
                var(
                    --om-border,
                    rgba(244, 238, 232, 0.12)
                );
        }


        .order-details-panel-header h2 {
            margin: 0;

            color: var(--om-cream, #f4eee8);

            font-size: 13px;
            font-weight: 800;

            letter-spacing: 0.08em;

            text-transform: uppercase;
        }


        .order-details-panel-body {
            padding: 20px;
        }


        /*
        |--------------------------------------------------------------------------
        | INFORMATION
        |--------------------------------------------------------------------------
        */

        .order-info-grid {
            display: grid;

            grid-template-columns:
                repeat(
                    2,
                    minmax(0, 1fr)
                );

            gap: 20px;
        }


        .order-info-item {
            min-width: 0;
        }


        .order-info-label {
            display: block;

            margin-bottom: 6px;

            color: var(--om-muted, #a29a93);

            font-size: 10px;
            font-weight: 800;

            letter-spacing: 0.08em;

            text-transform: uppercase;
        }


        .order-info-value {
            color: var(--om-cream, #f4eee8);

            font-size: 13px;

            line-height: 1.5;

            word-break: break-word;
        }


        /*
        |--------------------------------------------------------------------------
        | STATUS
        |--------------------------------------------------------------------------
        */

        .order-status-badge {
            display: inline-flex;

            align-items: center;
            justify-content: center;

            min-height: 28px;

            padding: 4px 10px;

            border: 1px solid
                currentColor;

            font-size: 10px;
            font-weight: 800;

            letter-spacing: 0.06em;

            text-transform: uppercase;
        }


        .order-status-pending {
            color: #d8b36a;

            background:
                rgba(
                    216,
                    179,
                    106,
                    0.08
                );
        }


        .order-status-preparing {
            color: #8eb9ff;

            background:
                rgba(
                    142,
                    185,
                    255,
                    0.08
                );
        }


        .order-status-ready {
            color: #7ddfa0;

            background:
                rgba(
                    125,
                    223,
                    160,
                    0.08
                );
        }


        .order-status-collected {
            color: #72d9cf;

            background:
                rgba(
                    114,
                    217,
                    207,
                    0.08
                );
        }


        .order-status-cancelled {
            color: #ff8c8c;

            background:
                rgba(
                    255,
                    140,
                    140,
                    0.08
                );
        }


        /*
        |--------------------------------------------------------------------------
        | PAYMENT
        |--------------------------------------------------------------------------
        */

        .payment-status-badge {
            display: inline-flex;

            align-items: center;
            justify-content: center;

            min-height: 28px;

            padding: 4px 10px;

            border: 1px solid
                currentColor;

            font-size: 10px;
            font-weight: 800;

            letter-spacing: 0.06em;

            text-transform: uppercase;
        }


        .payment-status-paid {
            color: #7ddfa0;

            background:
                rgba(
                    125,
                    223,
                    160,
                    0.08
                );
        }


        .payment-status-unpaid {
            color: #d8b36a;

            background:
                rgba(
                    216,
                    179,
                    106,
                    0.08
                );
        }


        /*
        |--------------------------------------------------------------------------
        | PRODUCTS
        |--------------------------------------------------------------------------
        */

        .order-items-wrapper {
            overflow-x: auto;
        }


        .order-items-table {
            width: 100%;

            border-collapse: collapse;
        }


        .order-items-table th {
            padding: 12px 14px;

            border-bottom: 1px solid
                var(
                    --om-border,
                    rgba(244, 238, 232, 0.12)
                );

            color: var(--om-muted, #a29a93);

            font-size: 10px;
            font-weight: 800;

            letter-spacing: 0.08em;

            text-align: left;

            text-transform: uppercase;

            white-space: nowrap;
        }


        .order-items-table td {
            padding: 16px 14px;

            border-bottom: 1px solid
                var(
                    --om-border,
                    rgba(244, 238, 232, 0.08)
                );

            color: var(--om-cream, #f4eee8);

            font-size: 13px;

            vertical-align: middle;
        }


        .order-items-table tr:last-child td {
            border-bottom: 0;
        }


        .order-product {
            display: flex;

            align-items: center;

            gap: 14px;

            min-width: 250px;
        }


        .order-product-image {
            width: 58px;
            height: 58px;

            flex: 0 0 58px;

            border: 1px solid
                var(
                    --om-border,
                    rgba(244, 238, 232, 0.12)
                );

            background: #101010;

            object-fit: cover;
        }


        .order-product-placeholder {
            display: flex;

            align-items: center;
            justify-content: center;

            width: 58px;
            height: 58px;

            flex: 0 0 58px;

            border: 1px solid
                var(
                    --om-border,
                    rgba(244, 238, 232, 0.12)
                );

            background: #101010;

            color: var(--om-muted, #a29a93);

            font-size: 9px;
            font-weight: 800;

            text-align: center;
        }


        .order-product-name {
            color: var(--om-cream, #f4eee8);

            font-weight: 700;

            line-height: 1.4;
        }


        .order-product-meta {
            display: flex;

            flex-wrap: wrap;

            gap: 5px 10px;

            margin-top: 5px;

            color: var(--om-muted, #a29a93);

            font-size: 10px;
        }


        .order-item-number {
            color: var(--om-muted, #a29a93);

            font-family: monospace;
        }


        .order-item-quantity,
        .order-item-price,
        .order-item-total {
            font-family: monospace;

            white-space: nowrap;
        }


        /*
        |--------------------------------------------------------------------------
        | TOTAL
        |--------------------------------------------------------------------------
        */

        .order-total {
            display: flex;

            align-items: center;
            justify-content: space-between;

            gap: 20px;

            padding-top: 18px;

            border-top: 1px solid
                var(
                    --om-border,
                    rgba(244, 238, 232, 0.12)
                );
        }


        .order-total-label {
            color: var(--om-muted, #a29a93);

            font-size: 11px;
            font-weight: 800;

            letter-spacing: 0.08em;

            text-transform: uppercase;
        }


        .order-total-value {
            color: var(--om-orange, #f26722);

            font-family: monospace;

            font-size: 24px;
            font-weight: 800;
        }


        /*
        |--------------------------------------------------------------------------
        | FORMS
        |--------------------------------------------------------------------------
        */

        .order-details-form {
            display: flex;

            flex-direction: column;

            gap: 12px;
        }


        .order-details-form label {
            color: var(--om-muted, #a29a93);

            font-size: 10px;
            font-weight: 800;

            letter-spacing: 0.08em;

            text-transform: uppercase;
        }


        .order-details-form select {
            width: 100%;

            min-height: 44px;

            padding: 0 12px;

            border: 1px solid
                var(
                    --om-border,
                    rgba(244, 238, 232, 0.12)
                );

            outline: none;

            background: #101010;

            color: var(--om-cream, #f4eee8);

            font: inherit;

            font-size: 13px;
        }


        .order-details-form select:focus {
            border-color: var(--om-orange, #f26722);
        }


        .order-details-form button {
            min-height: 44px;

            border: 1px solid
                var(--om-orange, #f26722);

            background:
                var(--om-orange, #f26722);

            color: #fff;

            cursor: pointer;

            font-size: 10px;
            font-weight: 800;

            letter-spacing: 0.08em;

            text-transform: uppercase;

            transition:
                background 0.2s ease,
                color 0.2s ease;
        }


        .order-details-form button:hover {
            background: transparent;

            color: var(--om-orange, #f26722);
        }


        /*
        |--------------------------------------------------------------------------
        | SUMMARY
        |--------------------------------------------------------------------------
        */

        .order-summary-list {
            display: flex;

            flex-direction: column;
        }


        .order-summary-row {
            display: flex;

            align-items: center;
            justify-content: space-between;

            gap: 20px;

            padding: 13px 0;

            border-bottom: 1px solid
                var(
                    --om-border,
                    rgba(244, 238, 232, 0.08)
                );
        }


        .order-summary-row:first-child {
            padding-top: 0;
        }


        .order-summary-row:last-child {
            padding-bottom: 0;

            border-bottom: 0;
        }


        .order-summary-label {
            color: var(--om-muted, #a29a93);

            font-size: 12px;
        }


        .order-summary-value {
            color: var(--om-cream, #f4eee8);

            font-size: 12px;
            font-weight: 700;

            text-align: right;
        }


        /*
        |--------------------------------------------------------------------------
        | CANCELLATION
        |--------------------------------------------------------------------------
        */

        .cancellation-box {
            margin-top: 20px;

            padding: 14px;

            border: 1px solid
                rgba(
                    255,
                    140,
                    140,
                    0.2
                );

            background:
                rgba(
                    255,
                    140,
                    140,
                    0.05
                );
        }


        .cancellation-box strong {
            display: block;

            margin-bottom: 6px;

            color: #ff8c8c;

            font-size: 10px;
            font-weight: 800;

            letter-spacing: 0.08em;

            text-transform: uppercase;
        }


        .cancellation-box p {
            margin: 0;

            color: var(--om-cream, #f4eee8);

            font-size: 12px;

            line-height: 1.5;
        }


        /*
        |--------------------------------------------------------------------------
        | EMPTY PRODUCTS
        |--------------------------------------------------------------------------
        */

        .order-items-empty {
            padding: 40px 20px;

            color: var(--om-muted, #a29a93);

            font-size: 13px;

            text-align: center;
        }


        /*
        |--------------------------------------------------------------------------
        | RESPONSIVE
        |--------------------------------------------------------------------------
        */

        @media (max-width: 950px) {

            .order-details-grid {
                grid-template-columns: 1fr;
            }

        }


        @media (max-width: 700px) {

            .order-details-page {
                width: min(
                    calc(100% - 24px),
                    1400px
                );

                padding-top: 32px;
            }


            .order-details-heading {
                flex-direction: column;
            }


            .order-details-back {
                width: 100%;
            }


            .order-info-grid {
                grid-template-columns: 1fr;
            }


            .order-details-panel-body {
                padding: 16px;
            }

        }

    </style>

</head>


<body class="shop-body order-manager-body">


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

            <span class="shop-brand-divider">
                /
            </span>

            <span class="shop-brand-section">
                ORDER MANAGER
            </span>

        </a>


        <nav class="order-manager-nav">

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
        >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= foxify_e(foxify_csrf_token()) ?>"
            >

            <button
                type="submit"
                class="shop-logout-button"
            >
                LOG OUT
            </button>

        </form>

    </div>

</header>


<main class="order-details-page">


    <!-- ==============================================================
         PAGE HEADING
    ============================================================== -->

    <div class="order-details-heading">

        <div>

            <h1>
                ORDER
                <?= foxify_e($order['order_number']) ?>
            </h1>

            <p>
                Order #<?= foxify_e((string) $order['id']) ?>

                ·

                <?= foxify_e(
                    date(
                        'F j, Y \a\t g:i A',
                        strtotime($order['created_at'])
                    )
                ) ?>
            </p>

        </div>


        <a
            href="orders.php"
            class="order-details-back"
        >
            ← BACK TO ORDERS
        </a>

    </div>


    <div class="order-details-grid">


        <!-- ==========================================================
             LEFT COLUMN
        =========================================================== -->

        <div class="order-details-left">


            <!-- ======================================================
                 ORDER INFORMATION
            ======================================================= -->

            <section class="order-details-panel">

                <div class="order-details-panel-header">

                    <h2>
                        Order Information
                    </h2>


                    <span
                        class="
                            order-status-badge
                            order-status-<?= foxify_e(
                                $order['order_status']
                            ) ?>
                        "
                    >
                        <?= foxify_e(
                            order_details_status_label(
                                $order['order_status']
                            )
                        ) ?>
                    </span>

                </div>


                <div class="order-details-panel-body">

                    <div class="order-info-grid">


                        <div class="order-info-item">

                            <span class="order-info-label">
                                Customer
                            </span>

                            <div class="order-info-value">
                                <?= foxify_e(
                                    $order['full_name']
                                ) ?>
                            </div>

                        </div>


                        <div class="order-info-item">

                            <span class="order-info-label">
                                Student ID
                            </span>

                            <div class="order-info-value">
                                <?= $order['student_id']
                                    ? foxify_e(
                                        $order['student_id']
                                    )
                                    : 'Not provided'
                                ?>
                            </div>

                        </div>


                        <div class="order-info-item">

                            <span class="order-info-label">
                                Email
                            </span>

                            <div class="order-info-value">
                                <?= foxify_e(
                                    $order['email']
                                ) ?>
                            </div>

                        </div>


                        <div class="order-info-item">

                            <span class="order-info-label">
                                Payment Method
                            </span>

                            <div class="order-info-value">
                                <?= foxify_e(
                                    ucfirst(
                                        $order['payment_method']
                                    )
                                ) ?>
                            </div>

                        </div>


                        <div class="order-info-item">

                            <span class="order-info-label">
                                Payment Status
                            </span>

                            <div class="order-info-value">

                                <span
                                    class="
                                        payment-status-badge
                                        payment-status-<?= foxify_e(
                                            $order['payment_status']
                                        ) ?>
                                    "
                                >
                                    <?= foxify_e(
                                        order_details_status_label(
                                            $order['payment_status']
                                        )
                                    ) ?>
                                </span>

                            </div>

                        </div>


                        <div class="order-info-item">

                            <span class="order-info-label">
                                Order Date
                            </span>

                            <div class="order-info-value">
                                <?= foxify_e(
                                    date(
                                        'M d, Y g:i A',
                                        strtotime(
                                            $order['created_at']
                                        )
                                    )
                                ) ?>
                            </div>

                        </div>


                        <?php if ($order['paid_at']): ?>

                            <div class="order-info-item">

                                <span class="order-info-label">
                                    Paid At
                                </span>

                                <div class="order-info-value">
                                    <?= foxify_e(
                                        date(
                                            'M d, Y g:i A',
                                            strtotime(
                                                $order['paid_at']
                                            )
                                        )
                                    ) ?>
                                </div>

                            </div>

                        <?php endif; ?>


                        <?php if ($order['ready_at']): ?>

                            <div class="order-info-item">

                                <span class="order-info-label">
                                    Ready At
                                </span>

                                <div class="order-info-value">
                                    <?= foxify_e(
                                        date(
                                            'M d, Y g:i A',
                                            strtotime(
                                                $order['ready_at']
                                            )
                                        )
                                    ) ?>
                                </div>

                            </div>

                        <?php endif; ?>


                        <?php if ($order['collected_at']): ?>

                            <div class="order-info-item">

                                <span class="order-info-label">
                                    Collected At
                                </span>

                                <div class="order-info-value">
                                    <?= foxify_e(
                                        date(
                                            'M d, Y g:i A',
                                            strtotime(
                                                $order['collected_at']
                                            )
                                        )
                                    ) ?>
                                </div>

                            </div>

                        <?php endif; ?>


                        <?php if ($order['cancelled_at']): ?>

                            <div class="order-info-item">

                                <span class="order-info-label">
                                    Cancelled At
                                </span>

                                <div class="order-info-value">
                                    <?= foxify_e(
                                        date(
                                            'M d, Y g:i A',
                                            strtotime(
                                                $order['cancelled_at']
                                            )
                                        )
                                    ) ?>
                                </div>

                            </div>

                        <?php endif; ?>

                    </div>


                    <?php if (
                        $order['order_status'] === 'cancelled'
                        && $order['cancellation_reason']
                    ): ?>

                        <div class="cancellation-box">

                            <strong>
                                Cancellation Reason
                            </strong>

                            <p>
                                <?= foxify_e(
                                    $order['cancellation_reason']
                                ) ?>
                            </p>

                        </div>

                    <?php endif; ?>

                </div>

            </section>


            <!-- ======================================================
                 ORDERED PRODUCTS
            ======================================================= -->

            <section class="order-details-panel">

                <div class="order-details-panel-header">

                    <h2>
                        Ordered Products
                    </h2>

                    <span>
                        <?= number_format(
                            count($items)
                        ) ?>

                        <?= count($items) === 1
                            ? 'ITEM'
                            : 'ITEMS'
                        ?>
                    </span>

                </div>


                <?php if (!empty($items)): ?>

                    <div class="order-items-wrapper">

                        <table class="order-items-table">

                            <thead>

                                <tr>

                                    <th>
                                        #
                                    </th>

                                    <th>
                                        Product
                                    </th>

                                    <th>
                                        Quantity
                                    </th>

                                    <th>
                                        Unit Price
                                    </th>

                                    <th>
                                        Total
                                    </th>

                                </tr>

                            </thead>


                            <tbody>

                                <?php foreach (
                                    $items
                                    as $index => $item
                                ): ?>

                                    <tr>

                                        <td>

                                            <span
                                                class="order-item-number"
                                            >
                                                <?= $index + 1 ?>
                                            </span>

                                        </td>


                                        <td>

                                            <div class="order-product">


                                                <?php if (
                                                    !empty(
                                                        $item['image']
                                                    )
                                                ): ?>

                                                    <img
    src="../images/products/<?= foxify_e(
        $item['image']
    ) ?>"
    alt="<?= foxify_e(
        $item['product_name']
    ) ?>"
    class="order-product-image"
>

                                                <?php else: ?>

                                                    <div
                                                        class="order-product-placeholder"
                                                    >
                                                        NO IMAGE
                                                    </div>

                                                <?php endif; ?>


                                                <div>

                                                    <div
                                                        class="order-product-name"
                                                    >
                                                        <?= foxify_e(
                                                            $item['product_name']
                                                        ) ?>
                                                    </div>


                                                    <div
                                                        class="order-product-meta"
                                                    >

                                                        <?php if (
                                                            !empty(
                                                                $item['category']
                                                            )
                                                        ): ?>

                                                            <span>
                                                                <?= foxify_e(
                                                                    $item['category']
                                                                ) ?>
                                                            </span>

                                                        <?php endif; ?>


                                                        <?php if (
                                                            !empty(
                                                                $item['organization']
                                                            )
                                                        ): ?>

                                                            <span>
                                                                <?= foxify_e(
                                                                    $item['organization']
                                                                ) ?>
                                                            </span>

                                                        <?php endif; ?>


                                                        <?php if (
                                                            !empty(
                                                                $item['size']
                                                            )
                                                        ): ?>

                                                            <span>
                                                                Size:
                                                                <?= foxify_e(
                                                                    $item['size']
                                                                ) ?>
                                                            </span>

                                                        <?php endif; ?>

                                                    </div>

                                                </div>

                                            </div>

                                        </td>


                                        <td>

                                            <span
                                                class="order-item-quantity"
                                            >
                                                <?= number_format(
                                                    (int) $item['quantity']
                                                ) ?>
                                            </span>

                                        </td>


                                        <td>

                                            <span
                                                class="order-item-price"
                                            >
                                                ₱<?= number_format(
                                                    (float) $item['unit_price'],
                                                    2
                                                ) ?>
                                            </span>

                                        </td>


                                        <td>

                                            <span
                                                class="order-item-total"
                                            >
                                                ₱<?= number_format(
                                                    (float) $item['subtotal'],
                                                    2
                                                ) ?>
                                            </span>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>


                    <div class="order-details-panel-body">

                        <div class="order-total">

                            <span class="order-total-label">
                                Order Total
                            </span>

                            <span class="order-total-value">
                                ₱<?= number_format(
                                    (float) $order['total_amount'],
                                    2
                                ) ?>
                            </span>

                        </div>

                    </div>


                <?php else: ?>

                    <div class="order-items-empty">
                        No products were found for this order.
                    </div>

                <?php endif; ?>

            </section>


        </div>


        <!-- ==========================================================
             RIGHT COLUMN
        =========================================================== -->

        <div class="order-details-right">


            <!-- ======================================================
                 ORDER STATUS
            ======================================================= -->

            <section class="order-details-panel">

                <div class="order-details-panel-header">

                    <h2>
                        Order Status
                    </h2>

                </div>


                <div class="order-details-panel-body">

                    <form
                        method="POST"
                        class="order-details-form"
                    >

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= foxify_e(
                                foxify_csrf_token()
                            ) ?>"
                        >

                        <input
                            type="hidden"
                            name="action"
                            value="update_order_status"
                        >


                        <label for="order_status">
                            Current Status
                        </label>


                        <select
                            id="order_status"
                            name="order_status"
                        >

                            <option
                                value="pending"
                                <?= $order['order_status'] === 'pending'
                                    ? 'selected'
                                    : ''
                                ?>
                            >
                                Pending
                            </option>

                            <option
                                value="preparing"
                                <?= $order['order_status'] === 'preparing'
                                    ? 'selected'
                                    : ''
                                ?>
                            >
                                Preparing
                            </option>

                            <option
                                value="ready"
                                <?= $order['order_status'] === 'ready'
                                    ? 'selected'
                                    : ''
                                ?>
                            >
                                Ready
                            </option>

                            <option
                                value="collected"
                                <?= $order['order_status'] === 'collected'
                                    ? 'selected'
                                    : ''
                                ?>
                            >
                                Collected
                            </option>

                            <option
                                value="cancelled"
                                <?= $order['order_status'] === 'cancelled'
                                    ? 'selected'
                                    : ''
                                ?>
                            >
                                Cancelled
                            </option>

                        </select>


                        <button type="submit">
                            UPDATE ORDER STATUS
                        </button>

                    </form>

                </div>

            </section>


            <!-- ======================================================
                 PAYMENT STATUS
            ======================================================= -->

            <section class="order-details-panel">

                <div class="order-details-panel-header">

                    <h2>
                        Payment Status
                    </h2>

                </div>


                <div class="order-details-panel-body">

                    <form
                        method="POST"
                        class="order-details-form"
                    >

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= foxify_e(
                                foxify_csrf_token()
                            ) ?>"
                        >

                        <input
                            type="hidden"
                            name="action"
                            value="update_payment_status"
                        >


                        <label for="payment_status">
                            Payment
                        </label>


                        <select
                            id="payment_status"
                            name="payment_status"
                        >

                            <option
                                value="unpaid"
                                <?= $order['payment_status'] === 'unpaid'
                                    ? 'selected'
                                    : ''
                                ?>
                            >
                                Unpaid
                            </option>

                            <option
                                value="paid"
                                <?= $order['payment_status'] === 'paid'
                                    ? 'selected'
                                    : ''
                                ?>
                            >
                                Paid
                            </option>

                        </select>


                        <button type="submit">
                            UPDATE PAYMENT
                        </button>

                    </form>

                </div>

            </section>


            <!-- ======================================================
                 QUICK SUMMARY
            ======================================================= -->

            <section class="order-details-panel">

                <div class="order-details-panel-header">

                    <h2>
                        Quick Summary
                    </h2>

                </div>


                <div class="order-details-panel-body">

                    <div class="order-summary-list">


                        <div class="order-summary-row">

                            <span class="order-summary-label">
                                Order Number
                            </span>

                            <span class="order-summary-value">
                                <?= foxify_e(
                                    $order['order_number']
                                ) ?>
                            </span>

                        </div>


                        <div class="order-summary-row">

                            <span class="order-summary-label">
                                Products
                            </span>

                            <span class="order-summary-value">
                                <?= number_format(
                                    count($items)
                                ) ?>
                            </span>

                        </div>


                        <div class="order-summary-row">

                            <span class="order-summary-label">
                                Payment
                            </span>

                            <span class="order-summary-value">
                                <?= foxify_e(
                                    ucfirst(
                                        $order['payment_method']
                                    )
                                ) ?>
                            </span>

                        </div>


                        <div class="order-summary-row">

                            <span class="order-summary-label">
                                Status
                            </span>

                            <span class="order-summary-value">
                                <?= foxify_e(
                                    order_details_status_label(
                                        $order['order_status']
                                    )
                                ) ?>
                            </span>

                        </div>


                        <div class="order-summary-row">

                            <span class="order-summary-label">
                                Total
                            </span>

                            <span class="order-summary-value">
                                ₱<?= number_format(
                                    (float) $order['total_amount'],
                                    2
                                ) ?>
                            </span>

                        </div>


                    </div>

                </div>

            </section>


        </div>

    </div>

</main>

</body>

</html>