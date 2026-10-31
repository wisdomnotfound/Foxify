
<?php

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/auth.php';

foxify_require_active_user($pdo, '../login/login.php');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    foxify_redirect('index.php?section=cart');
}

if (!foxify_csrf_valid($_POST['csrf_token'] ?? '')) {
    $_SESSION['shop_flash'] = [
        'type' => 'error',
        'message' => 'Your session expired. Please try again.'
    ];

    foxify_redirect('index.php?section=cart');
}

$userId = (int) ($_SESSION['user_id'] ?? 0);
$preferredOrg = $_SESSION['preferred_org'] ?? null;

if (!in_array($preferredOrg, ['CSS', 'FITS', 'AIMS'], true)) {
    foxify_redirect('select-organization.php');
}

try {
    $pdo->beginTransaction();

    /*
    |--------------------------------------------------------------------------
    | Lock the student's cart
    |--------------------------------------------------------------------------
    */

    $cartStatement = $pdo->prepare("
        SELECT id
        FROM foxify_carts
        WHERE user_id = ?
        LIMIT 1
        FOR UPDATE
    ");

    $cartStatement->execute([$userId]);
    $cart = $cartStatement->fetch(PDO::FETCH_ASSOC);

    if (!$cart) {
        throw new RuntimeException('Your cart is empty.');
    }

    $cartId = (int) $cart['id'];

    /*
    |--------------------------------------------------------------------------
    | Lock cart items
    |--------------------------------------------------------------------------
    */

    $cartItemsStatement = $pdo->prepare("
        SELECT
            id,
            product_id,
            variant_id,
            quantity,
            unit_price
        FROM foxify_cart_items
        WHERE cart_id = ?
        ORDER BY id ASC
        FOR UPDATE
    ");

    $cartItemsStatement->execute([$cartId]);
    $cartItems = $cartItemsStatement->fetchAll(PDO::FETCH_ASSOC);

    if (!$cartItems) {
        throw new RuntimeException('Your cart is empty.');
    }

    $orderItems = [];
    $orderTotal = 0;

    /*
    |--------------------------------------------------------------------------
    | Validate products and reserve inventory
    |--------------------------------------------------------------------------
    */

    $productStatement = $pdo->prepare("
        SELECT
            id,
            product_name,
            description,
            price,
            category,
            organization,
            image,
            stock_quantity,
            status
        FROM foxify_products
        WHERE id = ?
        FOR UPDATE
    ");

    $variantStatement = $pdo->prepare("
        SELECT
            id,
            product_id,
            size,
            stock_quantity
        FROM foxify_product_variants
        WHERE id = ?
          AND product_id = ?
        FOR UPDATE
    ");

    $updateProductStock = $pdo->prepare("
        UPDATE foxify_products
        SET stock_quantity = stock_quantity - ?
        WHERE id = ?
          AND stock_quantity >= ?
    ");

    $updateVariantStock = $pdo->prepare("
        UPDATE foxify_product_variants
        SET stock_quantity = stock_quantity - ?
        WHERE id = ?
          AND stock_quantity >= ?
    ");

    foreach ($cartItems as $cartItem) {
        $productId = (int) $cartItem['product_id'];
        $quantity = (int) $cartItem['quantity'];
        $variantId = $cartItem['variant_id'] !== null
            ? (int) $cartItem['variant_id']
            : null;

        if ($quantity < 1) {
            throw new RuntimeException('An item has an invalid quantity.');
        }

        $productStatement->execute([$productId]);
        $product = $productStatement->fetch(PDO::FETCH_ASSOC);

        if (!$product || $product['status'] !== 'available') {
            throw new RuntimeException(
                'A product in your cart is no longer available.'
            );
        }

        if ($product['organization'] !== $preferredOrg) {
            throw new RuntimeException(
                'A product in your cart does not match your selected organization.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Prevent placing an order with an outdated cart price
        |--------------------------------------------------------------------------
        */

        $currentPrice = (float) $product['price'];
        $cartPrice = (float) $cartItem['unit_price'];

        if (abs($currentPrice - $cartPrice) > 0.009) {
            throw new RuntimeException(
                $product['product_name'] .
                ' has a changed price. Please return to your cart and try again.'
            );
        }

        $isUniform = strtolower(trim($product['category'])) === 'uniform';
        $size = null;

        if ($isUniform) {
            if ($variantId === null) {
                throw new RuntimeException(
                    $product['product_name'] . ' requires a size selection.'
                );
            }

            $variantStatement->execute([$variantId, $productId]);
            $variant = $variantStatement->fetch(PDO::FETCH_ASSOC);

            if (!$variant) {
                throw new RuntimeException(
                    'An invalid size selection was found in your cart.'
                );
            }

            if ((int) $variant['stock_quantity'] < $quantity) {
                throw new RuntimeException(
                    $product['product_name'] .
                    ' in size ' . $variant['size'] .
                    ' does not have enough stock.'
                );
            }

            $updateVariantStock->execute([
                $quantity,
                $variantId,
                $quantity
            ]);

            if ($updateVariantStock->rowCount() !== 1) {
                throw new RuntimeException(
                    'Unable to reserve uniform inventory. Please try again.'
                );
            }

            $size = $variant['size'];

        } else {
            if ($variantId !== null) {
                throw new RuntimeException(
                    'An invalid product option was found in your cart.'
                );
            }

            if ((int) $product['stock_quantity'] < $quantity) {
                throw new RuntimeException(
                    $product['product_name'] .
                    ' does not have enough stock.'
                );
            }

            $updateProductStock->execute([
                $quantity,
                $productId,
                $quantity
            ]);

            if ($updateProductStock->rowCount() !== 1) {
                throw new RuntimeException(
                    'Unable to reserve product inventory. Please try again.'
                );
            }
        }

        $unitPrice = $currentPrice;
        $lineTotal = $unitPrice * $quantity;

        $orderTotal += $lineTotal;

        $orderItems[] = [
            'product_id' => $productId,
            'variant_id' => $variantId,
            'product_name' => $product['product_name'],
            'category' => $product['category'],
            'organization' => $product['organization'],
            'size' => $size,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'subtotal' => $lineTotal
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Create the order
    |--------------------------------------------------------------------------
    */

    $orderNumber = 'FOX-' .
        date('Ymd') . '-' .
        strtoupper(bin2hex(random_bytes(4)));

    $createOrderStatement = $pdo->prepare("
        INSERT INTO foxify_orders (
            order_number,
            user_id,
            total_amount,
            payment_method,
            payment_status,
            order_status
        ) VALUES (?, ?, ?, 'cash', 'unpaid', 'pending')
    ");

    $createOrderStatement->execute([
        $orderNumber,
        $userId,
        $orderTotal
    ]);

    $orderId = (int) $pdo->lastInsertId();

    /*
    |--------------------------------------------------------------------------
    | Save order item snapshots
    |--------------------------------------------------------------------------
    */

    $createOrderItemStatement = $pdo->prepare("
        INSERT INTO foxify_order_items (
            order_id,
            product_id,
            variant_id,
            product_name,
            category,
            organization,
            size,
            quantity,
            unit_price,
            subtotal
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    foreach ($orderItems as $item) {
        $createOrderItemStatement->execute([
            $orderId,
            $item['product_id'],
            $item['variant_id'],
            $item['product_name'],
            $item['category'],
            $item['organization'],
            $item['size'],
            $item['quantity'],
            $item['unit_price'],
            $item['subtotal']
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Create in-app notification
    |--------------------------------------------------------------------------
    */

    $notificationTitle = 'Order placed successfully';

    $notificationMessage =
        'Your order ' . $orderNumber .
        ' has been placed. Please pay the Order Manager in cash. ' .
        'Your order is currently unpaid.';

    $notificationStatement = $pdo->prepare("
        INSERT INTO foxify_notifications (
            user_id,
            order_id,
            notification_type,
            title,
            message,
            email_status
        ) VALUES (?, ?, 'order_placed', ?, ?, 'pending')
    ");

    $notificationStatement->execute([
        $userId,
        $orderId,
        $notificationTitle,
        $notificationMessage
    ]);

    /*
    |--------------------------------------------------------------------------
    | Clear cart
    |--------------------------------------------------------------------------
    */

    $clearCartStatement = $pdo->prepare("
        DELETE FROM foxify_cart_items
        WHERE cart_id = ?
    ");

    $clearCartStatement->execute([$cartId]);

    /*
    |--------------------------------------------------------------------------
    | Commit everything
    |--------------------------------------------------------------------------
    */

    $pdo->commit();

    $_SESSION['shop_flash'] = [
        'type' => 'success',
        'message' => 'Your order ' . $orderNumber .
            ' has been placed successfully. Please pay the Order Manager in cash.'
    ];

    foxify_redirect('index.php?section=orders');

} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'FOXIFY order placement error: ' . $exception->getMessage()
    );

    $_SESSION['shop_flash'] = [
        'type' => 'error',
        'message' => $exception instanceof RuntimeException
            ? $exception->getMessage()
            : 'We could not place your order. Please try again.'
    ];

    foxify_redirect('index.php?section=cart');
}
