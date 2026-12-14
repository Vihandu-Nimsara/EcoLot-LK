<?php
/** Standalone staff-only first-login activation UI (no automatic login). */
$escape = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Activate Staff Account | EcoLot LK</title>
    <link rel="stylesheet" href="<?= $escape($basePath . '/assets/css/auth/staff-activation.css') ?>">
</head>
<body>
<main class="activation-shell">
    <section class="activation-card" aria-labelledby="activation-title">
        <header class="activation-header">
            <img class="activation-logo" src="<?= $escape($basePath . '/assets/images/ecolot-logo.png') ?>" alt="EcoLot LK">
            <p class="activation-eyebrow">Municipal Officer / Collector</p>
            <h1 id="activation-title">Activate your staff account</h1>
            <p>Enter your registered mobile number and the one-time activation code provided through your institution's approved delivery channel. Set a private password to finish account setup.</p>
        </header>

        <?php if (!empty($error)): ?>
        <p class="activation-alert" role="alert"><?= $escape($error) ?></p>
        <?php endif; ?>

        <p class="activation-guidance">Activation is available only for approved staff invitations. Use the one-time code sent to your registered mobile number. If you have not received it, contact your administrator.</p>

        <form action="<?= $escape($basePath . '/staff/activate') ?>" method="post" class="activation-form" autocomplete="off">
            <input type="hidden" name="_csrf_token" value="<?= $escape($csrfToken ?? '') ?>">
            <label for="staff-mobile">Registered mobile number
                <input id="staff-mobile" name="mobile_number" type="tel" inputmode="tel" maxlength="32" placeholder="07X XXX XXXX" autocomplete="tel" required>
            </label>
            <label for="staff-code">One-time activation code
                <input id="staff-code" name="activation_code" type="text" maxlength="32" minlength="32" pattern="[0-9a-fA-F]{32}" placeholder="32-character code" spellcheck="false" autocomplete="one-time-code" required>
            </label>
            <label for="staff-password">New password
                <input id="staff-password" name="new_password" type="password" minlength="12" maxlength="128" autocomplete="new-password" required>
            </label>
            <label for="staff-confirm">Confirm new password
                <input id="staff-confirm" name="confirm_password" type="password" minlength="12" maxlength="128" autocomplete="new-password" required>
            </label>
            <p class="activation-hint">Use a unique password of at least 12 characters. Never share your activation code or password.</p>
            <button type="submit">Activate account</button>
        </form>
        <p class="activation-bottom"><a href="<?= $escape($basePath . '/login') ?>">Back to sign in</a></p>
    </section>
</main>
</body>
</html>
