<?php
$assetBase = htmlspecialchars($basePath . '/assets', ENT_QUOTES, 'UTF-8');
$pageStyles = [
    'dashboard' => 'recycler/dashboard.css',
    'eligible-e-lots' => 'recycler/eligible_e-lots.css',
    'my-bids' => 'recycler/my_bids.css',
    'awarded-e-lots' => 'recycler/awarded_e-lots.css',
    'profile' => 'recycler/workflow.css',
    'reports' => 'recycler/workflow.css',
];
$workflowPages = ['eligible-e-lots', 'my-bids', 'awarded-e-lots'];
$secondaryPageStyle = in_array($currentPage ?? '', $workflowPages, true)
    ? 'recycler/workflow.css'
    : null;
$pageStyle = $pageStyles[$currentPage ?? ''] ?? null;
$dashboardPage = ($currentPage ?? '') === 'dashboard';
// Reuse controller-loaded profiles; resolve the same authenticated company on other pages.
$workspaceProfile = $dashboardProfile ?? $profile
    ?? (new AuthorizedRecycler())->profileForRecycler((int) Auth::id());
$themeVersion = Asset::version('css/recycler/theme.css');
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= htmlspecialchars($appName, ENT_QUOTES, 'UTF-8') ?> - Recycler</title>

    <?php require dirname(__DIR__, 2) . '/components/workspace-head.php'; ?>

    <?php if ($pageStyle !== null && !$dashboardPage): ?>
        <link
            rel="stylesheet"
            href="<?= $assetBase ?>/css/<?= htmlspecialchars($pageStyle, ENT_QUOTES, 'UTF-8') ?>?v=<?= Asset::version('css/' . $pageStyle) ?>"
        >
    <?php endif; ?>

    <?php if ($secondaryPageStyle !== null): ?>
        <link rel="stylesheet" href="<?= $assetBase ?>/css/<?= htmlspecialchars($secondaryPageStyle, ENT_QUOTES, 'UTF-8') ?>">
    <?php endif; ?>

    <link rel="stylesheet" href="<?= $assetBase ?>/css/typography.css">
    <link rel="stylesheet" href="<?= $assetBase ?>/css/recycler/theme.css?v=<?= $themeVersion ?>">
    <?php if ($pageStyle !== null && $dashboardPage): ?>
        <link
            rel="stylesheet"
            href="<?= $assetBase ?>/css/<?= htmlspecialchars($pageStyle, ENT_QUOTES, 'UTF-8') ?>?v=<?= Asset::version('css/' . $pageStyle) ?>"
        >
    <?php endif; ?>

    <link rel="stylesheet" href="<?= $assetBase ?>/css/workspace.css?v=<?= Asset::version('css/workspace.css') ?>">
    <?php if (($currentPage ?? '') === 'reports'): ?>
        <link rel="stylesheet" href="<?= $assetBase ?>/css/reports.css?v=<?= Asset::version('css/reports.css') ?>">
    <?php endif; ?>
</head>

<body class="recycler-app">
    <?php
    $workspaceLayoutDirectory = __DIR__;
    $workspaceNavigationOverlay = true;
    require dirname(__DIR__, 2) . '/components/workspace-body.php';
    ?>
    <?php include __DIR__ . '/action-dialog.php'; ?>
    <script src="<?= $assetBase ?>/js/workspace-navigation.js?v=<?= Asset::version('js/workspace-navigation.js') ?>"></script>
    <script src="<?= $assetBase ?>/js/recycler/frontend-demo.js?v=<?= Asset::version('js/recycler/frontend-demo.js') ?>"></script>
</body>

</html>
