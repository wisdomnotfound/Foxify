
<?php

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/auth.php';

$user = foxify_require_active_user(
    $pdo,
    '../login/login.php'
);

$developerCheck = $pdo->prepare(
    "SELECT 1
     FROM foxify_leadership
     WHERE user_id = :user_id
       AND leadership_position = 'developer'
     LIMIT 1"
);

$developerCheck->execute([
    'user_id' => (int) $user['id'],
]);

$isDeveloper = (bool) $developerCheck->fetch();

if ($isDeveloper || $user['role'] === 'admin') {
    foxify_redirect('../admin/index.php');
}

foxify_redirect('../shop/index.php');
