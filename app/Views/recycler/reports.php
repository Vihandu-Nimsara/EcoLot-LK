<?php
$workspaceTime = require dirname(__DIR__) . '/components/workspace-time.php';
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$statuses = ['SUBMITTED' => 'Submitted', 'WINNING' => 'Won', 'REJECTED' => 'Lost', 'WITHDRAWN' => 'Withdrawn'];
$tabs = ['overview' => 'Overview', 'bids' => 'Bid Activity', 'awards' => 'Awards & Handovers'];
$tab = is_string($_GET['tab'] ?? null) && isset($tabs[$_GET['tab']]) ? $_GET['tab'] : 'overview';
$url = $basePath . '/recycler/reports';
$reportTitle = 'My Reports';
$description = 'Review your bid activity, awarded E-Lots and recorded handovers.';
?>
<section class="workflow-page recycler-reports-page reports-workspace">
    <?php require APP_ROOT . '/app/Views/common/report-header.php'; ?>
    <script>document.querySelector('[data-print-report]').addEventListener('click', () => window.print());</script>
    <form method="get" action="<?= $escape($url) ?>" class="report-filters report-controls">
        <input type="hidden" name="tab" value="<?= $escape($tab) ?>">
        <?php require APP_ROOT . '/app/Views/common/report-period.php'; ?>
        <button type="submit" class="primary-action-btn">Apply Filters</button>
    </form>
    <?php if (!empty($reportError)): ?>
        <p role="alert"><?= $escape($reportError) ?></p>
    <?php else: ?>
    <p class="report-scope">
        <strong><?= $range->preset === 'all' ? 'All time' : $escape($range->from . ' to ' . $range->to . ' (SLT, inclusive)') ?></strong>
        Bids use original submission dates and current outcomes. Awards use decision dates and current handover status.
    </p>
    <?php if ($tab === 'overview'):
        $metrics = ['Total Bids' => $bidCount, 'Awarded E-Lots' => $awardedCount,
            'Awaiting Handover' => $awaitingCount, 'Completed handovers' => $handedCount];
        $icons = ['Total Bids' => 'clipboard', 'Awarded E-Lots' => 'award', 'Awaiting Handover' => 'box', 'Completed handovers' => 'handover'];
        require APP_ROOT . '/app/Views/common/report-metrics.php';
    ?>
    <section class="workflow-card">
        <h2>Operational summary</h2>
        <div class="workflow-table-wrapper">
            <table class="workflow-table activity-summary">
                <thead><tr><th scope="col">Activity</th><th scope="col">Count</th></tr></thead>
                <tbody>
                <?php foreach (['Submitted Bids' => $submittedCount, 'Won Bids' => $wonCount,
                    'Lost Bids' => $rejectedCount, 'Withdrawn Bids' => $withdrawnCount] as $label => $count): ?>
                    <tr><td><?= $escape($label) ?></td><td><?= (int) $count ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php elseif ($tab === 'bids'): ?>
    <section class="workflow-card">
        <h2>Bid outcomes</h2>
        <p>Decided-bid win rate: <strong><?= $escape($winRate) ?></strong> (won divided by won plus lost).</p>
        <p>Awarded bid value: <strong>LKR <?= $escape($awardedValue) ?></strong></p>
        <ul class="report-bars">
            <?php foreach (['Submitted' => $submittedCount, 'Won' => $wonCount, 'Lost' => $rejectedCount, 'Withdrawn' => $withdrawnCount] as $label => $count): ?>
                <li><span><?= $escape($label) ?></span><meter aria-hidden="true" min="0" max="<?= max(1, $bidCount) ?>" value="<?= $count ?>"></meter><strong><?= $count ?></strong></li>
            <?php endforeach; ?>
        </ul>
    </section>
    <section class="workflow-card">
        <div class="workflow-section-header"><h2>Recent Bid Activity</h2><p>Your five most recently submitted bid records, with their current amounts and statuses. Revision and withdrawal history is not recorded here.</p></div>
        <?php if (!$recentBids): ?><div class="empty-state">You have not placed any bids.</div><?php else: ?>
        <div class="workflow-table-wrapper" tabindex="0" aria-label="Recent Bid Activity"><table class="workflow-table"><thead><tr><th scope="col">Submitted</th><th scope="col">E-Lot</th><th scope="col" class="report-number">Current Bid</th><th scope="col">Status</th></tr></thead><tbody>
        <?php foreach ($recentBids as $bid): ?><tr>
            <td><?= $workspaceTime($bid['submitted_at']) ?></td>
            <td><a href="<?= $escape($basePath) ?>/recycler/e-lot/<?= (int) $bid['e_lot_id'] ?>"><?= $escape($bid['lot_code']) ?></a><span class="table-secondary-text"><?= $escape($bid['title']) ?></span></td>
            <td class="report-number">LKR <?= $escape(ReportRange::decimal($bid['bid_amount'], 2)) ?></td>
            <td><span class="badge badge-<?= strtolower($bid['bid_status']) ?>"><?= $statuses[$bid['bid_status']] ?></span></td>
        </tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
        <div class="form-actions"><a class="secondary-workflow-btn" href="<?= $escape($basePath) ?>/recycler/my-bids">My Bid History</a></div>
    </section>
    <?php else: ?>
    <section class="workflow-card">
        <div class="workflow-section-header"><h2>Recent E-Lot Activity</h2><p>Your five most recent awards, ordered by award date, with current handover information. Awaiting handover counts include recorded pending and scheduled handovers.</p></div>
        <dl class="handover-summary">
            <?php foreach (['UNRECORDED' => 'Not recorded', 'PENDING' => 'Pending', 'SCHEDULED' => 'Scheduled',
                'COMPLETED' => 'Completed', 'CANCELLED' => 'Cancelled'] as $status => $label): ?>
                <div><dt><?= $escape($label) ?></dt><dd><?= (int) $handoverCounts[$status] ?></dd></div>
            <?php endforeach; ?>
        </dl>
        <?php if (!$recentAwards): ?><div class="empty-state">You have no awarded E-Lots.</div><?php else: ?>
        <div class="workflow-table-wrapper" tabindex="0" aria-label="Recent E-Lot Activity"><table class="workflow-table"><thead><tr><th scope="col">Award Date</th><th scope="col">E-Lot</th><th scope="col">Handover Date</th><th scope="col">Handover Status</th></tr></thead><tbody>
        <?php foreach ($recentAwards as $award): ?><tr>
            <td><?= $workspaceTime($award['reviewed_at'] ?? 'Not recorded') ?></td>
            <td><a href="<?= $escape($basePath) ?>/recycler/awarded-e-lot/<?= (int) $award['e_lot_id'] ?>"><?= $escape($award['lot_code']) ?></a><span class="table-secondary-text"><?= $escape($award['title']) ?></span></td>
            <td><?= $escape($award['handover_date'] ?? 'Not recorded') ?></td>
            <td><span class="badge badge-<?= strtolower($award['handover_status'] ?? 'unrecorded') ?>"><?= $escape(ucfirst(strtolower($award['handover_status'] ?? 'Not recorded'))) ?></span></td>
        </tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
        <div class="form-actions"><a class="secondary-workflow-btn" href="<?= $escape($basePath) ?>/recycler/awarded-e-lots">My Awarded E-Lots</a></div>
    </section>
    <?php endif; ?>
    <?php endif; ?>
</section>
