<?php
$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$action = $escape($basePath . '/admin/staff/' . (int) $staff['user_id']);
$token = $escape(Csrf::token());
$awaitingActivation = AdminUserDirectory::awaitingActivation($staff);
$canChange = $staff['account_status'] === 'ACTIVE' && (int) $staff['must_change_password'] === 0;
?>
<section class="users-page staff-account-page">
    <a class="table-action-btn" href="<?= $escape($basePath . '/admin/users') ?>">Back to Staff Management</a>
    <header class="staff-account-identity">
    <h1><?= $escape($staff['full_name']) ?></h1>
    <p><?= $staff['role'] === 'COLLECTOR' ? 'Collector' : 'Municipal Officer' ?> · <span class="user-status <?= $awaitingActivation ? 'status-pending' : ($staff['account_status'] !== 'ACTIVE' ? 'status-inactive' : 'status-active') ?>"><?= $awaitingActivation ? 'Awaiting Activation' : $escape(ucfirst(strtolower($staff['account_status']))) ?></span></p>
    <p>Login mobile: <?= $escape($staff['mobile_number']) ?></p>
    </header>
    <?php if ($error): ?><p class="page-notice staff-account-error" role="alert"><?= $escape($error) ?></p><?php endif; ?>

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
        <section class="users-card staff-account-danger" aria-labelledby="deactivate-heading">
            <h2 id="deactivate-heading">Deactivate Account</h2>
            <p>The staff member will be signed out and can no longer sign in. Previous activity and records will be retained.</p>
            <?php if ($deactivationError): ?>
                <p class="page-notice staff-account-error" role="alert" tabindex="-1" autofocus><?= $escape($deactivationError) ?></p>
            <?php endif; ?>
            <form class="staff-account-form" method="post" action="<?= $action ?>">
                <input type="hidden" name="_csrf_token" value="<?= $token ?>">
                <input type="hidden" name="operation" value="deactivate">
                <label>Reason for deactivation (5–500 characters) <input name="reason" required minlength="5" maxlength="500"></label>
                <label class="staff-account-confirmation"><input type="checkbox" name="confirm" value="disable" required> I confirm this account should be deactivated.</label>
                <button class="action-btn reject-btn" type="submit">Confirm deactivation</button>
            </form>
        </section>
    <?php else: ?>
        <p><?= $escape($deactivationError ?? "Only active staff who completed password setup can be changed here.") ?></p>
    <?php endif; ?>
</section>
