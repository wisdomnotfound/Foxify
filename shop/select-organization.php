
<?php



/*
|--------------------------------------------------------------------------
| FOXIFY - ORGANIZATION SELECTION ACCESS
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
| REDIRECT ADMINISTRATORS
|--------------------------------------------------------------------------
*/

if ($user['role'] === 'admin') {
    foxify_redirect('../admin/index.php');
}

/*
|--------------------------------------------------------------------------
| ORGANIZATION OPTIONS
|--------------------------------------------------------------------------
*/



$organizations = [
    'CSS' => [
        'name' => 'Computer Science Society',
        'color' => '#39d353',
        'description' => 'Explore merchandise representing the Computer Science Society.',
    ],
    'FITS' => [
        'name' => 'Future Information Technologist Society',
        'color' => '#3b82f6',
        'description' => 'Discover merchandise representing FITS.',
    ],
    'AIMS' => [
        'name' => 'Analyst and Information Managers Society',
        'color' => '#14b8a6',
        'description' => 'Explore merchandise representing AIMS.',
    ],
];

$isChanging = (
    isset($_GET['change']) &&
    $_GET['change'] === '1'
);

/*
|--------------------------------------------------------------------------
| A saved preference skips the selection page.
| The Settings page can open it again with ?change=1.
|--------------------------------------------------------------------------
*/

if ($user['preferred_org'] !== null && !$isChanging) {
    foxify_redirect('index.php');
}

$errors = [];
$selectedOrg = is_string($user['preferred_org'])
    ? $user['preferred_org']
    : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $postedOrg = $_POST['preferred_org'] ?? '';

    $selectedOrg = is_string($postedOrg)
        ? $postedOrg
        : '';

    if (!foxify_csrf_valid($_POST['csrf_token'] ?? null)) {

        $errors[] = 'Your session expired. Please refresh the page and try again.';

    } elseif (!array_key_exists($selectedOrg, $organizations)) {

        $errors[] = 'Please select a valid organization.';

    } else {

        try {

            $updatePreference = $pdo->prepare(
                'UPDATE users
                 SET preferred_org = :preferred_org
                 WHERE id = :id
                   AND status = :status'
            );

            $updatePreference->execute([
                'preferred_org' => $selectedOrg,
                'id' => (int) $user['id'],
                'status' => 'active',
            ]);

            $_SESSION['preferred_org'] = $selectedOrg;

            $_SESSION['flash_success'] =
                'Your organization preference has been saved.';

            foxify_redirect('index.php');

        } catch (PDOException $exception) {

            error_log(
                'Foxify organization preference error: ' .
                $exception->getMessage()
            );

            $errors[] =
                'We could not save your preference. Please try again.';
        }
    }
}

$formAction = $isChanging
    ? 'select-organization.php?change=1'
    : 'select-organization.php';

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#111111">

    <title>Choose Your Organization — FOXIFY</title>

    <link rel="stylesheet" href="shop.css">
</head>
<body class="shop-body">

    <header class="shop-header selection-header">

        <a class="shop-brand" href="../index.html" aria-label="Foxify home">
            <span class="shop-brand-mark">F</span>
            <span>FOXIFY</span>
        </a>

        <span class="header-system-label">
            ACCOUNT SETUP / ORGANIZATION
        </span>

    </header>


    <main class="selection-main">

        <div class="selection-heading">

            <p class="shop-eyebrow">
                FOXIFY / PERSONALIZE YOUR STORE
            </p>

            <h1>
                WHO DO YOU<br>
                <span>REPRESENT?</span>
            </h1>

            <p>
                Welcome, <?= foxify_e($user['full_name']) ?>.
                Choose your organization to open its merchandise store.
                This choice will be saved to your account.
            </p>

        </div>


        <div class="cite-notice">
            <span class="notice-mark">+</span>

            <div>
                <strong>CITE merchandise is already included.</strong>

                <p>
                    You do not need to select CITE separately.
                    Your store will include the shared CITE collection
                    alongside your organization's merchandise.
                </p>
            </div>
        </div>


        <?php if (!empty($errors)): ?>
            <div class="shop-alert" role="alert">
                <?= foxify_e(implode(' ', $errors)) ?>
            </div>
        <?php endif; ?>


        <form
            class="organization-form"
            action="<?= foxify_e($formAction) ?>"
            method="post"
        >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= foxify_e(foxify_csrf_token()) ?>"
            >


            <fieldset class="organization-grid">

                <legend class="visually-hidden">
                    Choose your organization
                </legend>


                <?php foreach ($organizations as $code => $organization): ?>

                    <label
                        class="organization-choice"
                        style="--org-color: <?= foxify_e($organization['color']) ?>;"
                    >

                        <input
                            type="radio"
                            name="preferred_org"
                            value="<?= foxify_e($code) ?>"
                            <?= $selectedOrg === $code ? 'checked' : '' ?>
                            required
                        >

                        <span class="organization-card-content">

                            <span class="organization-card-top">
                                <span>ORGANIZATION / <?= foxify_e($code) ?></span>
                                <span class="organization-indicator"></span>
                            </span>

                            <span class="organization-code">
                                <?= foxify_e($code) ?>
                            </span>

                            <span class="organization-name">
                                <?= foxify_e($organization['name']) ?>
                            </span>

                            <span class="organization-description">
                                <?= foxify_e($organization['description']) ?>
                            </span>

                            <span class="organization-card-bottom">
                                OPEN MERCHANDISE
                                <span aria-hidden="true">→</span>
                            </span>

                        </span>

                    </label>

                <?php endforeach; ?>

            </fieldset>


            <button class="shop-primary-button" type="submit">
                SAVE PREFERENCE AND CONTINUE
                <span aria-hidden="true">→</span>
            </button>

        </form>


        <p class="selection-footnote">
            You can change your organization later in Settings.
        </p>

    </main>


    <footer class="shop-footer">
        <span>© 2026 FOXIFY</span>
        <span>CITE MERCHANDISE STORE</span>
    </footer>

</body>
</html>