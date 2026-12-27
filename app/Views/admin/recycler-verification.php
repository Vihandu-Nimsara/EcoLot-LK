<?php
require __DIR__ . '/recycler-review-state.php';
$e=static fn($value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$profiles = $listing['rows'] ?? [];
$states = ['PENDING'=>'Pending','VERIFIED'=>'Verified','REJECTED'=>'Rejected','SUSPENDED'=>'Suspended'];
$filters = $listing['filters'] ?? ['q' => '', 'status' => ''];
$url = $basePath . '/admin/recycler-verification';
?>
<section class="recycler-verification-page">
    <div class="verification-header"><div><h1>Recycler Verification</h1><p>Manage recycler registrations, licence compliance and handling permissions.</p></div></div>
    <?php if ($listing): ?>
    <div class="staff-summary" aria-label="All recyclers">
        <?php foreach (['total'=>['🏢','Total Recyclers'], 'pending'=>['⏳','Pending Registrations'],
            'verified'=>['✓','Verified Registrations'], 'expired'=>['📅','Expired Licences']] as $key=>[$icon,$caption]): ?>
        <div class="staff-summary-card">
            <span class="staff-summary-icon" aria-hidden="true"><?= $icon ?></span>
            <div><span><?= $caption ?></span><strong><?= (int)$listing['summary'][$key] ?></strong></div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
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
                <div class="filter-field"><label for="expiry">Selected licence</label>
                    <select id="expiry" name="expiry"><option value="">All records</option>
                        <option value="expired" <?= !empty($filters['expiry'])?'selected':'' ?>>Expired only</option>
                    </select>
                </div>
                <button class="action-btn approve-btn" type="submit">Apply filters</button>
                <a class="action-btn secondary-btn-style" href="<?= $e($url) ?>">Reset</a>
            </div>
        </form>
        <?php if ($listing === null): ?><p class="empty-state-card" role="alert">Unable to load Recycler applications.</p>
        <?php elseif (!$profiles): ?><p class="empty-state-card">No applications match these filters.</p><?php else: ?>
        <div class="report-table-wrapper recycler-verification-table-wrapper" role="region" aria-label="Recycler applications — scroll horizontally to view all columns" tabindex="0"><table class="report-table recycler-verification-table directory-table"><thead><tr><th scope="col">Company</th><th scope="col">Registration</th><th scope="col">CEA licence</th><th scope="col">Pending review</th><th scope="col">Action</th></tr></thead><tbody>
            <?php foreach ($profiles as $profile):
                $status = $profile['status'];
                $statusClass = match($status){'VERIFIED'=>'status-verified','PENDING'=>'status-pending',default=>'status-rejected'};
                $links = $reviewLinks($status, $profile['renewals'], $profile['changes'], $profile['scope_review']);
                $record = $url . '/' . (int)$profile['recycler_id'];
                $state = $licenceState($profile['license_status'], $profile['past_expiry'] ?? false, $profile['approval_recorded']);
            ?>
            <tr data-recycler-row>
                <td data-label="Company"><strong class="table-primary-text"><?= $e($profile['company_name']) ?></strong>
                    <span class="table-secondary-text"><?= $e($profile['district']) ?> · #<?= (int)$profile['recycler_id'] ?></span>
                    <details><summary>Contact</summary><?= $e($profile['contact_person']) ?><br><?= $e($profile['email']??'No email recorded') ?><br><?= $e($profile['phone']) ?></details>
                </td>
                <td data-label="Registration"><span class="status-badge <?= $statusClass ?>"><?= $e($states[$status]) ?></span>
                    <span class="table-secondary-text">Account · <?= $e(ucfirst(strtolower($profile['account_status']))) ?></span>
                </td>
                <td data-label="CEA licence">
                    <strong><?= $status==='REJECTED'?'Historical · ':($status==='PENDING'?'Initial · ':'') ?><?= $e($state) ?></strong>
                    <span class="table-secondary-text"><?= $e($profile['license_no']??'No reference') ?></span>
                    <span class="table-secondary-text"><?= $e($profile['license_expiry']??'') ?></span>
                </td>
                <td data-label="Pending review">
                    <?php if (!$links): ?>None<?php endif; ?>
                    <?php foreach ($links as $target=>$action): ?>
                        <div><a href="<?= $e($record.'#'.$target) ?>"><?= $e(match($target) { 'licence-review'=>'Application', 'licence-updates'=>'Renewal', 'licence-scope'=>'Scope', default=>'Capability changes ('.(int)$profile['changes'].')' }) ?></a></div>
                    <?php endforeach; ?>
                    <?php if ($profile['proposals'] && $links): ?><div><?= (int)$profile['proposals'] ?> scope <?= (int)$profile['proposals']===1?'proposal':'proposals' ?></div><?php endif; ?>
                </td>
                <td data-label="Action"><a class="action-btn <?= $links?'approve-btn':'secondary-btn-style' ?>" href="<?= $e($record.($links?'#'.array_key_first($links):'')) ?>"><?= $e(reset($links) ?: 'View record') ?></a></td>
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
