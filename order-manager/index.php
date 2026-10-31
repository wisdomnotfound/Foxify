
<?php

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/auth.php';

$user = foxify_require_active_user(
    $pdo,
    '../login/login.php'
);

// Verify Order Manager permission.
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

// Dashboard statistics.
$statisticsStatement = $pdo->query(
    "SELECT
        COUNT(*) AS total_orders,
        COALESCE(SUM(payment_status = 'unpaid'
            AND order_status != 'cancelled'), 0) AS pending_payment,
        COALESCE(SUM(order_status = 'preparing'), 0) AS preparing,
        COALESCE(SUM(order_status = 'ready'), 0) AS ready_collection,
        COALESCE(SUM(order_status = 'collected'), 0) AS collected
     FROM foxify_orders"
);

$statistics = $statisticsStatement->fetch(PDO::FETCH_ASSOC);

// Recent orders.
$recentOrdersStatement = $pdo->query(
    "SELECT
        o.id,
        o.order_number,
        o.total_amount,
        o.payment_status,
        o.order_status,
        o.created_at,
        u.full_name
     FROM foxify_orders o
     INNER JOIN users u ON u.id = o.user_id
     ORDER BY o.created_at DESC
     LIMIT 5"
);

$recentOrders = $recentOrdersStatement->fetchAll(PDO::FETCH_ASSOC);

function order_manager_status_label(string $status): string
{
    return ucwords(str_replace('_', ' ', $status));
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Order Manager Dashboard | FOXIFY</title>

    <link rel="stylesheet" href="../shop/shop.css">
    <link rel="stylesheet" href="order-manager.css">
</head>

<body class="shop-body order-manager-body">

<header class="shop-header">
    <div class="shop-header-inner">

        <a href="index.php" class="shop-brand">
            <span class="shop-brand-mark">F</span>
            <span class="shop-brand-name">FOXIFY</span>
            <span class="shop-brand-divider">/</span>
            <span class="shop-brand-section">ORDER MANAGER</span>
        </a>

        <nav class="order-manager-nav">
            <a href="index.php" class="active">Dashboard</a>
            <a href="orders.php">Orders</a>
            <a href="products.php">Products</a>
        </nav>

        <form action="../logout.php" method="POST">
            <input
                type="hidden"
                name="csrf_token"
                value="<?= foxify_e(foxify_csrf_token()) ?>"
            >
            <button type="submit" class="shop-logout-button">
                LOG OUT
            </button>
        </form>

    </div>
</header>

<main class="shop-main">

    <section class="products-management">

        <div class="section-heading">
            <div>
                <span class="eyebrow">OPERATIONS OVERVIEW</span>
                <h1>Order Manager Dashboard</h1>
                <p>
                    Welcome back,
                    <?= foxify_e($user['full_name']) ?>.
                    Here's your store activity.
                </p>
            </div>
        </div>

        <div class="product-summary-grid">

            <article class="product-summary-card">
                <span class="summary-label">TOTAL ORDERS</span>
                <strong class="summary-value">
                    <?= number_format((int) $statistics['total_orders']) ?>
                </strong>
            </article>

            <article class="product-summary-card">
                <span class="summary-label">PENDING PAYMENT</span>
                <strong class="summary-value">
                    <?= number_format((int) $statistics['pending_payment']) ?>
                </strong>
            </article>

            <article class="product-summary-card">
                <span class="summary-label">PREPARING</span>
                <strong class="summary-value">
                    <?= number_format((int) $statistics['preparing']) ?>
                </strong>
            </article>

            <article class="product-summary-card">
                <span class="summary-label">READY FOR COLLECTION</span>
                <strong class="summary-value">
                    <?= number_format((int) $statistics['ready_collection']) ?>
                </strong>
            </article>

            <article class="product-summary-card">
                <span class="summary-label">COLLECTED</span>
                <strong class="summary-value">
                    <?= number_format((int) $statistics['collected']) ?>
                </strong>
            </article>

        </div>

        <section class="products-table-card">

            <div class="products-list-heading">
                <div>
                    <span class="eyebrow">LATEST ACTIVITY</span>
                    <h2>Recent Orders</h2>
                </div>

                <a href="orders.php" class="shop-button">
                    VIEW ALL ORDERS →
                </a>
            </div>

            <?php if (empty($recentOrders)): ?>

                <div class="products-empty-state">
                    <h3>No orders yet</h3>
                    <p>New student orders will appear here.</p>
                </div>

            <?php else: ?>

                <div class="product-table-wrapper">
                    <table class="product-table">

                        <thead>
                            <tr>
                                <th>ORDER NUMBER</th>
                                <th>STUDENT</th>
                                <th>TOTAL</th>
                                <th>PAYMENT</th>
                                <th>ORDER STATUS</th>
                                <th>DATE</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($recentOrders as $order): ?>
                                <tr>
                                    <td>
                                        <strong>
                                            <?= foxify_e($order['order_number']) ?>
                                        </strong>
                                    </td>

                                    <td>
                                        <?= foxify_e($order['full_name']) ?>
                                    </td>

                                    <td>
                                        ₱<?= number_format(
                                            (float) $order['total_amount'],
                                            2
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= foxify_e(
                                            order_manager_status_label(
                                                $order['payment_status']
                                            )
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= foxify_e(
                                            order_manager_status_label(
                                                $order['order_status']
                                            )
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= foxify_e(
                                            date(
                                                'M d, Y',
                                                strtotime($order['created_at'])
                                            )
                                        ) ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>

                    </table>
                </div>

            <?php endif; ?>

        </section>

    </section>

</main>

</body>
</html>
