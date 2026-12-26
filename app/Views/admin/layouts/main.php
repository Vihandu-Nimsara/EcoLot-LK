<?php
$assetBase = htmlspecialchars($basePath . '/assets', ENT_QUOTES, 'UTF-8');
$pageStyles = [
    'dashboard' => 'admin/dashboard.css',
    'users' => 'admin/users.css',
    'recycler-verification' => 'admin/recycler-verification.css',
    'categories-items' => 'admin/categories-items.css',
    'risk-rules' => 'admin/risk-rules.css',
    'reports' => 'admin/reports.css',
    'recycler-details' => 'admin/recycler-details.css'
];
$pageStyle = $pageStyles[$pageStylePage ?? $currentPage ?? ''] ?? null;
$themeVersion = Asset::version('css/admin/theme.css');
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= htmlspecialchars($appName, ENT_QUOTES, 'UTF-8') ?> - Admin</title>

    <?php require dirname(__DIR__, 2) . '/components/workspace-head.php'; ?>

    <?php if ($pageStyle !== null): ?>
        <link
            rel="stylesheet"
            href="<?= $assetBase ?>/css/<?= htmlspecialchars($pageStyle, ENT_QUOTES, 'UTF-8') ?>?v=<?= Asset::version('css/' . $pageStyle) ?>"
        >
    <?php endif; ?>

    <link rel="stylesheet" href="<?= $assetBase ?>/css/typography.css">
    <link rel="stylesheet" href="<?= $assetBase ?>/css/admin/theme.css?v=<?= $themeVersion ?>">
    <link rel="stylesheet" href="<?= $assetBase ?>/css/workspace.css?v=<?= Asset::version('css/workspace.css') ?>">
    <?php if (($currentPage ?? '') === 'reports'): ?>
        <link rel="stylesheet" href="<?= $assetBase ?>/css/reports.css?v=<?= Asset::version('css/reports.css') ?>">
    <?php endif; ?>
</head>

<body class="admin-app">
    <?php
    $workspaceLayoutDirectory = __DIR__;
    $workspaceNavigationOverlay = true;
    require dirname(__DIR__, 2) . '/components/workspace-body.php';
    ?>
    <?php include __DIR__ . '/action-dialog.php'; ?>
    <script src="<?= $assetBase ?>/js/workspace-navigation.js?v=<?= Asset::version('js/workspace-navigation.js') ?>"></script>
    <script src="<?= $assetBase ?>/js/admin/frontend-demo.js?v=<?= Asset::version('js/admin/frontend-demo.js') ?>"></script>
</body>

</html>
