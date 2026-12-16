<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign In | EcoLot LK</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Exo+2:wght@600;700&amp;family=Inter:wght@400;500;600;700&amp;display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= htmlspecialchars($basePath . '/assets/css/auth/register-shared.css', ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars($basePath . '/assets/css/auth/login.css', ENT_QUOTES, 'UTF-8') ?>">
</head>
<body>
<main class="registration-page">
    <section class="registration-card" aria-labelledby="login-title">
        <div class="registration-form-panel">
            <header class="registration-heading">
                <a class="back-link" href="<?= htmlspecialchars($basePath . '/', ENT_QUOTES, 'UTF-8') ?>"><span aria-hidden="true">←</span> Back to Home</a>
                <h1 id="login-title">Sign In</h1>
            </header>

            <div
                class="auth-alert"
                data-auth-alert
                role="alert"
                <?= empty($error) ? 'hidden' : '' ?>
            >
                <?= htmlspecialchars($error ?? '', ENT_QUOTES, 'UTF-8') ?>
            </div>

            <?php if (!empty($success)): ?>
                <div class="auth-alert auth-success" role="status">
                    <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <form
                class="login-form"
                action="<?= htmlspecialchars($basePath . '/login', ENT_QUOTES, 'UTF-8') ?>"
                method="post"
                novalidate
                data-login-form
            >
                <input
                    type="hidden"
                    name="_csrf_token"
                    value="<?= htmlspecialchars($csrfToken ?? '', ENT_QUOTES, 'UTF-8') ?>"
                >

                <div class="form-group">
                    <label for="mobile-number">Mobile Number</label>
                    <input
                        id="mobile-number"
                        name="mobile_number"
                        type="tel"
                        inputmode="tel"
                        autocomplete="tel"
                        placeholder="07X XXX XXXX"
                        value="<?= htmlspecialchars($oldMobile ?? '', ENT_QUOTES, 'UTF-8') ?>"
                        aria-describedby="mobile-number-error"
                        required
                    >
                    <p class="field-error" id="mobile-number-error" data-error-for="mobile-number" hidden>Please enter your mobile number.</p>
                </div>

                <div class="form-group">
                    <label for="password">Password</label>
                    <div class="password-control">
                        <input
                            id="password"
                            name="password"
                            type="password"
                            autocomplete="current-password"
                            placeholder="Password"
                            aria-describedby="password-error"
                            required
                        >
                        <button
                            class="password-toggle"
                            type="button"
                            aria-label="Show password"
                            aria-pressed="false"
                            data-password-toggle
                        >
                            <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false">
                                <path d="M2.5 12s3.5-6 9.5-6 9.5 6 9.5 6-3.5 6-9.5 6-9.5-6-9.5-6Z"></path>
                                <circle cx="12" cy="12" r="2.75"></circle>
                            </svg>
                        </button>
                    </div>
                    <p class="field-error" id="password-error" data-error-for="password" hidden>Please enter your password.</p>
                </div>

                <label class="remember-control" for="remember-me">
                    <input id="remember-me" name="remember_me" type="checkbox" value="1">
                    <span>Remember me</span>
                </label>

                <button class="create-profile-btn sign-in-button" type="submit">Sign In</button>
            </form>

            <p class="login-text">Don't have an account? <a href="<?= htmlspecialchars($basePath . '/register', ENT_QUOTES, 'UTF-8') ?>">Create an account</a></p>
            <p class="login-text">Already approved as staff? <a href="<?= htmlspecialchars($basePath . '/staff/activate', ENT_QUOTES, 'UTF-8') ?>">Activate your account</a></p>
        </div>
        <?php require __DIR__ . '/brand-panel.php'; ?>
    </section>
</main>

<script src="<?= htmlspecialchars($basePath . '/assets/js/auth/login.js', ENT_QUOTES, 'UTF-8') ?>"></script>
</body>
</html>
