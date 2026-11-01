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
| Filters
|--------------------------------------------------------------------------
*/
$orderStatus = trim((string)($_GET['order_status'] ?? ''));
$paymentStatus = trim((string)($_GET['payment_status'] ?? ''));
$search = trim((string)($_GET['q'] ?? ''));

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

if (mb_strlen($search) > 100) {
    $search = mb_substr($search, 0, 100);
}

/*
|--------------------------------------------------------------------------
| Build WHERE Clause
|--------------------------------------------------------------------------
*/
$where = [];
$params = [];

if ($orderStatus !== '') {
    $where[] = 'o.order_status = :order_status';
    $params['order_status'] = $orderStatus;
}

if ($paymentStatus !== '') {
    $where[] = 'o.payment_status = :payment_status';
    $params['payment_status'] = $paymentStatus;
}

/*
|--------------------------------------------------------------------------
| Student / Order Search
|--------------------------------------------------------------------------
*/
if ($search !== '') {
    $where[] = '(
        o.order_number LIKE :search_order_number
        OR u.full_name LIKE :search_full_name
        OR u.student_id LIKE :search_student_id
        OR u.email LIKE :search_email
    )';

    $searchValue = '%' . $search . '%';

    $params['search_order_number'] = $searchValue;
    $params['search_full_name'] = $searchValue;
    $params['search_student_id'] = $searchValue;
    $params['search_email'] = $searchValue;
}

$whereSql = '';

if ($where) {
    $whereSql = 'WHERE ' . implode(' AND ', $where);
}

/*
|--------------------------------------------------------------------------
| Orders
|--------------------------------------------------------------------------
*/
$orderSql = "
    SELECT
        o.id,
        o.order_number,
        o.total_amount,
        o.payment_method,
        o.payment_status,
        o.order_status,
        o.created_at,

        u.full_name,
        u.student_id,
        u.email,

        (
            SELECT COALESCE(SUM(oi.quantity), 0)
            FROM foxify_order_items oi
            WHERE oi.order_id = o.id
        ) AS item_quantity,

        (
            SELECT COUNT(*)
            FROM foxify_order_items oi
            WHERE oi.order_id = o.id
        ) AS item_types

    FROM foxify_orders o

    INNER JOIN users u
        ON u.id = o.user_id

    {$whereSql}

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
";

$orderStmt = $pdo->prepare($orderSql);
$orderStmt->execute($params);
$orders = $orderStmt->fetchAll();

