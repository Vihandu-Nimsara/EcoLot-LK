<?php
$emojis = [
    'clipboard' => '📋',
    'scale' => '⚖️',
    'box' => '📦',
    'award' => '🏆',
    'handover' => '🤝',
];
?>
<div class="report-grid">
    <?php foreach ($metrics as $label => $value): ?>
        <article class="summary-card">
            <div aria-hidden="true" class="metric-icon">
                <?= $emojis[$icons[$label] ?? ''] ?? '📊' ?>
            </div>
            <div><span><?= $escape($label) ?></span><strong<?= strlen((string) $value) > 6 ? ' class="long-value"' : '' ?>><?= $escape($value) ?></strong></div>
        </article>
    <?php endforeach; ?>
</div>
