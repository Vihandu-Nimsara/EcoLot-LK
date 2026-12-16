<?php
$workspaceTime = require dirname(__DIR__) . '/components/workspace-time.php';
$e=static fn($value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$profiles = $listing['rows'] ?? [];
$states = ['PENDING'=>'Pending','VERIFIED'=>'Verified','REJECTED'=>'Rejected','SUSPENDED'=>'Suspended'];
$filters = $listing['filters'] ?? ['q' => '', 'status' => ''];
$url = $basePath . '/admin/recycler-verification';
?>
<section class="recycler-verification-page">
    <div class="verification-header"><div><h1>Recycler Verification</h1><p>Review registration evidence, requested permissions and final approval readiness.</p></div></div>
    <section class="verification-card">
        <form class="light-filter" method="get" action="<?= $e($url) ?>">
            <div class="light-filter-controls">
                <div class="filter-field"><label for="recycler-search">Search recyclers</label>
                    <input type="search" id="recycler-search" name="q" maxlength="120" value="<?= $e($filters['q']) ?>" placeholder="Company, contact or licence number"></div>
                <div class="filter-field"><label for="recycler-state">Registration status</label>
                    <select id="recycler-state" name="status" autocomplete="off"><option value="">All statuses</option>
                    <?php foreach ($states as $key => $caption): ?>
                        <option value="<?= $e($key) ?>" <?= $filters['status'] === $key ? 'selected' : '' ?>><?= $e($caption) ?></option>
                    <?php endforeach; ?>
                    </select>
                </div>
                <button class="action-btn approve-btn" type="submit">Apply filters</button>
            </div>
        </form>
        <?php if ($listing === null): ?><p class="empty-state-card" role="alert">Unable to load Recycler applications.</p>
        <?php elseif (!$profiles): ?><p class="empty-state-card">No applications match these filters.</p><?php else: ?>
        <div class="report-table-wrapper recycler-verification-table-wrapper" role="region" aria-label="Recycler applications — scroll horizontally to view all columns" tabindex="0"><table class="report-table recycler-verification-table directory-table"><thead><tr><th scope="col">Company</th><th scope="col">Contact</th><th scope="col">CEA licence</th><th scope="col">District</th><th scope="col">Submitted</th><th scope="col">Status</th><th scope="col">Action</th></tr></thead><tbody>
            <?php foreach ($profiles as $profile): $status=$profile['status'];$statusClass=match($status){'VERIFIED'=>'status-verified','PENDING'=>'status-pending',default=>'status-rejected'}; ?>
            <tr data-recycler-row>
                <td data-label="Company"><strong class="table-primary-text"><?= $e($profile['company_name']) ?></strong><span class="table-secondary-text">Recycler #<?= (int)$profile['recycler_id'] ?></span></td>
                <td data-label="Contact"><span class="table-contact-name"><?= $e($profile['contact_person']) ?></span><span class="table-secondary-text"><?= $e($profile['email']??'No email recorded') ?></span><span class="table-secondary-text"><?= $e($profile['phone']) ?></span></td>
                <td data-label="CEA licence"><span class="table-primary-text"><?= $e($profile['license_no']??'Not submitted') ?></span><span class="table-secondary-text"><?= $e($profile['license_expiry']??'No expiry recorded') ?></span></td>
                <td data-label="District"><?= $e($profile['district']) ?></td><td data-label="Submitted"><?= $workspaceTime($profile['submitted_at']) ?></td><td data-label="Status"><span class="status-badge <?= $statusClass ?>"><?= $e($states[$status]??ucfirst(strtolower($status))) ?></span></td>
                <td data-label="Action"><a class="action-btn secondary-btn-style" href="<?= $e($basePath) ?>/admin/recycler-verification/<?= (int)$profile['recycler_id'] ?>"><?= $status==='PENDING'?'Review application':'View record' ?></a></td>
            </tr><?php endforeach; ?>
        </tbody></table></div>
        <?php
        $directoryPage = $listing;
        $directoryUrl = $url;
        $directoryQuery = $filters;
        require __DIR__ . '/directory-pagination.php';
        ?>
        <?php endif; ?>
    </section>
</section>
