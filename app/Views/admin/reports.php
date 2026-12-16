<?php
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$statusLabel = static fn (string $value): string => match ($value) {
    'WINNING' => 'Won', 'UNRECORDED' => 'Not recorded',
    default => ucwords(strtolower(str_replace('_', ' ', $value))),
};
$url = $basePath . '/admin/reports';
$dateQuery = $range && $range->preset !== 'all'
    ? ['period' => $range->preset, 'from' => $range->from, 'to' => $range->to] : [];
$links = array_filter(array_replace($dateQuery, $filters, ['tab' => $tab]), static fn ($value): bool => $value !== '');
$captions = [
    'overview' => 'Requests use submission date, verification weight uses schedule verification date, awards use decision date, and completed handover events use handover date.',
    'collections' => 'Date filters apply to pickup attempts. The verified weight is the portion currently verified. Category applies to item measures only.',
    'lots' => 'E-Lots use creation date, bids use original submission date, and awards use decision date. Statuses are current. Awarded values are bid amounts.',
    'recyclers' => 'Current registration, account and selected licence records with all-time participation. Licence review alone does not establish activity or scope authorization.',
    'audit' => 'Events use their recorded timestamp. Actor names reflect the current account when available. Private event metadata is excluded.',
];
?>
<section class="admin-reports-page reports-workspace">
    <header class="reports-page-header">
        <div><h1>Reports &amp; Analytics</h1><h2 class="report-section-title"><?= $escape(AdminReport::TABS[$tab]) ?></h2><p><?= $escape($captions[$tab]) ?></p></div>
        <button type="button" class="print-report-btn report-controls workspace-neutral-action" data-print-report>Print report</button>
    </header>
    <nav class="report-tabs report-controls workspace-tabs" aria-label="Report sections">
        <?php foreach (AdminReport::TABS as $key => $label): ?>
            <a href="<?= $escape($url . '?' . http_build_query(['tab' => $key] + ($key === 'recyclers' ? [] : $dateQuery))) ?>"
                <?= $key === $tab ? 'aria-current="page"' : '' ?>><?= $escape($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if ($tab !== 'recyclers'): ?>
    <form method="get" action="<?= $escape($url) ?>" class="report-filters report-controls">
        <input type="hidden" name="tab" value="<?= $escape($tab) ?>">
        <?php require APP_ROOT . '/app/Views/common/report-period.php'; ?>
        <?php foreach ($filterOptions as $key => $options): ?>
            <label><?= $escape(ucfirst($key)) ?>
                <select name="<?= $escape($key) ?>">
                    <option value="">All</option>
                    <?php if ($filters[$key] !== '' && !isset($options[$filters[$key]])): ?>
                        <option value="<?= $escape($filters[$key]) ?>" selected>Selection #<?= $escape($filters[$key]) ?></option>
                    <?php endif; ?>
                    <?php foreach ($options as $id => $label): ?>
                        <option value="<?= $escape($id) ?>" <?= $filters[$key] === (string) $id ? 'selected' : '' ?>><?= $escape($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endforeach; ?>
        <?php if ($tab === 'audit'): ?>
            <label>Action code <input name="action" maxlength="100" value="<?= $escape($filters['action']) ?>"></label>
            <label>Action, entity or reference <input type="search" name="q" maxlength="100" value="<?= $escape($filters['q']) ?>"></label>
        <?php endif; ?>
        <button class="action-btn approve-btn" type="submit">Apply filters</button>
    </form>
    <?php endif; ?>
    <?php if ($error): ?>
        <p role="alert"><?= $escape($error) ?></p>
    <?php elseif ($report): ?>
        <p class="report-scope"><?= $range->preset === 'all' ? 'All time' : $escape($range->from . ' to ' . $range->to . ' (SLT, inclusive)') ?></p>
        <?php if (!empty($report['cards'])): ?>
        <dl class="report-metrics">
            <?php foreach ($report['cards'] as $label => $value): ?>
                <div><dt><?= $escape($label) ?></dt><dd><?= $escape($value) ?></dd></div>
            <?php endforeach; ?>
        </dl>
        <?php endif; ?>
        <?php foreach ($report['charts'] ?? [] as $title => $rows): ?>
            <section class="report-card"><h2><?= $escape($title) ?></h2>
                <?php if (!$rows): ?><p class="report-empty">No records in this period.</p><?php else: ?>
                <ul class="report-bars">
                    <?php $maximum = max(array_map(static fn (array $row): int => (int) $row['total'], $rows)); ?>
                    <?php foreach ($rows as $row): ?>
                        <li><span><?= $escape(isset($row['status']) ? $statusLabel($row['status']) : $row['month']) ?></span>
                            <meter aria-hidden="true" min="0" max="<?= max(1, $maximum) ?>" value="<?= (int) $row['total'] ?>"></meter>
                            <strong><?= (int) $row['total'] ?></strong></li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
        <?php foreach ($report['tables'] ?? [] as [$title, $columns, $rows]): ?>
            <section class="report-card"><h2><?= $escape($title) ?></h2>
                <?php if (!$rows): ?><p class="report-empty">No matching records.</p><?php else: ?>
                <div class="report-table-wrapper" tabindex="0" aria-label="<?= $escape($title) ?>">
                    <table class="report-table<?= $tab === 'recyclers' ? ' recycler-register-table' : '' ?>">
                        <thead><tr><?php foreach ($columns as $column): ?><th scope="col"><?= $escape($column) ?></th><?php endforeach; ?></tr></thead>
                        <tbody><?php foreach ($rows as $row): ?><tr>
                            <?php foreach (array_values($row) as $index => $value): ?><td><?php
                                $scale = match ($columns[$index]) { 'Actual kg', 'Verified kg' => 3, 'Awarded value (LKR)' => 2, default => null };
                                $column = $columns[$index];
                                if ($value !== null && preg_match('/status|^registration$|^account$|^licence(?: state)?$/i', $column)
                                    && preg_match('/^[A-Z][A-Z_]*$/D', (string) $value)) {
                                    $tone = match ($value) {
                                        'APPROVED', 'VERIFIED', 'ACTIVE', 'VALID', 'WINNING', 'AWARDED', 'COMPLETED' => 'verified',
                                        'PENDING', 'SUBMITTED', 'SCHEDULED' => 'pending',
                                        'REJECTED', 'REVOKED', 'CANCELLED', 'EXPIRED' => 'rejected',
                                        default => 'neutral',
                                    };
                                    echo '<span class="status-badge status-' . $tone . '">' . $escape($statusLabel($value)) . '</span>';
                                } else {
                                    echo $escape($scale === null ? ($value ?? 'Not recorded') : ReportRange::decimal($value, $scale));
                                }
                            ?></td><?php endforeach; ?>
                        </tr><?php endforeach; ?></tbody>
                    </table>
                </div>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
        <?php if (($report['hasNext'] ?? false) || $filters['page'] > 1): ?>
        <nav class="report-tabs report-controls" aria-label="Report pagination">
            <?php if ($filters['page'] > 1): ?><a href="<?= $escape($url . '?' . http_build_query(array_replace($links, ['page' => $filters['page'] - 1]))) ?>">Previous page</a><?php endif; ?>
            <span>Page <?= (int) $filters['page'] ?></span>
            <?php if (($report['hasNext'] ?? false) && $filters['page'] < 1000): ?><a href="<?= $escape($url . '?' . http_build_query(array_replace($links, ['page' => $filters['page'] + 1]))) ?>">Next page</a><?php endif; ?>
        </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>
