<?php
$dateQuery = isset($range) && $range->preset !== 'all'
    ? ['period' => $range->preset, 'from' => $range->from, 'to' => $range->to] : [];
?>
<header class="reports-page-header">
    <div>
        <h1><?= $escape($reportTitle) ?></h1>
        <p><?= $escape($description) ?></p>
        <h2 class="print-context"><?= $escape($tabs[$tab]) ?></h2>
    </div>
    <button type="button" class="primary-action-btn report-controls" data-print-report>Print Report</button>
</header>
<nav class="report-tabs report-controls workspace-tabs" aria-label="Report sections">
    <?php foreach ($tabs as $key => $label): ?>
        <a href="<?= $escape($url . '?' . http_build_query(['tab' => $key] + ($key === 'recyclers' ? [] : $dateQuery))) ?>"
            <?= $key === $tab ? 'aria-current="page"' : '' ?>><?= $escape($label) ?></a>
    <?php endforeach; ?>
</nav>
