
<?php
require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/auth.php';

foxify_require_active_user($pdo, '../login/login.php');

$preferredOrg = $_SESSION['preferred_org'] ?? null;

if (!in_array($preferredOrg, ['CSS', 'FITS', 'AIMS'], true)) {
    foxify_redirect('select-organization.php');
}

$userId = (int) $_SESSION['user_id'];

/*
|--------------------------------------------------------------------------
| Find the student's cart
|--------------------------------------------------------------------------
*/

$cartStatement = $pdo->prepare("
    SELECT id
    FROM foxify_carts
    WHERE user_id = ?
    LIMIT 1
");
$cartStatement->execute([$userId]);

$cart = $cartStatement->fetch(PDO::FETCH_ASSOC);

if (!$cart) {
    $_SESSION['shop_flash'] = [
        'type' => 'error',
        'message' => 'Your cart is empty.'
    ];

    foxify_redirect('index.php?section=cart');
}

$cartId = (int) $cart['id'];

/*
|--------------------------------------------------------------------------
| Load cart items
|--------------------------------------------------------------------------
*/

$itemStatement = $pdo->prepare("
    SELECT
        ci.id AS cart_item_id,
        ci.product_id,
        ci.variant_id,
        ci.quantity,
        ci.unit_price,
        p.product_name,
        p.category,
        p.image,
        p.organization,
        p.status,
        pv.size
    FROM foxify_cart_items ci
    INNER JOIN foxify_products p
        ON p.id = ci.product_id
    LEFT JOIN foxify_product_variants pv
        ON pv.id = ci.variant_id
    WHERE ci.cart_id = ?
    ORDER BY ci.created_at ASC
");

$itemStatement->execute([$cartId]);
$cartItems = $itemStatement->fetchAll(PDO::FETCH_ASSOC);

if (!$cartItems) {
    $_SESSION['shop_flash'] = [
        'type' => 'error',
        'message' => 'Your cart is empty.'
    ];

    foxify_redirect('index.php?section=cart');
}

/*
|--------------------------------------------------------------------------
| Calculate subtotal
|--------------------------------------------------------------------------
*/

$subtotal = 0;

foreach ($cartItems as $item) {
    $subtotal += (float) $item['unit_price'] * (int) $item['quantity'];
}

/*
|--------------------------------------------------------------------------
| Validate items before displaying checkout
|--------------------------------------------------------------------------
*/

$checkoutErrors = [];

foreach ($cartItems as $item) {
    if ($item['status'] !== 'available') {
        $checkoutErrors[] = $item['product_name'] . ' is currently unavailable.';
    }

    if ($item['organization'] !== $preferredOrg) {
        $checkoutErrors[] = $item['product_name'] . ' does not belong to your selected organization.';
    }

    $isUniform = strtolower(trim($item['category'])) === 'uniform';

    if ($isUniform && (!$item['variant_id'] || !$item['size'])) {
        $checkoutErrors[] = $item['product_name'] . ' is missing its selected size.';
    }

    if (!$isUniform && $item['variant_id'] !== null) {
        $checkoutErrors[] = $item['product_name'] . ' has an invalid product option.';
    }
}

$pageTitle = 'Checkout — FOXIFY';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= foxify_e($pageTitle) ?></title>
    <link rel="stylesheet" href="shop.css">
</head>

<body class="shop-page">

    <main class="shop-main">

        <div class="shop-section-header">
            <div>
                <p class="shop-eyebrow">ORDER REVIEW</p>
                <h1>Checkout</h1>
                <p>Review your merchandise before placing your order.</p>
            </div>

            <a href="index.php?section=cart" class="shop-button shop-button-secondary">
                Back to Cart
            </a>
        </div>

        <?php if (!empty($checkoutErrors)): ?>
            <div class="shop-alert shop-alert-error">
                <strong>Please review your cart.</strong>

                <ul>
                    <?php foreach ($checkoutErrors as $error): ?>
                        <li><?= foxify_e($error) ?></li>
                    <?php endforeach; ?>
                </ul>

                <a href="index.php?section=cart">Return to your cart</a>
            </div>
        <?php endif; ?>

        <div class="checkout-layout">

            <section class="checkout-items">
                <h2>Order Summary</h2>

                <?php foreach ($cartItems as $item): ?>
                    <?php
                    $lineTotal =
                        (float) $item['unit_price'] * (int) $item['quantity'];
                    ?>

                    <article class="checkout-item">

                        <div class="checkout-item-image">
                            <?php if (!empty($item['image'])): ?>
                                <img
                                    src="../images/products/<?= rawurlencode($item['image']) ?>"
                                    alt="<?= foxify_e($item['product_name']) ?>"
                                >
                            <?php else: ?>
                                <div class="checkout-no-image">FOXIFY</div>
                            <?php endif; ?>
                        </div>

                        <div class="checkout-item-details">
                            <h3><?= foxify_e($item['product_name']) ?></h3>

                            <p><?= foxify_e($item['category']) ?></p>

                            <?php if (!empty($item['size'])): ?>
                                <p>Size: <?= foxify_e($item['size']) ?></p>
                            <?php endif; ?>

                            <p>Quantity: <?= (int) $item['quantity'] ?></p>
                        </div>

                        <strong>
                            ₱<?= number_format($lineTotal, 2) ?>
                        </strong>

                    </article>
                <?php endforeach; ?>

            </section>

            <aside class="checkout-panel">

                <h2>Payment Details</h2>

                <div class="checkout-total-row">
                    <span>Merchandise subtotal</span>
                    <strong>₱<?= number_format($subtotal, 2) ?></strong>
                </div>

                <div class="checkout-total-row">
                    <span>Shipping</span>
                    <strong>₱0.00</strong>
                </div>

                <div class="checkout-grand-total">
                    <span>Total</span>
                    <strong>₱<?= number_format($subtotal, 2) ?></strong>
                </div>

                <div class="checkout-payment-info">
                    <p class="shop-eyebrow">PAYMENT METHOD</p>
                    <h3>Cash — In Person</h3>
                    <p>
                        Pay the Order Manager directly in cash.
                        Online payments are not accepted.
                    </p>
                </div>

                <div class="checkout-payment-info">
                    <p class="shop-eyebrow">COLLECTION</p>
                    <h3>Direct Collection</h3>
                    <p>
                        Collect your merchandise from the Order Manager
                        after your order is marked ready.
                    </p>
                </div>

                <?php if (empty($checkoutErrors)): ?>
                    <form action="place-order.php" method="POST">
                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= foxify_e(foxify_csrf_token()) ?>"
                        >

                        <button type="submit" class="shop-button shop-button-primary checkout-submit">
                            Place Order
                        </button>
                    </form>
                <?php else: ?>
                    <button
                        type="button"
                        class="shop-button shop-button-primary checkout-submit"
                        disabled
                    >
                        Resolve Cart Issues
                    </button>
                <?php endif; ?>

                <p class="checkout-note">
                    Your order will be saved as unpaid.
                    The Order Manager will confirm your payment after
                    receiving your cash payment.
                </p>

            </aside>

        </div>

    </main>

</body>
</html>
