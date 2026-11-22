<?php
/* EcoLot Staff Management UI v1 */
$users = is_array($users ?? null) ? $users : [];
$userLoadError = (bool) ($userLoadError ?? false);
$requestedMode = $_GET['view'] ?? 'staff';
$mode = is_string($requestedMode) && in_array($requestedMode, ['requests', 'staff', 'all'], true) ? $requestedMode : 'staff';
$staffUsers = array_values(array_filter($users, static fn (array $u): bool =>
    in_array($u['role'] ?? null, ['MUNICIPAL_OFFICER', 'COLLECTOR'], true)
));
$visibleUsers = $mode === 'staff' ? $staffUsers : $users;
$officerCount = count(array_filter($staffUsers, static fn (array $u): bool => ($u['role'] ?? '') === 'MUNICIPAL_OFFICER'));
$collectorCount = count(array_filter($staffUsers, static fn (array $u): bool => ($u['role'] ?? '') === 'COLLECTOR'));
$activeCount = count(array_filter($staffUsers, static fn (array $u): bool => ($u['status'] ?? '') === 'ACTIVE'));
$h = static fn ($value): string => htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
$userUrl = rtrim((string) $basePath, '/') . '/admin/users';
?>
<section class="users-page <?= $mode === 'staff' ? 'staff-mode' : ($mode === 'requests' ? 'requests-mode' : 'all-mode') ?>">
    <div class="users-title-row">
        <div>
            <h1><?= $mode === 'requests' ? 'Staff Account Requests' : ($mode === 'staff' ? 'Staff Management' : 'System Users') ?></h1>
            <p><?= $mode === 'requests'
                ? (($_GET['demo'] ?? null) === '1' ? 'Preview the staff approval workflow.' : 'Review imported staff account requests.')
                : ($mode === 'staff' ? 'View registered Municipal Officers and Collectors.' : 'Review system access across EcoLot LK.') ?></p>
        </div>
    </div>

    <nav class="users-view-switch" aria-label="User management views">
        <a class="users-view-tab <?= $mode === 'requests' ? 'selected' : '' ?>" href="<?= $h($userUrl) ?>?view=requests" <?= $mode === 'requests' ? 'aria-current="page"' : '' ?>>Account Requests</a>
        <a class="users-view-tab <?= $mode === 'staff' ? 'selected' : '' ?>" href="<?= $h($userUrl) ?>" <?= $mode === 'staff' ? 'aria-current="page"' : '' ?>>Staff Management</a>
        <a class="users-view-tab <?= $mode === 'all' ? 'selected' : '' ?>" href="<?= $h($userUrl) ?>?view=all" <?= $mode === 'all' ? 'aria-current="page"' : '' ?>>All System Users</a>
    </nav>

    <?php if ($mode === 'requests'): ?>
        <?php if (($_GET['demo'] ?? null) === '1'): ?>
            <p class="srl-demo-return"><a href="<?= $h($userUrl) ?>?view=requests">Back to imported requests</a> — Demo only, no real database or SMS changes.</p>
            <?php require __DIR__ . '/staff-account-requests-preview.php'; ?>
        <?php else: ?>
            <?php require __DIR__ . '/staff-account-requests-live.php'; ?>
        <?php endif; ?>
    <?php else: ?>
    <?php if ($mode === 'staff'): ?>
    <section class="staff-summary" aria-label="Staff account overview">
        <div class="staff-summary-card"><span class="staff-summary-icon staff-summary-mint" aria-hidden="true">👥</span><div><span class="staff-summary-label">Total Staff</span><strong><?= $userLoadError ? "—" : count($staffUsers) ?></strong><small>Officers and Collectors</small></div></div>
        <div class="staff-summary-card"><span class="staff-summary-icon staff-summary-green" aria-hidden="true">🏛️</span><div><span class="staff-summary-label">Municipal Officers</span><strong><?= $userLoadError ? "—" : $officerCount ?></strong><small>Registered officer accounts</small></div></div>
        <div class="staff-summary-card"><span class="staff-summary-icon staff-summary-peach" aria-hidden="true">🚛</span><div><span class="staff-summary-label">Collectors</span><strong><?= $userLoadError ? "—" : $collectorCount ?></strong><small>Registered collector accounts</small></div></div>
        <div class="staff-summary-card"><span class="staff-summary-icon staff-summary-mint" aria-hidden="true">✅</span><div><span class="staff-summary-label">Active Accounts</span><strong><?= $userLoadError ? "—" : $activeCount ?></strong><small>Out of <?= $userLoadError ? "—" : count($staffUsers) ?> staff accounts</small></div></div>
    </section>
    <?php endif; ?>

    <p class="filter-result" data-user-filter-result role="status" aria-live="polite"></p>
    <p class="page-notice" data-page-notice tabindex="-1" hidden></p>
    <section class="users-card users-list-card">
        <div class="users-list-heading staff-list-heading">
            <div>
                <h2><?= $mode === 'staff' ? 'Staff Members' : 'Users' ?></h2>
                <p><?= $mode === 'staff' ? 'View staff details and preview account-management actions.' : 'Manage visibility and review system accounts.' ?></p>
            </div>
        </div>
        <form class="light-filter" data-client-filter data-rows="[data-user-row]" data-empty="[data-user-filter-empty]" data-result="[data-user-filter-result]">
            <div class="quick-filters" role="group" aria-label="Filter users by role">
                <button class="quick-filter" type="button" aria-pressed="true" data-filter-name="role" data-filter-value="">All <?= $mode === 'staff' ? 'Staff' : 'Users' ?></button>
                <?php if ($mode === 'all'): ?>
                <button class="quick-filter" type="button" aria-pressed="false" data-filter-name="role" data-filter-value="PUBLIC_USER">Public Users</button>
                <?php endif; ?>
                <button class="quick-filter" type="button" aria-pressed="false" data-filter-name="role" data-filter-value="MUNICIPAL_OFFICER">Municipal Officers</button>
                <button class="quick-filter" type="button" aria-pressed="false" data-filter-name="role" data-filter-value="COLLECTOR">Collectors</button>
                <?php if ($mode === 'all'): ?>
                <button class="quick-filter" type="button" aria-pressed="false" data-filter-name="role" data-filter-value="RECYCLER">Recyclers</button>
                <button class="quick-filter" type="button" aria-pressed="false" data-filter-name="role" data-filter-value="ADMIN">Administrators</button>
                <?php endif; ?>
            </div>
            <div class="light-filter-controls">
                <div class="filter-field">
                    <label for="user-search">Search <?= $mode === 'staff' ? 'staff' : 'users' ?></label>
                    <input id="user-search" name="search" type="search" placeholder="Name, email or mobile number">
                </div>
            </div>
        </form>

        <?php if ($userLoadError): ?>
            <div class="empty-state" role="alert">Unable to load users. Please try again.</div>
        <?php elseif ($visibleUsers === []): ?>
            <div class="empty-state">No <?= $mode === 'staff' ? 'staff accounts' : 'system users' ?> are available.</div>
        <?php else: ?>
            <div class="users-table-wrap">
                <table class="users-table">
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
                        <tr data-user-row data-search="<?= $h('#' . $user['id'] . ' ' . $user['name'] . ' ' . $user['email'] . ' ' . $user['phone'] . ' ' . $user['identifier']) ?>" data-role="<?= $h($user['role']) ?>">
                            <td data-label="User">
                                <div class="staff-identity">
                                    <?php if ($mode === 'staff'): ?><span class="staff-avatar" aria-hidden="true"><?= $h($initials) ?></span><?php endif; ?>
                                    <span><strong class="table-primary-text"><?= $h($user['name']) ?></strong><span class="table-secondary-text">User #<?= (int) $user['id'] ?></span></span>
                                </div>
                            </td>
                            <td data-label="Role"><span class="staff-role-tag <?= $user['role'] === 'COLLECTOR' ? 'role-collector' : '' ?>"><?= $h($user['role_label']) ?></span></td>
                            <td data-label="Contact"><span class="table-primary-text"><?= $h($user['email']) ?></span><span class="table-secondary-text"><?= $h($user['phone']) ?></span></td>
                            <?php if ($mode === 'all'): ?><td data-label="Identifier"><?= $h($user['identifier']) ?></td><?php endif; ?>
                            <td data-label="Status"><span class="user-status <?= $user['status'] !== 'ACTIVE' ? 'status-inactive' : '' ?>"><?= $h(ucfirst(strtolower((string) $user['status']))) ?></span></td>
                            <td data-label="Actions"><div class="row-actions staff-actions">
                                <?php if ($user['kind'] === 'staff'): ?>
                                    <button class="table-action-btn" type="button" data-admin-dialog="view-user" data-name="<?= $h($user['name']) ?>" data-email="<?= $h($user['email']) ?>" data-phone="<?= $h($user['phone']) ?>" data-role="<?= $h($user['role_label']) ?>" data-identifier="<?= $h($user['identifier']) ?>">View</button>
                                    <button class="table-action-btn" type="button" data-admin-dialog="edit-staff" data-name="<?= $h($user['name']) ?>" data-email="<?= $h($user['email']) ?>" data-phone="<?= $h($user['phone']) ?>" data-role="<?= $h($user['role_label']) ?>">Edit</button>
                                    <button class="table-action-btn staff-more-btn" type="button" aria-label="Manage status for <?= $h($user['name']) ?>" data-admin-dialog="account-status" data-name="<?= $h($user['name']) ?>" data-current-status="<?= $h($user['status']) ?>">···</button>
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
            <div class="filtered-empty-state" data-user-filter-empty hidden>No users match the search or selected role.</div>
        <?php endif; ?>
    </section>
    <?php endif; // requests versus existing views ?>
</section>
