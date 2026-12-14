<?php
$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$action = $escape($basePath . '/admin/staff/' . (int) $staff['user_id']);
$token = $escape(Csrf::token());
$canChange = $staff['account_status'] === 'ACTIVE' && (int) $staff['must_change_password'] === 0;
?>
<section class="users-page staff-account-page">
    <a class="table-action-btn" href="<?= $escape($basePath . '/admin/users') ?>">Back to Staff Management</a>
    <header class="staff-account-identity">
    <h1><?= $escape($staff['full_name']) ?></h1>
    <p><?= $staff['role'] === 'COLLECTOR' ? 'Collector' : 'Municipal Officer' ?> · <span class="user-status <?= $staff['account_status'] !== 'ACTIVE' ? 'status-inactive' : '' ?>"><?= $escape(ucfirst(strtolower($staff['account_status']))) ?></span></p>
    <p>Login mobile: <?= $escape($staff['mobile_number']) ?></p>
    </header>
    <?php if ($error): ?><p class="page-notice" role="alert"><?= $escape($error) ?></p><?php endif; ?>

    <?php if ($canChange): ?>
        <section class="users-card">
            <h2>Edit staff details</h2>
            <form class="staff-account-form" method="post" action="<?= $action ?>">
                <input type="hidden" name="_csrf_token" value="<?= $token ?>">
                <input type="hidden" name="operation" value="edit">
                <label>Full name <input name="full_name" required maxlength="120" value="<?= $escape($staff['full_name']) ?>"></label>
                <label>Contact email <input name="email" type="email" maxlength="255" value="<?= $escape($staff['email'] ?? '') ?>"></label>
                <button class="action-btn approve-btn" type="submit">Save details</button>
            </form>
        </section>
        <details class="users-card staff-account-danger" <?= $error ? 'open' : '' ?>>
            <summary>Deactivate account</summary>
            <p>Deactivation blocks sign-in and revokes all sessions. Staff history is retained.</p>
            <form class="staff-account-form" method="post" action="<?= $action ?>">
                <input type="hidden" name="_csrf_token" value="<?= $token ?>">
                <input type="hidden" name="operation" value="deactivate">
                <label>Reason <input name="reason" required minlength="5" maxlength="500"></label>
                <label class="staff-account-confirmation"><input type="checkbox" name="confirm" value="disable" required> I confirm this account should be deactivated.</label>
                <button class="action-btn reject-btn" type="submit">Confirm deactivation</button>
            </form>
        </details>
    <?php else: ?>
        <p>Only active staff who completed password setup can be changed here.</p>
    <?php endif; ?>
</section>
