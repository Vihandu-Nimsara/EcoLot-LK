<?php
$e = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$received = $received ?? false;
$fields = [
    'full_name' => ['Full name', 'text', 120, 'name'],
    'mobile_number' => ['Mobile number', 'tel', 20, 'tel'],
    'email' => ['Email address', 'email', 255, 'email'],
    'requested_role' => ['Requested staff role', 'select', null, null],
    'organization_name' => ['Authority / Organization', 'text', 180, 'organization'],
    'employee_reference' => ['Employee / Appointment reference', 'text', 120, 'off'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Account Application | EcoLot LK</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Exo+2:wght@600;700&amp;family=Inter:wght@400;500;600;700&amp;display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= $e($basePath . '/assets/css/auth/register-shared.css') ?>">
    <link rel="stylesheet" href="<?= $e($basePath . '/assets/css/auth/register-public.css') ?>">
</head>
<body>
<main class="registration-page public-registration-page">
    <section class="registration-card" aria-labelledby="staff-application-title">
        <div class="registration-form-panel">
            <header class="registration-heading">
                <a class="back-link" href="<?= $e($basePath . '/login') ?>">← Back to Sign In</a>
                <h1 id="staff-application-title"><?= $received ? 'Application received' : 'Staff Account Application' ?></h1>
            </header>

            <?php if ($received): ?>
                <p>Thank you for submitting your details. An Administrator reviews Staff applications and verifies appointments through the relevant organization before creating an account.</p>
            <?php else: ?>
                <form class="registration-form" action="<?= $e($basePath . '/register/staff') ?>" method="post">
                    <p>An Administrator will review your application and independently verify your appointment before creating a Staff account.</p>
                    <?php if (isset($errors['general'])): ?>
                        <p class="registration-group-error" role="alert"><?= $e($errors['general']) ?></p>
                    <?php endif; ?>
                    <input type="hidden" name="_csrf_token" value="<?= $e($csrfToken) ?>">
                    <input type="hidden" name="submission" value="<?= $e($submission) ?>">
                    <?php foreach ($fields as $name => [$label, $type, $limit, $autocomplete]): ?>
                        <?php $error = $errors[$name] ?? null; $value = $old[$name] ?? ''; ?>
                        <div class="form-group">
                            <label for="<?= $e($name) ?>"><?= $e($label) ?></label>
                            <?php if ($type === 'select'): ?>
                                <select id="<?= $e($name) ?>" name="<?= $e($name) ?>" required
                                    <?= $error ? 'aria-invalid="true" aria-describedby="requested_role-error"' : '' ?>>
                                    <option value="">Choose staff role</option>
                                    <?php foreach (StaffApplicationService::ROLES as $role => $caption): ?>
                                        <option value="<?= $e($role) ?>" <?= $value === $role ? 'selected' : '' ?>><?= $e($caption) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php else: ?>
                                <input id="<?= $e($name) ?>" name="<?= $e($name) ?>" type="<?= $e($type) ?>"
                                    maxlength="<?= $limit ?>" autocomplete="<?= $e($autocomplete) ?>" value="<?= $e($value) ?>"
                                    <?php if ($error): ?>aria-invalid="true" aria-describedby="<?= $e($name) ?>-error"<?php endif; ?> required>
                            <?php endif; ?>
                            <?php if ($error): ?>
                                <p class="registration-group-error" id="<?= $e($name) ?>-error" role="alert"><?= $e($error) ?></p>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <div class="form-submit-area">
                        <button type="submit" class="create-profile-btn">Submit Application</button>
                    </div>
                </form>
            <?php endif; ?>
        </div>

        <div class="leaf-artwork" aria-hidden="true">
            <img src="<?= $e($basePath . '/assets/images/registration-leaf.svg') ?>" alt="" class="registration-leaf-image" draggable="false">
        </div>
        <aside class="registration-brand-panel">
            <div class="brand-content">
                <div class="brand-logo-row">
                    <img src="<?= $e($basePath . '/assets/images/ecolot-logo.png') ?>" alt="EcoLot LK" class="brand-logo">
                </div>
                <h2>Welcome To<br><span class="brand-name">EcoLotLK</span></h2>
            </div>
        </aside>
    </section>
</main>
</body>
</html>