/*
|--------------------------------------------------------------------------
| Summary Statistics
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

$summary = $summaryStmt->fetch() ?: [
    'total_orders' => 0,
    'pending_orders' => 0,
    'unpaid_orders' => 0,
    'preparing_orders' => 0,
    'ready_orders' => 0,
];

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/
function order_status_label(string $status): string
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
        return htmlspecialchars($date, ENT_QUOTES, 'UTF-8');
    }

    return date('M d, Y', $timestamp)
        . '<br>'
        . '<span class="om-date-time">'
        . date('h:i A', $timestamp)
        . '</span>';
}

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

$currentSearch = e($search);
$currentOrderStatus = e($orderStatus);
$currentPaymentStatus = e($paymentStatus);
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

  <link rel="stylesheet" href="../shop/shop.css">
<link rel="stylesheet" href="css/order-manager-base.css?v=1">
<link rel="stylesheet" href="css/order-manager-orders.css?v=1">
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

            <span class="shop-brand-divider"></span>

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
                Logout
            </button>

        </form>

    </div>

</header>

<main class="om-main">

    <section class="om-page-heading">

        <div>
            <span class="om-eyebrow">
                ORDER MANAGEMENT
            </span>

            <h1>
                Orders
            </h1>

            <p>
                Review student orders and manage their fulfillment status.
            </p>
        </div>

    </section>

    <!-- =========================================================
         STATISTICS
    ========================================================== -->

    <section class="om-stats">

        <div class="om-stat-card">

            <div class="om-stat-label">
                Total Orders
            </div>

            <div class="om-stat-value">
                <?= (int)$summary['total_orders'] ?>
            </div>

            <div class="om-stat-description">
                All student orders
            </div>

        </div>

        <div class="om-stat-card om-stat-pending">

            <div class="om-stat-label">
                Pending
            </div>

            <div class="om-stat-value">
                <?= (int)$summary['pending_orders'] ?>
            </div>

            <div class="om-stat-description">
                Awaiting processing
            </div>

        </div>

        <div class="om-stat-card om-stat-unpaid">

            <div class="om-stat-label">
                Unpaid
            </div>

            <div class="om-stat-value">
                <?= (int)$summary['unpaid_orders'] ?>
            </div>

            <div class="om-stat-description">
                Cash collection
            </div>

        </div>

        <div class="om-stat-card om-stat-processing">

            <div class="om-stat-label">
                Processing
            </div>

            <div class="om-stat-value">
                <?= (int)$summary['preparing_orders'] ?>
            </div>

            <div class="om-stat-description">
                Currently being prepared
            </div>

        </div>

        <div class="om-stat-card om-stat-ready">

            <div class="om-stat-label">
                Ready
            </div>

            <div class="om-stat-value">
                <?= (int)$summary['ready_orders'] ?>
            </div>

            <div class="om-stat-description">
                Waiting for collection
            </div>

        </div>

    </section>

    <!-- =========================================================
         SEARCH + FILTERS
    ========================================================== -->

    <section class="om-filter-panel">

        <form
            method="GET"
            action="orders.php"
            class="om-filter-form"
        >

            <div class="om-search-wrapper">

                <label for="order-search">
                    Search Student / Order
                </label>

                <div class="om-search-box">

                    <span class="om-search-icon">
                        ⌕
                    </span>

                    <input
                        type="search"
                        id="order-search"
                        name="q"
                        value="<?= $currentSearch ?>"
                        placeholder="Name, Student ID, email, or order number..."
                        autocomplete="off"
                    >

                </div>

            </div>

            <div class="om-filter-field">

                <label for="order-status">
                    Order Status
                </label>

                <select
                    id="order-status"
                    name="order_status"
                >

                    <option value="">
                        All statuses
                    </option>

                    <option
                        value="pending"
                        <?= $orderStatus === 'pending' ? 'selected' : '' ?>
                    >
                        Pending
                    </option>

                    <option
                        value="preparing"
                        <?= $orderStatus === 'preparing' ? 'selected' : '' ?>
                    >
                        Processing
                    </option>

                    <option
                        value="ready"
                        <?= $orderStatus === 'ready' ? 'selected' : '' ?>
                    >
                        Ready
                    </option>

                    <option
                        value="collected"
                        <?= $orderStatus === 'collected' ? 'selected' : '' ?>
                    >
                        Collected
                    </option>

                    <option
                        value="cancelled"
                        <?= $orderStatus === 'cancelled' ? 'selected' : '' ?>
                    >
                        Cancelled
                    </option>

                </select>

            </div>

            <div class="om-filter-field">

                <label for="payment-status">
                    Payment
                </label>

                <select
                    id="payment-status"
                    name="payment_status"
                >

                    <option value="">
                        All payments
                    </option>

                    <option
                        value="unpaid"
                        <?= $paymentStatus === 'unpaid' ? 'selected' : '' ?>
                    >
                        Unpaid
                    </option>

                    <option
                        value="paid"
                        <?= $paymentStatus === 'paid' ? 'selected' : '' ?>
                    >
                        Paid
                    </option>

                </select>

            </div>

            <div class="om-filter-actions">

                <button
                    type="submit"
                    class="om-btn om-btn-primary"
                >
                    Search
                </button>

                <a
                    href="orders.php"
                    class="om-btn om-btn-secondary"
                >
                    Clear
                </a>

            </div>

        </form>

        <?php if ($search !== ''): ?>

            <div class="om-search-result">

                Searching for:
                <strong><?= e($search) ?></strong>

                <span>
                    <?= count($orders) ?>
                    result<?= count($orders) === 1 ? '' : 's' ?>
                </span>

            </div>

        <?php endif; ?>

    </section>

    <!-- =========================================================
         ORDERS TABLE
    ========================================================== -->

    <section class="om-panel">

        <div class="om-panel-header">

            <div>
                <span class="om-panel-eyebrow">
                    ORDER QUEUE
                </span>

                <h2>
                    Student Orders
                </h2>
            </div>

            <span class="om-order-count">
                <?= count($orders) ?>
                order<?= count($orders) === 1 ? '' : 's' ?>
            </span>

        </div>

        <?php if (!$orders): ?>

            <div class="om-empty-state">

                <div class="om-empty-icon">
                    —
                </div>

                <h3>
                    No orders found
                </h3>

                <p>
                    Try changing your search or filters.
                </p>

            </div>

        <?php else: ?>

            <div class="om-table-wrapper">

                <table class="om-orders-table">

                    <thead>

                        <tr>
                            <th>ORDER</th>
                            <th>STUDENT</th>
                            <th>ITEMS</th>
                            <th>TOTAL</th>
                            <th>PAYMENT</th>
                            <th>STATUS</th>
                            <th>DATE</th>
                            <th>ACTION</th>
                        </tr>

                    </thead>

                    <tbody>

                    <?php foreach ($orders as $order): ?>

                        <?php
                        $status = (string)$order['order_status'];
                        $payment = (string)$order['payment_status'];

                        $statusClass = match ($status) {
                            'pending' => 'status-pending',
                            'preparing' => 'status-processing',
                            'ready' => 'status-ready',
                            'collected' => 'status-collected',
                            'cancelled' => 'status-cancelled',
                            default => '',
                        };

                        $paymentClass = $payment === 'paid'
                            ? 'payment-paid'
                            : 'payment-unpaid';
                        ?>

                        <tr>

                            <td>

                                <div class="om-order-number">
                                    <?= e((string)$order['order_number']) ?>
                                </div>

                                <div class="om-payment-method">
                                    <?= e(ucfirst((string)$order['payment_method'])) ?>
                                </div>

                            </td>

                            <td>

                                <div class="om-student-name">
                                    <?= e((string)$order['full_name']) ?>
                                </div>

                                <div class="om-student-id">

                                    <?php if (!empty($order['student_id'])): ?>

                                        <?= e((string)$order['student_id']) ?>

                                    <?php else: ?>

                                        <?= e((string)$order['email']) ?>

                                    <?php endif; ?>

                                </div>

                            </td>

                            <td>

                                <strong>
                                    <?= (int)$order['item_quantity'] ?>
                                </strong>

                                <span class="om-item-label">
                                    item<?= (int)$order['item_quantity'] === 1 ? '' : 's' ?>
                                </span>

                            </td>

                            <td>

                                <strong class="om-total">
                                    ₱<?= number_format((float)$order['total_amount'], 2) ?>
                                </strong>

                            </td>

                            <td>

                                <span class="om-payment-badge <?= $paymentClass ?>">
                                    <?= e(payment_status_label($payment)) ?>
                                </span>

                            </td>

                            <td>

                                <span class="om-status-badge <?= $statusClass ?>">
                                    <?= e(order_status_label($status)) ?>
                                </span>

                            </td>

                            <td class="om-date">

                                <?= order_date_label((string)$order['created_at']) ?>

                            </td>

                            <td>

                                <a
                                    href="order-details.php?id=<?= (int)$order['id'] ?>"
                                    class="om-view-order"
                                >
                                    View Order
                                </a>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        <?php endif; ?>

    </section>

</main>

</body>
</html>