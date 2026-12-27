<?php
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$statusLabel = static fn (string $value): string => match ($value) {
    'WINNING' => 'Won', 'UNRECORDED' => 'Not recorded',
    default => ucwords(strtolower(str_replace('_', ' ', $value))),
};
$numericColumns = [
    'Quantity', 'Actual kg', 'Verified kg', 'Missing weights', 'Attempts', 'Collected or partial',
    'E-Lots', 'Bids', 'Awards', 'Awarded value (LKR)', 'Approved categories', 'Pending renewals',
    'Pending changes', 'Completed handovers',
];
$url = $basePath . '/admin/reports';
$tabs = AdminReport::TABS;
$reportTitle = 'Reports & Analytics';
$description = 'Monitor e-waste collection, verification, recycling and system activity.';
$captions = [
    'overview' => 'Requests use submission date, verification weight uses schedule verification date, awards use decision date, and completed handover events use handover date.',
    'collections' => 'Date filters apply to pickup attempts. The verified weight is the portion currently verified. Category applies to item measures only.',
    'lots' => 'E-Lots use creation date, bids use original submission date, and awards use decision date. Statuses are current. Awarded values are bid amounts.',
    'recyclers' => 'Current registration, account and selected licence records with all-time participation. Licence review alone does not establish activity or scope authorization.',
    'audit' => 'Events use their recorded timestamp. Actor names reflect the current account when available. Private event metadata is excluded.',
];
?>
<section class="admin-reports-page reports-workspace">
    <?php
    require APP_ROOT . '/app/Views/common/report-header.php';
    $links = array_filter(array_replace($dateQuery, $filters, ['tab' => $tab]), static fn ($value): bool => $value !== '');
    ?>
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
        <button type="submit" class="primary-action-btn">Apply Filters</button>
    </form>
    <?php endif; ?>
    <?php if ($error): ?>
        <p role="alert"><?= $escape($error) ?></p>
    <?php elseif ($report): ?>
        <?php if (!empty($report['cards'])):
            $metrics = $report['cards'];
            $icons = [
                'Submitted pickup requests' => 'clipboard', 'Verified collected weight (kg)' => 'scale',
                'Verified items missing weight' => 'box', 'E-Lots awarded' => 'award', 'Completed handover events' => 'handover',
            ];
            require APP_ROOT . '/app/Views/common/report-metrics.php';
        endif; ?>
        <p class="report-scope">
            <strong><?= $range->preset === 'all' ? 'All time' : $escape($range->from . ' to ' . $range->to . ' (SLT, inclusive)') ?></strong>
            <?= $escape($captions[$tab]) ?>
            <?php foreach ($filters as $key => $value): ?>
                <?php if ($value !== '' && !($key === 'page' && $value === 1)): ?>
                    · <?= $escape($key === 'q' ? 'Search' : ucfirst($key)) ?>: <?= $escape($filterOptions[$key][$value] ?? $value) ?>
                <?php endif; ?>
            <?php endforeach; ?>
        </p>
        <?php foreach ($report['charts'] ?? [] as $title => $rows): ?>
            <section class="report-card"><h2><?= $escape($title) ?></h2>
                <?php if (!$rows): ?><p class="report-empty">No records in this period.</p><?php else: ?>
                <div class="report-table-wrapper" tabindex="0" aria-label="<?= $escape($title) ?>">
                    <table class="report-table cohort-table">
                        <thead><tr>
                            <th scope="col"><?= isset($rows[0]['status']) ? 'Status' : 'Month' ?></th>
                            <th scope="col" class="report-number"><?= isset($rows[0]['status']) ? 'Request count' : 'Attempts' ?></th>
                            <th scope="col">Relative to highest count</th>
                        </tr></thead>
                        <tbody>
                        <?php $maximum = max(1, max(array_column($rows, 'total'))); ?>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td><?= $escape(isset($row['status']) ? $statusLabel($row['status']) : $row['month']) ?></td>
                                <td class="report-number"><?= (int) $row['total'] ?></td>
                                <td><meter aria-hidden="true" min="0" max="<?= $maximum ?>" value="<?= (int) $row['total'] ?>"></meter></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
        <?php foreach ($report['tables'] ?? [] as [$title, $columns, $rows]): ?>
            <section class="report-card"><h2><?= $escape($title) ?></h2>
                <?php if (!$rows): ?><p class="report-empty">No matching records.</p><?php else: ?>
                <div class="report-table-wrapper" tabindex="0" aria-label="<?= $escape($title) ?>">
                    <table class="report-table<?= $tab === 'recyclers' ? ' recycler-register-table' : '' ?>">
                        <?php $numeric = array_intersect($columns, $numericColumns); ?>
                        <thead><tr>
                            <?php foreach ($columns as $index => $column): ?>
                                <th scope="col"<?= isset($numeric[$index]) ? ' class="report-number"' : '' ?>><?= $escape($column) ?></th>
                            <?php endforeach; ?>
                        </tr></thead>
                        <tbody><?php foreach ($rows as $row): ?><tr>
                            <?php foreach (array_values($row) as $index => $value): ?>
                            <td<?= isset($numeric[$index]) ? ' class="report-number"' : '' ?>><?php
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
