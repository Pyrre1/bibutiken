<?php require_once __DIR__ . '/../../Core/Asset.php'; // views render without init.php in tests ?>
<?php /** Expects $pageTitle (page name only; the suffix is appended here) to be set before including. */ ?>
<!DOCTYPE html>
<html lang="sv">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= Security::e($pageTitle) ?> - Bibutiken Admin</title>
    <link rel="stylesheet" href="<?= Security::e(Asset::url('/assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= Security::e(Asset::url('/assets/css/shared.css')) ?>">
    <link rel="stylesheet" href="<?= Security::e(Asset::url('/assets/css/admin.css')) ?>">
    <?php if (isset($extraStyles)): ?>
        <?php foreach ($extraStyles as $href): ?>
            <link rel="stylesheet" href="<?= Security::e(Asset::url($href)) ?>">
        <?php endforeach; ?>
    <?php endif; ?>
</head>
<body class="admin">
<header class="admin-nav">
    <strong>Bibutiken Admin</strong>
    <nav>
    <?php
    $adminNav = [
        'dashboard'  => ['/admin',                    'Översikt'],
        'hours'      => ['/admin/oppettider',         'Öppettider'],
        'notiser'    => ['/admin/notiser',            'Notiser'],
        'orders'     => ['/admin/ordrar',             'Beställningar'],
        'products'   => ['/admin/produkter',          'Produkter'],
        'local'      => ['/admin/biprodukter',    'Egna produkter'],
        'customers'  => ['/admin/kunder',             'Kunder'],
        'mail'       => ['/admin/mejl',               'Mejl'],
        'logout'     => ['/admin/logout',             'Logga ut'],
    ];
    foreach ($adminNav as $key => [$href, $label]):
        $isCurrent = ($activePage ?? '') === $key;
    ?>
        <a href="<?= Security::e($href) ?>"
            <?= $isCurrent ? 'aria-current="page"' : '' ?>>
            <?= Security::e($label) ?>
        </a>
    <?php endforeach; ?>
</nav>
</header>
<main>