
<?php



/*
|--------------------------------------------------------------------------
| FOXIFY - SHOPPING CART ACTIONS
|--------------------------------------------------------------------------
| Handles adding products, updating quantities, and removing cart items.
*/

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/auth.php';

/*
|--------------------------------------------------------------------------
| AUTHENTICATION
|--------------------------------------------------------------------------
*/

$user = foxify_require_active_user(
    $pdo,
    '../login/login.php'
);

$userId = (int) $user['id'];
$preferredOrg = $user['preferred_org'] ?? null;

if (!$preferredOrg) {
    foxify_redirect('select-organization.php');
}

/*
|--------------------------------------------------------------------------
| HELPER FUNCTIONS
|--------------------------------------------------------------------------
*/

function foxify_cart_redirect(
    string $message,
    string $type = 'success',
    string $section = 'cart'
): void {
    $_SESSION['shop_flash'] = [
        'message' => $message,
        'type' => $type,
    ];

    foxify_redirect('index.php?section=' . urlencode($section));
}

function foxify_cart_integer(mixed $value): int|false
{
    return filter_var(
        $value,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );
}

/*
|--------------------------------------------------------------------------
| REQUEST VALIDATION
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    foxify_redirect('index.php');
}

if (!foxify_csrf_valid($_POST['csrf_token'] ?? null)) {
    foxify_cart_redirect(
        'Your session expired. Please try again.',
        'error',
        'store'
    );
}

$action = $_POST['action'] ?? '';

if (!in_array($action, ['add', 'update', 'remove'], true)) {
    foxify_cart_redirect(
        'Invalid cart action.',
        'error'
    );
}

try {

    /*
    |--------------------------------------------------------------------------
    | REMOVE CART ITEM
    |--------------------------------------------------------------------------
    */

    if ($action === 'remove') {
        $itemId = foxify_cart_integer($_POST['item_id'] ?? null);

        if ($itemId === false) {
            foxify_cart_redirect(
                'Invalid cart item.',
                'error'
            );
        }

        $statement = $pdo->prepare(
            'DELETE ci
             FROM foxify_cart_items ci
             INNER JOIN foxify_carts c
                ON c.id = ci.cart_id
             WHERE ci.id = :item_id
               AND c.user_id = :user_id'
        );

        $statement->execute([
            'item_id' => $itemId,
            'user_id' => $userId,
        ]);

        foxify_cart_redirect(
            $statement->rowCount() > 0
                ? 'Item removed from your cart.'
                : 'Cart item could not be found.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE CART ITEM QUANTITY
    |--------------------------------------------------------------------------
    */

    if ($action === 'update') {
        $itemId = foxify_cart_integer($_POST['item_id'] ?? null);
        $quantity = foxify_cart_integer($_POST['quantity'] ?? null);

        if ($itemId === false || $quantity === false) {
            foxify_cart_redirect(
                'Please enter a valid quantity.',
                'error'
            );
        }

        $pdo->beginTransaction();

        // Lock the user's cart item.
        $statement = $pdo->prepare(
            'SELECT
                ci.id,
                ci.product_id,
                ci.variant_id,
                ci.cart_id
             FROM foxify_cart_items ci
             INNER JOIN foxify_carts c
                ON c.id = ci.cart_id
             WHERE ci.id = :item_id
               AND c.user_id = :user_id
             LIMIT 1
             FOR UPDATE'
        );

        $statement->execute([
            'item_id' => $itemId,
            'user_id' => $userId,
        ]);

        $item = $statement->fetch();

        if (!$item) {
            $pdo->rollBack();

            foxify_cart_redirect(
                'Cart item could not be found.',
                'error'
            );
        }

        // Lock the product and verify its organization and status.
        $statement = $pdo->prepare(
            'SELECT
                id,
                category,
                organization,
                status,
                stock_quantity
             FROM foxify_products
             WHERE id = :product_id
             LIMIT 1
             FOR UPDATE'
        );

        $statement->execute([
            'product_id' => $item['product_id'],
        ]);

        $product = $statement->fetch();

        if (
            !$product ||
            $product['status'] !== 'available' ||
            $product['organization'] !== $preferredOrg
        ) {
            $pdo->rollBack();

            foxify_cart_redirect(
                'This product is no longer available.',
                'error'
            );
        }

        $isUniform = (
            strtolower(trim((string) $product['category'])) === 'uniform'
        );

        if ($isUniform) {

            if ($item['variant_id'] === null) {
                $pdo->rollBack();

                foxify_cart_redirect(
                    'This uniform has no selected size.',
                    'error'
                );
            }

            $statement = $pdo->prepare(
                'SELECT stock_quantity
                 FROM foxify_product_variants
                 WHERE id = :variant_id
                   AND product_id = :product_id
                 LIMIT 1
                 FOR UPDATE'
            );

            $statement->execute([
                'variant_id' => $item['variant_id'],
                'product_id' => $product['id'],
            ]);

            $variant = $statement->fetch();

            if (!$variant) {
                $pdo->rollBack();

                foxify_cart_redirect(
                    'The selected size is no longer available.',
                    'error'
                );
            }

            $availableStock = (int) $variant['stock_quantity'];

        } else {

            if ($item['variant_id'] !== null) {
                $pdo->rollBack();

                foxify_cart_redirect(
                    'Invalid product variant.',
                    'error'
                );
            }

            $availableStock = (int) $product['stock_quantity'];
        }

        if ($quantity > $availableStock) {
            $pdo->rollBack();

            foxify_cart_redirect(
                'Only ' . $availableStock . ' item(s) are currently in stock.',
                'error'
            );
        }

        $statement = $pdo->prepare(
            'UPDATE foxify_cart_items
             SET quantity = :quantity
             WHERE id = :item_id'
        );

        $statement->execute([
            'quantity' => $quantity,
            'item_id' => $itemId,
        ]);

        $pdo->commit();

        foxify_cart_redirect('Cart quantity updated.');
    }

    /*
    |--------------------------------------------------------------------------
    | ADD PRODUCT TO CART
    |--------------------------------------------------------------------------
    */

    $productId = foxify_cart_integer($_POST['product_id'] ?? null);
    $quantity = foxify_cart_integer($_POST['quantity'] ?? 1);

    $variantId = null;

    if (
        isset($_POST['variant_id']) &&
        $_POST['variant_id'] !== ''
    ) {
        $variantId = foxify_cart_integer($_POST['variant_id']);

        if ($variantId === false) {
            foxify_cart_redirect(
                'Please select a valid size.',
                'error',
                'store'
            );
        }
    }

    if ($productId === false || $quantity === false) {
        foxify_cart_redirect(
            'Please select a valid product and quantity.',
            'error',
            'store'
        );
    }

    $pdo->beginTransaction();

    // Lock and validate the product.
    $statement = $pdo->prepare(
        'SELECT
            id,
            product_name,
            category,
            organization,
            price,
            status,
            stock_quantity
         FROM foxify_products
         WHERE id = :product_id
         LIMIT 1
         FOR UPDATE'
    );

    $statement->execute([
        'product_id' => $productId,
    ]);

    $product = $statement->fetch();

    if (
        !$product ||
        $product['status'] !== 'available' ||
        $product['organization'] !== $preferredOrg
    ) {
        $pdo->rollBack();

        foxify_cart_redirect(
            'This product is unavailable.',
            'error',
            'store'
        );
    }

    $isUniform = (
        strtolower(trim((string) $product['category'])) === 'uniform'
    );

    /*
    |--------------------------------------------------------------------------
    | VALIDATE INVENTORY
    |--------------------------------------------------------------------------
    */

    if ($isUniform) {

        if ($variantId === null) {
            $pdo->rollBack();

            foxify_cart_redirect(
                'Please select a uniform size.',
                'error',
                'store'
            );
        }

        $statement = $pdo->prepare(
            'SELECT id, size, stock_quantity
             FROM foxify_product_variants
             WHERE id = :variant_id
               AND product_id = :product_id
             LIMIT 1
             FOR UPDATE'
        );

        $statement->execute([
            'variant_id' => $variantId,
            'product_id' => $productId,
        ]);

        $variant = $statement->fetch();

        if (!$variant) {
            $pdo->rollBack();

            foxify_cart_redirect(
                'The selected size does not belong to this product.',
                'error',
                'store'
            );
        }

        $availableStock = (int) $variant['stock_quantity'];

    } else {

        if ($variantId !== null) {
            $pdo->rollBack();

            foxify_cart_redirect(
                'This product does not have size variants.',
                'error',
                'store'
            );
        }

        $availableStock = (int) $product['stock_quantity'];
    }

    if ($availableStock < 1) {
        $pdo->rollBack();

        foxify_cart_redirect(
            'This product is currently out of stock.',
            'error',
            'store'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | GET OR CREATE USER CART
    |--------------------------------------------------------------------------
    */

    $statement = $pdo->prepare(
        'INSERT INTO foxify_carts (user_id)
         VALUES (:user_id)
         ON DUPLICATE KEY UPDATE
            id = LAST_INSERT_ID(id)'
    );

    $statement->execute([
        'user_id' => $userId,
    ]);

    $cartId = (int) $pdo->lastInsertId();

    /*
    |--------------------------------------------------------------------------
    | CHECK FOR AN EXISTING CART ITEM
    |--------------------------------------------------------------------------
    */

    if ($variantId === null) {

        $statement = $pdo->prepare(
            'SELECT id, quantity
             FROM foxify_cart_items
             WHERE cart_id = :cart_id
               AND product_id = :product_id
               AND variant_id IS NULL
             LIMIT 1
             FOR UPDATE'
        );

        $statement->execute([
            'cart_id' => $cartId,
            'product_id' => $productId,
        ]);

    } else {

        $statement = $pdo->prepare(
            'SELECT id, quantity
             FROM foxify_cart_items
             WHERE cart_id = :cart_id
               AND product_id = :product_id
               AND variant_id = :variant_id
             LIMIT 1
             FOR UPDATE'
        );

        $statement->execute([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'variant_id' => $variantId,
        ]);
    }

    $existingItem = $statement->fetch();

    $newQuantity = $quantity;

    if ($existingItem) {
        $newQuantity += (int) $existingItem['quantity'];
    }

    if ($newQuantity > $availableStock) {
        $pdo->rollBack();

        foxify_cart_redirect(
            'You cannot add that many. Only ' .
            $availableStock .
            ' item(s) are in stock.',
            'error',
            'store'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | INSERT OR UPDATE CART ITEM
    |--------------------------------------------------------------------------
    */

    if ($existingItem) {

        $statement = $pdo->prepare(
            'UPDATE foxify_cart_items
             SET quantity = :quantity
             WHERE id = :item_id'
        );

        $statement->execute([
            'quantity' => $newQuantity,
            'item_id' => $existingItem['id'],
        ]);

    } else {

        $statement = $pdo->prepare(
            'INSERT INTO foxify_cart_items (
                cart_id,
                product_id,
                variant_id,
                quantity,
                unit_price
             ) VALUES (
                :cart_id,
                :product_id,
                :variant_id,
                :quantity,
                :unit_price
             )'
        );

        $statement->execute([
            'cart_id' => $cartId,
            'product_id' => $productId,
            'variant_id' => $variantId,
            'quantity' => $quantity,
            'unit_price' => $product['price'],
        ]);
    }

    $pdo->commit();

    foxify_cart_redirect(
        $product['product_name'] . ' added to your cart.',
        'success',
        'store'
    );

} catch (Throwable $exception) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'FOXIFY cart action failed: ' . $exception->getMessage()
    );

    foxify_cart_redirect(
        'Something went wrong. Please try again.',
        'error'
    );
}
