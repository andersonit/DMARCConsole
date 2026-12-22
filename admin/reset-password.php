<?php
/**
 * Password reset completion page: the target of the emailed link
 * from forgot-password.php. The token is validated on arrival and
 * claimed atomically on submission (single-use, expiring — see
 * inc/password_reset.php). Every token failure shows the same
 * generic "invalid or expired" message.
 *
 * Resetting the password does not touch MFA: an account with TOTP
 * enabled still faces the TOTP/backup-code challenge at sign-in.
 */

require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/password_reset.php';
require_once __DIR__ . '/inc/auth_page.php';

$token = trim($_POST['token'] ?? $_GET['token'] ?? '');
$error = '';
$tokenRow = isset($pdo) ? passwordResetFindToken($pdo, $token) : null;

if ($_POST && $tokenRow) {
    if (!validateCSRFToken($_POST['csrf_token'] ?? '')) {
        $error = 'Invalid security token. Please try again.';
    } else {
        $newPassword = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        if ($newPassword === '' || $confirmPassword === '') {
            $error = 'Please enter and confirm your new password.';
        } elseif ($newPassword !== $confirmPassword) {
            $error = 'New passwords do not match.';
        } elseif ($missing = passwordResetPolicyErrors($newPassword)) {
            $error = 'New password must contain ' . implode(', ', $missing) . '.';
        } else {
            // Slow down token-guessing / form abuse per IP. The token
            // itself is 256 bits, so this is defence in depth; a
            // rate-limited submission gets the generic token error.
            $allowed = true;
            try {
                passwordResetEnsureSchema($pdo);
                $allowed = passwordResetRecordAttempt(
                    $pdo, '__reset_submit__', $_SERVER['REMOTE_ADDR'] ?? 'unknown', 1000000, 20);
            } catch (Exception $e) {
                error_log('Password reset: submit rate-limit check failed: ' . $e->getMessage());
            }

            if ($allowed && passwordResetConsume($pdo, $token, $newPassword, $_SERVER['REMOTE_ADDR'] ?? 'unknown')) {
                // The reset signed out every other session for this
                // account (session_version bump); end this browser's
                // session too, if it had one, then hand over to the
                // login page with a confirmation.
                if (isset($_SESSION['admin_id'])) {
                    adminLogout();
                }
                clearFailedAdminLogins($tokenRow['username']);
                $_SESSION['admin_login_success'] =
                    'Your password has been reset. Sign in with your new password.';
                header('Location: /login.php');
                exit();
            }

            $error = 'This password reset link is invalid or has expired. Please request a new one.';
            $tokenRow = null;
        }
    }
}

$brand = dmarc_brand($conn ?? $pdo ?? null);
authPageHeader('Choose a New Password', $brand);
?>

            <h2 class="h5 mb-3">
                <i class="bi bi-key me-2"></i>Choose a new password
            </h2>

            <?php if ($error): ?>
                <div class="alert alert-danger d-flex align-items-center" role="alert">
                    <i class="bi bi-exclamation-triangle-fill me-2"></i>
                    <?php echo htmlspecialchars($error); ?>
                </div>
            <?php endif; ?>

            <?php if (!$tokenRow): ?>
                <?php if (!$error): ?>
                <div class="alert alert-danger d-flex align-items-center" role="alert">
                    <i class="bi bi-exclamation-triangle-fill me-2"></i>
                    This password reset link is invalid or has expired.
                </div>
                <?php endif; ?>
                <p class="text-muted">
                    Reset links expire after
                    <?php echo max(1, (int)round(passwordResetLifetime() / 60)); ?>
                    minutes, work only once, and requesting a new link
                    cancels earlier ones.
                </p>
                <div class="text-center mt-3">
                    <a href="/forgot-password.php" class="text-decoration-none">
                        <i class="bi bi-envelope me-1"></i>Request a new reset link
                    </a>
                </div>
            <?php else: ?>
                <p class="text-muted mb-3">
                    Setting a new password for
                    <strong><?php echo htmlspecialchars($tokenRow['username']); ?></strong>.
                    It must contain at least 12 characters, including an
                    uppercase letter, a lowercase letter, a digit and a
                    symbol. Your multi-factor authentication settings
                    are not changed.
                </p>
                <form method="POST" id="resetPasswordForm">
                    <?php echo csrfTokenField(); ?>
                    <input type="hidden" name="token" value="<?php echo htmlspecialchars($token); ?>">

                    <div class="form-floating">
                        <input type="password"
                               class="form-control"
                               id="new_password"
                               name="new_password"
                               placeholder="New password"
                               autocomplete="new-password"
                               required
                               autofocus>
                        <label for="new_password">
                            <i class="bi bi-lock me-2"></i>New password
                        </label>
                    </div>

                    <div class="form-floating">
                        <input type="password"
                               class="form-control"
                               id="confirm_password"
                               name="confirm_password"
                               placeholder="Confirm new password"
                               autocomplete="new-password"
                               required>
                        <label for="confirm_password">
                            <i class="bi bi-lock-fill me-2"></i>Confirm new password
                        </label>
                    </div>

                    <button type="submit" class="btn btn-primary btn-login">
                        <i class="bi bi-shield-check me-2"></i>
                        Set new password
                    </button>
                </form>
            <?php endif; ?>

            <div class="text-center mt-3">
                <a href="/login.php" class="text-decoration-none">
                    <i class="bi bi-arrow-left me-1"></i>Back to sign in
                </a>
            </div>

<?php authPageFooter($brand); ?>
