<?php
/**
 * Forgot-password request page (self-hosted password reset).
 *
 * Enumeration-safe by design: after a submission the page always
 * shows the same message, whether or not the username/email matches
 * an account (see passwordResetRequest() in inc/password_reset.php).
 * The one state that IS shown plainly is instance-level, not
 * account-level: when outbound mail / the panel URL are not
 * configured, emailed links cannot work, so instead of a form that
 * would silently do nothing the page says so and points at the
 * command-line emergency reset (backend/reset_admin_password.php).
 */

require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/captcha.php';
require_once __DIR__ . '/inc/password_reset.php';
require_once __DIR__ . '/inc/auth_page.php';

// Already signed in? Password changes live on the profile page.
if (isAdminLoggedIn()) {
    header('Location: /profile.php');
    exit();
}

$captcha_config = dmarc_resolve_captcha($pdo ?? $conn ?? null);
$captcha_active = captchaIsActive($captcha_config);
list($mail_configured) = passwordResetMailConfigured();

$error = '';
$submitted = false;

if ($_POST && $mail_configured) {
    if (!validateCSRFToken($_POST['csrf_token'] ?? '')) {
        $error = 'Invalid security token. Please try again.';
    } elseif ($captcha_active && !verifyCaptchaToken($captcha_config)) {
        $error = 'Please complete the security check and try again.';
    } elseif (trim($_POST['identifier'] ?? '') === '') {
        $error = 'Please enter your username or email address.';
    } elseif (!isset($pdo)) {
        // No PDO handle (bootstrap fell back to mysqli-only): still
        // answer generically rather than erroring at the visitor.
        error_log('Password reset: PDO connection unavailable on forgot-password request');
        $submitted = true;
    } else {
        $brand = dmarc_brand($conn ?? $pdo ?? null);
        passwordResetRequest($pdo, $_POST['identifier'], $_SERVER['REMOTE_ADDR'] ?? 'unknown', $brand['name']);
        $submitted = true;
    }
}

$brand = dmarc_brand($conn ?? $pdo ?? null);
authPageHeader('Reset Password', $brand);
?>

            <h2 class="h5 mb-3">
                <i class="bi bi-key me-2"></i>Reset your password
            </h2>

            <?php if ($error): ?>
                <div class="alert alert-danger d-flex align-items-center" role="alert">
                    <i class="bi bi-exclamation-triangle-fill me-2"></i>
                    <?php echo htmlspecialchars($error); ?>
                </div>
            <?php endif; ?>

            <?php if (!$mail_configured): ?>
                <div class="alert alert-warning" role="alert">
                    <i class="bi bi-envelope-exclamation me-2"></i>
                    Password reset by email is not available on this
                    installation — outbound mail (or the panel URL used
                    in email links) has not been configured yet.
                </div>
                <p class="text-muted">
                    If you are locked out, whoever operates this server
                    can reset your password from the command line with
                    <code>backend/reset_admin_password.php</code> in the
                    DMARCConsole installation (see the
                    <em>Password Reset and Account Recovery</em> page in
                    the documentation). Once you are back in, outbound
                    mail can be configured under
                    <strong>Settings</strong> so emailed reset links
                    work next time.
                </p>
            <?php elseif ($submitted): ?>
                <div class="alert alert-success" role="alert">
                    <i class="bi bi-envelope-check me-2"></i>
                    If an account matches that username or email
                    address, a password reset link has been sent to the
                    email address on file. The link expires in
                    <?php echo max(1, (int)round(passwordResetLifetime() / 60)); ?>
                    minutes and can be used once.
                </div>
                <p class="text-muted">
                    No email after a few minutes? Check your spam
                    folder, confirm you entered the username or email
                    address for this panel, and try again — or ask
                    whoever operates this server to reset your password
                    from the command line.
                </p>
            <?php else: ?>
                <p class="text-muted mb-3">
                    Enter your username or the email address on your
                    account and we will email you a link to choose a
                    new password.
                </p>
                <form method="POST" id="forgotPasswordForm">
                    <?php echo csrfTokenField(); ?>

                    <div class="form-floating">
                        <input type="text"
                               class="form-control"
                               id="identifier"
                               name="identifier"
                               placeholder="Username or email"
                               value="<?php echo htmlspecialchars($_POST['identifier'] ?? ''); ?>"
                               autocomplete="username"
                               required
                               autofocus>
                        <label for="identifier">
                            <i class="bi bi-person me-2"></i>Username or email
                        </label>
                    </div>

                    <?php echo captchaWidgetHtml($captcha_config); ?>

                    <button type="submit" class="btn btn-primary btn-login">
                        <i class="bi bi-envelope me-2"></i>
                        Email me a reset link
                    </button>
                </form>
            <?php endif; ?>

            <div class="text-center mt-3">
                <a href="/login.php" class="text-decoration-none">
                    <i class="bi bi-arrow-left me-1"></i>Back to sign in
                </a>
            </div>

<?php authPageFooter($brand, captchaScriptHtml($captcha_config)); ?>
