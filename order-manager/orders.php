<?php

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/auth.php';

$user = foxify_require_active_user($pdo, '../login/login.php');

$permissionStmt = $pdo->prepare("
    SELECT status
    FROM foxify_order_manager_permissions
    WHERE user_id = ?
    LIMIT 1
");
$permissionStmt->execute([$user['id']]);
$permission = $permissionStmt->fetch(PDO::FETCH_ASSOC);

if (!$permission || $permission['status'] !== 'active') {
    http_response_code(403);
    exit('Access denied.');
}

/*
|--------------------------------------------------------------------------
| Filters
|--------------------------------------------------------------------------
*/

$orderStatus = trim((string)($_GET['order_status'] ?? ''));
$paymentStatus = trim((string)($_GET['payment_status'] ?? ''));

$allowedOrderStatuses = [
    'pending',
    'preparing',
    'ready',
    'collected',
    'cancelled',
];

$allowedPaymentStatuses = [
    'unpaid',
    'paid',
];

if (!in_array($orderStatus, $allowedOrderStatuses, true)) {
    $orderStatus = '';
}

if (!in_array($paymentStatus, $allowedPaymentStatuses, true)) {
    $paymentStatus = '';
}

/*
|--------------------------------------------------------------------------
| Build query
|--------------------------------------------------------------------------
*/

$where = [];
$params = [];

if ($orderStatus !== '') {
    $where[] = 'o.order_status = ?';
    $params[] = $orderStatus;
}

if ($paymentStatus !== '') {
    $where[] = 'o.payment_status = ?';
    $params[] = $paymentStatus;
}

$whereSql = '';

if ($where) {
    $whereSql = 'WHERE ' . implode(' AND ', $where);
}

/*
|--------------------------------------------------------------------------
| Load orders
|--------------------------------------------------------------------------
*/

$orderStmt = $pdo->prepare("
    SELECT
        o.id,
        o.order_number,
        o.total_amount,
        o.payment_method,
        o.payment_status,
        o.order_status,
        o.created_at,
        u.full_name,
        u.email,
        u.student_id,

        (
            SELECT COALESCE(SUM(oi.quantity), 0)
            FROM foxify_order_items oi
            WHERE oi.order_id = o.id
        ) AS item_quantity,

        (
            SELECT COUNT(*)
            FROM foxify_order_items oi2
            WHERE oi2.order_id = o.id
        ) AS item_types

    FROM foxify_orders o

    INNER JOIN users u
        ON u.id = o.user_id

    $whereSql

    ORDER BY
        CASE o.order_status
            WHEN 'pending' THEN 1
            WHEN 'preparing' THEN 2
            WHEN 'ready' THEN 3
            WHEN 'collected' THEN 4
            WHEN 'cancelled' THEN 5
            ELSE 6
        END,
        o.created_at DESC
");

$orderStmt->execute($params);
$orders = $orderStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Summary counts
|--------------------------------------------------------------------------
*/

$summaryStmt = $pdo->query("
    SELECT
        COUNT(*) AS total_orders,

        SUM(
            CASE
                WHEN order_status = 'pending'
                THEN 1
                ELSE 0
            END
        ) AS pending_orders,

        SUM(
            CASE
                WHEN payment_status = 'unpaid'
                    AND order_status <> 'cancelled'
                THEN 1
                ELSE 0
            END
        ) AS unpaid_orders,

        SUM(
            CASE
                WHEN order_status = 'preparing'
                THEN 1
                ELSE 0
            END
        ) AS preparing_orders,

        SUM(
            CASE
                WHEN order_status = 'ready'
                THEN 1
                ELSE 0
            END
        ) AS ready_orders

    FROM foxify_orders
");

$summary = $summaryStmt->fetch(PDO::FETCH_ASSOC);

$totalOrders = (int)($summary['total_orders'] ?? 0);
$pendingOrders = (int)($summary['pending_orders'] ?? 0);
$unpaidOrders = (int)($summary['unpaid_orders'] ?? 0);
$preparingOrders = (int)($summary['preparing_orders'] ?? 0);
$readyOrders = (int)($summary['ready_orders'] ?? 0);

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

function order_status_label(string $status): string
{
    return match ($status) {
        'pending' => 'Pending',
        'preparing' => 'Preparing',
        'ready' => 'Ready',
        'collected' => 'Collected',
        'cancelled' => 'Cancelled',
        default => ucfirst($status),
    };
}

function payment_status_label(string $status): string
{
    return match ($status) {
        'unpaid' => 'Unpaid',
        'paid' => 'Paid',
        default => ucfirst($status),
    };
}

function order_date_label(string $date): string
{
    $timestamp = strtotime($date);

    if ($timestamp === false) {
        return $date;
    }

    return date('M d, Y', $timestamp) . '<br>' . date('h:i A', $timestamp);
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

    <title>Orders — FOXIFY Order Manager</title>

    <!-- FOXIFY SHOP BASE -->
    <link
        rel="stylesheet"
        href="../shop/shop.css"
    >

    <!-- FOXIFY ORDER MANAGER -->
    <link
        rel="stylesheet"
        href="order-manager.css?v=2"
    >

</head>


<body class="shop-body order-manager-body">


<!-- =========================================================
     FOXIFY ORDER MANAGER HEADER
========================================================= -->

<header class="shop-header">

    <div class="shop-header-inner">

        <!-- BRAND -->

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


        <!-- NAVIGATION -->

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


        <!-- LOGOUT -->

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


<!-- =========================================================
     MAIN
========================================================= -->

<main class="shop-main">

    <div class="om-main">


        <!-- =================================================
             PAGE HEADING
        ================================================== -->

        <section class="om-page-heading">

            <div>

                <p class="om-eyebrow">
                    ORDER MANAGEMENT
                </p>

                <h1>
                    ORDERS
                </h1>

                <p>
                    Review student orders and manage their fulfillment status.
                </p>

            </div>

        </section>


        <!-- =================================================
             SUMMARY
        ================================================== -->

        <section class="om-stat-grid">


            <!-- TOTAL -->

            <article class="om-stat-card">

                <span class="om-stat-label">
                    TOTAL ORDERS
                </span>

                <strong>
                    <?= $totalOrders ?>
                </strong>

                <span class="om-stat-note">
                    All orders
                </span>

            </article>


            <!-- PENDING -->

            <article class="om-stat-card">

                <span class="om-stat-label">
                    PENDING
                </span>

                <strong>
                    <?= $pendingOrders ?>
                </strong>

                <span class="om-stat-note">
                    Awaiting payment
                </span>

            </article>


            <!-- UNPAID -->

            <article class="om-stat-card">

                <span class="om-stat-label">
                    UNPAID
                </span>

                <strong>
                    <?= $unpaidOrders ?>
                </strong>

                <span class="om-stat-note">
                    Cash collection
                </span>

            </article>


            <!-- PREPARING -->

            <article class="om-stat-card">

                <span class="om-stat-label">
                    PREPARING
                </span>

                <strong>
                    <?= $preparingOrders ?>
                </strong>

                <span class="om-stat-note">
                    Being prepared
                </span>

            </article>


            <!-- READY -->

            <article class="om-stat-card">

                <span class="om-stat-label">
                    READY
                </span>

                <strong>
                    <?= $readyOrders ?>
                </strong>

                <span class="om-stat-note">
                    For collection
                </span>

            </article>


        </section>


        <!-- =================================================
             FILTERS
        ================================================== -->

        <section class="om-panel">


            <div class="om-panel-header">

                <div>

                    <p class="om-eyebrow">
                        FILTER ORDERS
                    </p>

                    <h2>
                        ORDER QUEUE
                    </h2>

                </div>

            </div>


            <form
                method="get"
                action="orders.php"
                class="om-filter-form"
            >


                <!-- ORDER STATUS -->

                <div class="om-filter-field">

                    <label for="order_status">
                        ORDER STATUS
                    </label>

                    <select
                        id="order_status"
                        name="order_status"
                    >

                        <option value="">
                            All order statuses
                        </option>

                        <?php foreach ($allowedOrderStatuses as $status): ?>

                            <option
                                value="<?= foxify_e($status) ?>"
                                <?= $orderStatus === $status ? 'selected' : '' ?>
                            >
                                <?= foxify_e(order_status_label($status)) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>


                <!-- PAYMENT STATUS -->

                <div class="om-filter-field">

                    <label for="payment_status">
                        PAYMENT STATUS
                    </label>

                    <select
                        id="payment_status"
                        name="payment_status"
                    >

                        <option value="">
                            All payment statuses
                        </option>

                        <?php foreach ($allowedPaymentStatuses as $status): ?>

                            <option
                                value="<?= foxify_e($status) ?>"
                                <?= $paymentStatus === $status ? 'selected' : '' ?>
                            >
                                <?= foxify_e(payment_status_label($status)) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>


                <!-- ACTIONS -->

                <div class="om-filter-actions">

                    <button
                        type="submit"
                        class="om-button om-button-primary"
                    >
                        APPLY FILTER
                    </button>

                    <a
                        href="orders.php"
                        class="om-button om-button-secondary"
                    >
                        CLEAR
                    </a>

                </div>


            </form>

        </section>


        <!-- =================================================
             ORDERS TABLE
        ================================================== -->

        <section class="om-panel">


            <div class="om-panel-header">

                <div>

                    <p class="om-eyebrow">
                        STUDENT ORDERS
                    </p>

                    <h2>
                        <?= count($orders) ?>
                        ORDER<?= count($orders) === 1 ? '' : 'S' ?>
                    </h2>

                </div>

            </div>


            <?php if (!$orders): ?>


                <!-- EMPTY -->

                <div class="om-empty-state">

                    <div class="om-empty-icon">
                        —
                    </div>

                    <h3>
                        No orders found
                    </h3>

                    <p>
                        There are currently no orders matching your selected filters.
                    </p>

                </div>


            <?php else: ?>


                <!-- TABLE -->

                <div class="om-table-wrap">

                    <table class="om-table">

                        <thead>

                            <tr>

                                <th>
                                    ORDER
                                </th>

                                <th>
                                    STUDENT
                                </th>

                                <th>
                                    ITEMS
                                </th>

                                <th>
                                    TOTAL
                                </th>

                                <th>
                                    PAYMENT
                                </th>

                                <th>
                                    STATUS
                                </th>

                                <th>
                                    DATE
                                </th>

                                <th>
                                    ACTION
                                </th>

                            </tr>

                        </thead>


                        <tbody>


                        <?php foreach ($orders as $order): ?>


                            <tr>


                                <!-- ORDER NUMBER -->

                                <td>

                                    <strong class="om-order-number">

                                        <?= foxify_e($order['order_number']) ?>

                                    </strong>

                                </td>


                                <!-- STUDENT -->

                                <td>

                                    <div class="om-student-cell">

                                        <strong>
                                            <?= foxify_e($order['full_name']) ?>
                                        </strong>


                                        <?php if (!empty($order['student_id'])): ?>

                                            <span>
                                                <?= foxify_e($order['student_id']) ?>
                                            </span>

                                        <?php else: ?>

                                            <span>
                                                <?= foxify_e($order['email']) ?>
                                            </span>

                                        <?php endif; ?>


                                    </div>

                                </td>


                                <!-- ITEMS -->

                                <td>

                                    <span class="om-item-count">

                                        <?= (int)$order['item_quantity'] ?>

                                        item<?= (int)$order['item_quantity'] === 1 ? '' : 's' ?>

                                    </span>

                                    <small>

                                        <?= (int)$order['item_types'] ?>

                                        product<?= (int)$order['item_types'] === 1 ? '' : 's' ?>

                                    </small>

                                </td>


                                <!-- TOTAL -->

                                <td>

                                    <strong class="om-order-total">

                                        ₱<?= number_format(
                                            (float)$order['total_amount'],
                                            2
                                        ) ?>

                                    </strong>

                                </td>


                                <!-- PAYMENT -->

                                <td>

                                    <span
                                        class="
                                            om-payment-badge
                                            om-payment-<?= foxify_e($order['payment_status']) ?>
                                        "
                                    >

                                        <?= foxify_e(
                                            payment_status_label(
                                                $order['payment_status']
                                            )
                                        ) ?>

                                    </span>

                                </td>


                                <!-- STATUS -->

                                <td>

                                    <span
                                        class="
                                            om-status-badge
                                            om-status-<?= foxify_e($order['order_status']) ?>
                                        "
                                    >

                                        <?= foxify_e(
                                            order_status_label(
                                                $order['order_status']
                                            )
                                        ) ?>

                                    </span>

                                </td>


                                <!-- DATE -->

                                <td>

                                    <span class="om-date">

                                        <?= order_date_label(
                                            $order['created_at']
                                        ) ?>

                                    </span>

                                </td>


                                <!-- ACTION -->

                                <td>

                                    <a
                                        href="order-details.php?id=<?= (int)$order['id'] ?>"
                                        class="om-table-action"
                                    >
                                        VIEW
                                    </a>

                                </td>


                            </tr>


                        <?php endforeach; ?>


                        </tbody>

                    </table>

                </div>


            <?php endif; ?>


        </section>


    </div>

</main>


</body>
</html>