<?php
/* EcoLot Staff Management UI v1 */
$visibleUsers = $userListing['rows'] ?? [];
$userLoadError = $userListing === null;
$filters = $userListing['filters'] ?? ['q' => '', 'role' => '', 'status' => ''];
$h = static fn ($value): string => htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
$userUrl = rtrim((string) $basePath, '/') . '/admin/users';
?>
<section class="users-page <?= $mode === 'staff' ? 'staff-mode' : ($mode === 'requests' ? 'requests-mode' : 'all-mode') ?>">
    <?php if ($notice = Session::pullFlash('staff_account_success')): ?>
        <p class="page-notice" role="status"><?= $h($notice) ?></p>
    <?php endif; ?>
    <div class="users-title-row">
        <div>
            <h1><?= $mode === 'requests' ? 'Staff Account Requests' : ($mode === 'staff' ? 'Staff Management' : 'System Users') ?></h1>
            <p><?= $mode === 'requests'
                ? 'Review staff account applications.'
                : ($mode === 'staff' ? 'View registered Municipal Officers and Collectors.' : 'Review system access across EcoLot LK.') ?></p>
        </div>
    </div>

    <nav class="users-view-switch workspace-tabs" aria-label="User management views">
        <a class="users-view-tab <?= $mode === 'requests' ? 'selected' : '' ?>" href="<?= $h($userUrl) ?>?view=requests" <?= $mode === 'requests' ? 'aria-current="page"' : '' ?>>Account Requests</a>
        <a class="users-view-tab <?= $mode === 'staff' ? 'selected' : '' ?>" href="<?= $h($userUrl) ?>" <?= $mode === 'staff' ? 'aria-current="page"' : '' ?>>Staff Management</a>
        <a class="users-view-tab <?= $mode === 'all' ? 'selected' : '' ?>" href="<?= $h($userUrl) ?>?view=all" <?= $mode === 'all' ? 'aria-current="page"' : '' ?>>All System Users</a>
    </nav>

    <?php if ($mode === 'requests'): ?>
        <?php require __DIR__ . '/staff-account-requests-live.php'; ?>
    <?php else: ?>
    <?php if ($mode === 'staff'): ?>
    <section class="staff-summary" aria-label="Staff account overview">
        <div class="staff-summary-card"><span class="staff-summary-icon staff-summary-mint" aria-hidden="true">👥</span><div><span class="staff-summary-label">Total Staff</span><strong><?= $userLoadError ? "—" : (int) ($staffSummary['total'] ?? 0) ?></strong><small>Officers and Collectors</small></div></div>
        <div class="staff-summary-card"><span class="staff-summary-icon staff-summary-green" aria-hidden="true">🏛️</span><div><span class="staff-summary-label">Municipal Officers</span><strong><?= $userLoadError ? "—" : (int) ($staffSummary['officers'] ?? 0) ?></strong><small>Registered officer accounts</small></div></div>
        <div class="staff-summary-card"><span class="staff-summary-icon staff-summary-peach" aria-hidden="true">🚛</span><div><span class="staff-summary-label">Collectors</span><strong><?= $userLoadError ? "—" : (int) ($staffSummary['collectors'] ?? 0) ?></strong><small>Registered collector accounts</small></div></div>
        <div class="staff-summary-card"><span class="staff-summary-icon staff-summary-mint" aria-hidden="true">✅</span><div><span class="staff-summary-label">Active Accounts</span><strong><?= $userLoadError ? "—" : (int) ($staffSummary['active'] ?? 0) ?></strong><small>Out of <?= $userLoadError ? "—" : (int) ($staffSummary['total'] ?? 0) ?> staff accounts</small></div></div>
    </section>
    <?php endif; ?>

    <section class="users-card users-list-card">
        <div class="users-list-heading staff-list-heading">
            <div>
                <h2><?= $mode === 'staff' ? 'Staff Members' : 'Users' ?></h2>
                <p><?= $mode === 'staff' ? 'View and manage staff accounts.' : 'Manage visibility and review system accounts.' ?></p>
            </div>
        </div>
        <form class="light-filter srl-filters" method="get" action="<?= $h($userUrl) ?>">
            <input type="hidden" name="view" value="<?= $h($mode) ?>">
            <div class="light-filter-controls">
                <div class="filter-field"><label for="user-search">Search accounts</label>
                    <input id="user-search" name="q" type="search" maxlength="120" value="<?= $h($filters['q']) ?>" placeholder="Name, email or mobile number"></div>
                <div class="filter-field"><label for="user-role">Role</label><select id="user-role" name="role" autocomplete="off">
                    <option value="" <?= $filters['role'] === '' ? 'selected' : '' ?>>All roles</option>
                    <?php foreach ($userListing['roles'] ?? [] as $value => $label): ?>
                        <option value="<?= $h($value) ?>" <?= $filters['role'] === $value ? 'selected' : '' ?>><?= $h($label) ?></option>
                    <?php endforeach; ?>
                </select></div>
                <div class="filter-field"><label for="user-status">Account status</label><select id="user-status" name="status" autocomplete="off">
                    <option value="">All statuses</option>
                    <?php foreach (AdminUserDirectory::STATUSES as $value): ?>
                        <option value="<?= $h($value) ?>" <?= $filters['status'] === $value ? 'selected' : '' ?>><?= $h(ucfirst(strtolower($value))) ?></option>
                    <?php endforeach; ?>
                </select></div>
                <button class="action-btn approve-btn" type="submit">Apply filters</button>
            </div>
        </form>

        <p class="directory-filter-summary">Showing: <?= $h(($userListing['roles'][$filters['role']] ?? 'All roles') . ' · ' .
            ($filters['status'] === '' ? 'All statuses' : ucfirst(strtolower($filters['status'])))) ?></p>
        <?php if ($userLoadError): ?>
            <div class="empty-state" role="alert">Unable to load users. Please try again.</div>
        <?php elseif ($visibleUsers === []): ?>
            <div class="empty-state">No accounts match these filters.</div>
        <?php else: ?>
            <div class="users-table-wrap">
                <table class="users-table directory-table">
                    <thead><tr>
                        <th scope="col"><?= $mode === 'staff' ? 'STAFF MEMBER' : 'USER' ?></th>
                        <th scope="col">ROLE</th>
                        <th scope="col">CONTACT</th>
                        <?php if ($mode === 'all'): ?><th scope="col">IDENTIFIER</th><?php endif; ?>
                        <th scope="col">STATUS</th>
                        <th scope="col">ACTIONS</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($visibleUsers as $user): ?>
                        <?php
                            $nameParts = preg_split('/\s+/u', trim((string) $user['name'])) ?: [];
                            $initials = '';
                            foreach (array_slice($nameParts, 0, 2) as $part) {
                                $characters = preg_split('//u', $part, -1, PREG_SPLIT_NO_EMPTY);
                                $initials .= $characters[0] ?? '';
                            }
                            $initials = strtoupper($initials ?: '?');
                        ?>
                        <tr data-user-row>
                            <td data-label="User">
                                <div class="staff-identity">
                                    <?php if ($mode === 'staff'): ?><span class="staff-avatar" aria-hidden="true"><?= $h($initials) ?></span><?php endif; ?>
                                    <span><strong class="table-primary-text"><?= $h($user['name']) ?></strong><span class="table-secondary-text">User #<?= (int) $user['id'] ?></span></span>
                                </div>
                            </td>
                            <td data-label="Role"><span class="staff-role-tag <?= $user['role'] === 'COLLECTOR' ? 'role-collector' : '' ?>"><?= $h($user['role_label']) ?></span></td>
                            <td data-label="Contact"><span class="table-primary-text"><?= $h($user['email']) ?></span><span class="table-secondary-text"><?= $h($user['phone']) ?></span></td>
                            <?php if ($mode === 'all'): ?><td data-label="Identifier"><?= $h($user['identifier']) ?></td><?php endif; ?>
                            <td data-label="Status"><span class="status-badge <?= match ($user['status']) {
                                'ACTIVE' => 'status-active', 'PENDING' => 'status-pending', default => 'status-neutral',
                            } ?>"><?= !empty($user['awaiting_activation']) ? 'Awaiting Activation' : $h(ucfirst(strtolower((string) $user['status']))) ?></span></td>
                            <td data-label="Actions"><div class="row-actions staff-actions">
                                <?php if ($user['kind'] === 'staff'): ?>
                                    <button class="table-action-btn" type="button" data-admin-dialog="view-user" data-name="<?= $h($user['name']) ?>" data-email="<?= $h($user['email']) ?>" data-phone="<?= $h($user['phone']) ?>" data-role="<?= $h($user['role_label']) ?>" data-identifier="<?= $h($user['identifier']) ?>">View</button>
                                    <a class="table-action-btn" href="<?= $h(rtrim((string) $basePath, '/') . '/admin/staff/' . (int) $user['id']) ?>">Manage</a>
                                <?php elseif ($user['kind'] === 'recycler' && !empty($user['recycler_id'])): ?>
                                    <a class="table-action-btn" href="<?= $h(rtrim((string) $basePath, '/') . '/admin/recycler-verification/' . (int) $user['recycler_id']) ?>">View Recycler</a>
                                <?php else: ?>
                                    <button class="table-action-btn" type="button" data-admin-dialog="view-user" data-name="<?= $h($user['name']) ?>" data-email="<?= $h($user['email']) ?>" data-phone="<?= $h($user['phone']) ?>" data-role="<?= $h($user['role_label']) ?>" data-identifier="<?= $h($user['identifier']) ?>">View Account</button>
                                <?php endif; ?>
                            </div></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php
            $directoryPage = $userListing;
            $directoryUrl = $userUrl;
            $directoryQuery = ['view' => $mode] + $filters;
            require __DIR__ . '/directory-pagination.php';
            ?>
        <?php endif; ?>
    </section>
    <?php endif; // requests versus existing views ?>
</section>
