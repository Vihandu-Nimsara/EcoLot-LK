<?php
$categoryNames = array_column($categories ?? [], 'category_name', 'category_id');
$pendingChanges = [];
$coverageByCategory = [];
$approvedActivities = [];
foreach ($activities as $activity) {
    if ($activity['activity_status'] === 'APPROVED') $approvedActivities[] = $activity['activity_type'];
}
foreach (array_merge($capabilities, $scopes, $capabilityRequests) as $item) {
    $categoryNames[$item['category_id']] = $item['category_name'];
}
foreach ($capabilityRequests as $change) {
    if (!$pending && $status !== 'REJECTED' && $change['request_status'] === 'PENDING') $pendingChanges[$change['category_id']] = $change;
}
foreach ($scopes as $scope) {
    if ($matchesDocument($scope) && $scope['scope_status'] === 'VERIFIED') {
        $coverageByCategory[$scope['category_id']][] = $scope;
    }
}
?>
<section id="permissions" class="details-card" aria-labelledby="permissions-heading">
    <div class="details-section-header">
        <h2 id="permissions-heading">Permissions</h2>
        <p>High-risk handling requires explicit approval and matching high-risk evidence for the activity. Eligibility is checked for each E-Lot.</p>
    </div>
    <div class="data-table-wrapper">
        <table class="report-table">
            <thead><tr>
                <th scope="col">Category</th>
                <th scope="col">Licence coverage (CEA evidence)</th>
                <th scope="col">Approved permission (EcoLot)</th>
                <th scope="col">Status / Action</th>
            </tr></thead>
            <tbody>
            <?php foreach ($categoryNames as $id => $name):
                $held = $capabilityCurrent[$id] ?? null;
                $permission = $held['capability_status'] ?? 'NOT_APPROVED';
                $request = $pendingChanges[$id] ?? null;
                $covered = $coverageByCategory[$id] ?? [];
            ?>
                <tr>
                    <td data-label="Category"><strong><?= $e($name) ?></strong></td>
                    <td data-label="Licence coverage (CEA evidence)">
                        <?php if (!$covered): ?><?= $scopeAvailable ? 'No verified coverage' : 'Evidence unavailable' ?><?php endif; ?>
                        <?php foreach ($covered as $entry): ?>
                            <div><?= $e($label($entry['activity_type'])) ?> · <?= $entry['covers_high_risk']?'Includes high-risk':'Standard only' ?></div>
                        <?php endforeach; ?>
                    </td>
                    <td data-label="Approved permission (EcoLot)">
                        <?= $e($label($permission)) ?>
                        <?php if ($permission === 'APPROVED'): ?>
                            <div>High-risk: <?= $held['can_handle_high_risk']?'Yes':'No' ?></div>
                        <?php endif; ?>
                    </td>
                    <td data-label="Status / Action">
                        <?php if ($request):
                            $description = match ($request['request_type']) {
                                'ADD' => 'Add capability',
                                'DEACTIVATE' => 'Deactivate capability',
                                'UPDATE' => $request['previous_capability_status'] === 'INACTIVE'
                                    ? 'Restore capability' : 'Update high-risk permission',
                                default => $label($request['request_type']),
                            };
                        ?>
                            <span class="status-badge status-pending">Pending Request</span>
                            <div class="request-description"><?= $e($description) ?></div>
                            <a href="#change-<?= (int)$request['request_id'] ?>"
                               aria-label="View Request for <?= $e($name) ?>">View Request</a>
                        <?php else: ?>
                            No pending change
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p>Approved activities · <?= $e(implode(', ', array_map($label, $approvedActivities)) ?: 'None') ?></p>
    <a href="#licence-scope">Scope evidence and conditions</a>
</section>
