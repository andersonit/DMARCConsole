<?php
/**
 * Admin Login Page
 */

require_once __DIR__ . '/inc/bootstrap.php';

// Redirect if already logged in
if (isAdminLoggedIn()) {
    $redirect = $_SESSION['admin_redirect_after_login'] ?? '/';
    unset($_SESSION['admin_redirect_after_login']);
    header('Location: ' . $redirect);
    exit();
}

// Login CAPTCHA settings (Phase 3.3: instance configuration in
// admin_settings, resolved by inc/config_resolver.php with precedence
// environment > database > default; bootstrap.php already loaded it).
// Phase 3.39: the provider is selectable — Cloudflare Turnstile or
// Google reCAPTCHA, mirroring pdnsconsole. Enforced only when enabled
// AND the selected provider's keys are both non-empty; otherwise the
// login behaves exactly as it did before this feature was added.
$captcha_config = dmarc_resolve_captcha($pdo ?? $conn ?? null);
$captcha_active = !empty($captcha_config['enabled'])
    && $captcha_config['site_key'] !== ''
    && $captcha_config['secret_key'] !== '';

/**
 * Verify a Cloudflare Turnstile token server-side via siteverify
 * (mirrors the Smarthost panel's verification call). Fails closed:
 * a missing token or any verification error returns false.
 * Uses REMOTE_ADDR, the same client-IP source as the login logging
 * (the vhost resolves the real IP from CF-Connecting-IP).
 */
function verifyTurnstileToken($token, $secret_key) {
    if ($token === '' || $secret_key === '') {
        return false;
    }
    $data = [
        'secret'   => $secret_key,
        'response' => $token,
        'remoteip' => $_SERVER['REMOTE_ADDR'] ?? ''
    ];
    $context = stream_context_create([
        'http' => [
            'header'  => "Content-type: application/x-www-form-urlencoded\r\n",
            'method'  => 'POST',
            'content' => http_build_query($data),
            'timeout' => 5
        ]
    ]);
    $result = @file_get_contents('https://challenges.cloudflare.com/turnstile/v0/siteverify', false, $context);
    if ($result === false) {
        return false;
    }
    $decoded = json_decode($result, true);
    return isset($decoded['success']) && $decoded['success'] === true;
}

/**
 * Verify a Google reCAPTCHA (v2) token server-side via siteverify.
 * Same contract as verifyTurnstileToken(): fails closed on a missing
 * token or any verification error.
 */
function verifyRecaptchaToken($token, $secret_key) {
    if ($token === '' || $secret_key === '') {
        return false;
    }
    $data = [
        'secret'   => $secret_key,
        'response' => $token,
        'remoteip' => $_SERVER['REMOTE_ADDR'] ?? ''
    ];
    $context = stream_context_create([
        'http' => [
            'header'  => "Content-type: application/x-www-form-urlencoded\r\n",
            'method'  => 'POST',
            'content' => http_build_query($data),
            'timeout' => 5
        ]
    ]);
    $result = @file_get_contents('https://www.google.com/recaptcha/api/siteverify', false, $context);
    if ($result === false) {
        return false;
    }
    $decoded = json_decode($result, true);
    return isset($decoded['success']) && $decoded['success'] === true;
}

/**
 * Verify the selected provider's CAPTCHA token from the login POST.
 */
function verifyCaptchaToken($config) {
    if ($config['provider'] === 'recaptcha') {
        return verifyRecaptchaToken($_POST['g-recaptcha-response'] ?? '', $config['secret_key']);
    }
    return verifyTurnstileToken($_POST['cf-turnstile-response'] ?? '', $config['secret_key']);
}

$error = '';
$success = '';

// Cancel a pending MFA challenge ("back to login" link)
if (isset($_GET['cancel_mfa'])) {
    cancelAdminMfaChallenge();
    header('Location: /login.php');
    exit();
}

// Show the MFA challenge form when a login is pending MFA verification
$show_mfa_form = isset($_SESSION['mfa_pending_admin_id']);

// Handle login form submission
if ($_POST) {
    if (!validateCSRFToken($_POST['csrf_token'] ?? '')) {
        $error = 'Invalid security token. Please try again.';
    } elseif (isset($_POST['verify_mfa'])) {
        // MFA challenge submission (password was already verified)
        $result = verifyAdminMfaChallenge($_POST['mfa_code'] ?? '', $_POST['backup_code'] ?? '');

        if ($result['success']) {
            // Successful login
            $redirect = $_SESSION['admin_redirect_after_login'] ?? '/';
            unset($_SESSION['admin_redirect_after_login']);
            header('Location: ' . $redirect);
            exit();
        } else {
            $error = $result['message'];
            $show_mfa_form = isset($_SESSION['mfa_pending_admin_id']);
        }
    } else {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';

        if (empty($username) || empty($password)) {
            $error = 'Please enter both username and password.';
        } elseif ($captcha_active && !verifyCaptchaToken($captcha_config)) {
            // CAPTCHA missing/failed: reject before password authentication
            recordFailedAdminLogin($username);
            $error = 'Please complete the security check and try again.';
        } else {
            $result = attemptAdminLogin($username, $password);

            if ($result['success']) {
                // Successful login
                $redirect = $_SESSION['admin_redirect_after_login'] ?? '/';
                unset($_SESSION['admin_redirect_after_login']);
                header('Location: ' . $redirect);
                exit();
            } elseif (!empty($result['mfa_required'])) {
                // Password accepted; MFA challenge required
                $show_mfa_form = true;
            } else {
                $error = $result['message'];
            }
        }
    }
}

$page_title = 'Admin Login';
?>
<?php
$brand = dmarc_brand($conn ?? $pdo ?? null);
$brand_name = $brand['name'];
$brand_logo = $brand['logo_url'] !== '' ? $brand['logo_url'] : '/assets/logo-white.svg';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($page_title); ?> - <?php echo htmlspecialchars($brand_name); ?></title>
    <link rel="icon" type="image/svg+xml" href="/favicon.svg">
    <link rel="icon" type="image/png" sizes="16x16" href="/favicon-16.png">
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32.png">
    <link rel="icon" type="image/png" sizes="48x48" href="/favicon-48.png">
    <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
    
    <!-- Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootswatch@5.3.7/dist/spacelab/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    
    <style>
        body {
            background: linear-gradient(#7191b3, #446e9b 50%, #3f658f);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        
        .login-container {
            background: white;
            border-radius: 15px;
            box-shadow: 0 15px 35px rgba(0,0,0,0.1);
            overflow: hidden;
            width: 100%;
            max-width: 400px;
            margin: 1rem;
        }
        
        .login-header {
            background: linear-gradient(#7191b3, #446e9b 50%, #3f658f);
            color: white;
            padding: 2rem;
            text-align: center;
        }
        
        .login-header h1 {
            color: #ffffff;
            font-size: 1.8rem;
            margin: 0;
            font-weight: 600;
        }
        
        .login-header p {
            margin: 0.5rem 0 0 0;
            opacity: 0.9;
            font-size: 0.9rem;
        }
        
        .login-body {
            padding: 2rem;
        }
        
        .form-floating {
            margin-bottom: 1rem;
        }
        
        .form-control {
            border-radius: 10px;
            border: 2px solid #e9ecef;
            transition: all 0.3s ease;
        }
        
        .form-control:focus {
            border-color: #446e9b;
            box-shadow: 0 0 0 0.2rem rgba(68, 110, 155, 0.25);
        }
        
        .btn-login {
            background: linear-gradient(#7191b3, #446e9b 50%, #3f658f);
            border: 1px solid #36587c;
            border-radius: 10px;
            padding: 0.75rem;
            font-weight: 500;
            transition: all 0.3s ease;
            width: 100%;
        }
        
        .btn-login:hover {
            border-color: #325172;
            box-shadow: 0 5px 15px rgba(68, 110, 155, 0.4);
        }
        
        .alert {
            border-radius: 10px;
            border: none;
            margin-bottom: 1.5rem;
        }
        
        .form-check {
            margin: 1rem 0;
        }
        
        .form-check-input:checked {
            background-color: #446e9b;
            border-color: #446e9b;
        }
        
        .login-footer {
            padding: 1rem 2rem 2rem;
            text-align: center;
            color: #6c757d;
            font-size: 0.85rem;
        }
        
        .loading-spinner {
            display: inline-block;
            width: 1rem;
            height: 1rem;
            border: 2px solid transparent;
            border-top: 2px solid currentColor;
            border-radius: 50%;
            animation: spin 1s linear infinite;
        }
        
        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }
        
        .security-note {
            background: #f8f9fa;
            border-radius: 10px;
            padding: 1rem;
            margin-top: 1rem;
            font-size: 0.85rem;
            color: #6c757d;
        }
        
        .security-note i {
            color: #ffc107;
            margin-right: 0.5rem;
        }
    </style>
</head>
<body>
    <div class="login-container">
        <div class="login-header">
            <img src="<?php echo htmlspecialchars($brand_logo); ?>" alt="<?php echo htmlspecialchars($brand_name); ?> logo" width="64" height="64" class="mb-3 d-block mx-auto">
            <h1><?php echo htmlspecialchars($brand_name); ?></h1>
        </div>
        
        <div class="login-body">
            <?php if ($error): ?>
                <div class="alert alert-danger d-flex align-items-center" role="alert">
                    <i class="bi bi-exclamation-triangle-fill me-2"></i>
                    <?php echo htmlspecialchars($error); ?>
                </div>
            <?php endif; ?>
            
            <?php if ($success): ?>
                <div class="alert alert-success d-flex align-items-center" role="alert">
                    <i class="bi bi-check-circle-fill me-2"></i>
                    <?php echo htmlspecialchars($success); ?>
                </div>
            <?php endif; ?>
            
            <?php if ($show_mfa_form): ?>
            <!-- MFA Verification Form -->
            <form method="POST" id="mfaForm">
                <?php echo csrfTokenField(); ?>
                <input type="hidden" name="verify_mfa" value="1">

                <p class="text-muted mb-3">
                    <i class="bi bi-shield-lock me-2"></i>
                    Enter the 6-digit code from your authenticator app to complete sign in.
                </p>

                <div class="form-floating">
                    <input type="text"
                           class="form-control"
                           id="mfa_code"
                           name="mfa_code"
                           placeholder="000000"
                           inputmode="numeric"
                           autocomplete="one-time-code"
                           maxlength="6">
                    <label for="mfa_code">
                        <i class="bi bi-key me-2"></i>Authentication Code
                    </label>
                </div>


                <button type="submit" class="btn btn-primary btn-login">
                    <i class="bi bi-shield-check me-2"></i>
                    Verify
                </button>

                <div class="text-center mt-3">
                    <a href="#" class="text-decoration-none" data-bs-toggle="collapse" data-bs-target="#backupCodeSection" aria-expanded="false" aria-controls="backupCodeSection">
                        <i class="bi bi-key me-1"></i>Use backup code instead
                    </a>
                </div>

                <div class="collapse mt-3" id="backupCodeSection">
                    <div class="form-floating">
                        <input type="text"
                               class="form-control"
                               id="backup_code"
                               name="backup_code"
                               placeholder="Backup code"
                               autocomplete="off"
                               maxlength="8">
                        <label for="backup_code">
                            <i class="bi bi-life-preserver me-2"></i>Backup Code
                        </label>
                    </div>
                </div>

                <div class="text-center mt-3">
                    <a href="/login.php?cancel_mfa=1" class="text-decoration-none">
                        <i class="bi bi-arrow-left me-1"></i>Back to sign in
                    </a>
                </div>
            </form>
            <?php else: ?>
            <form method="POST" id="loginForm" data-loading="Signing in...">
                <?php echo csrfTokenField(); ?>
                
                <div class="form-floating">
                    <input type="text" 
                           class="form-control" 
                           id="username" 
                           name="username" 
                           placeholder="Username"
                           value="<?php echo htmlspecialchars($_POST['username'] ?? ''); ?>"
                           required 
                           autofocus>
                    <label for="username">
                        <i class="bi bi-person me-2"></i>Username
                    </label>
                </div>
                
                <div class="form-floating">
                    <input type="password" 
                           class="form-control" 
                           id="password" 
                           name="password" 
                           placeholder="Password"
                           required>
                    <label for="password">
                        <i class="bi bi-lock me-2"></i>Password
                    </label>
                </div>
                
                <?php if ($captcha_active && $captcha_config['provider'] === 'recaptcha'): ?>
                <!-- Google reCAPTCHA widget -->
                <div class="mb-3">
                    <div class="g-recaptcha" data-sitekey="<?php echo htmlspecialchars($captcha_config['site_key'], ENT_QUOTES, 'UTF-8'); ?>" data-theme="light"></div>
                </div>
                <?php elseif ($captcha_active): ?>
                <!-- Cloudflare Turnstile widget -->
                <div class="mb-3">
                    <div class="cf-turnstile" data-sitekey="<?php echo htmlspecialchars($captcha_config['site_key'], ENT_QUOTES, 'UTF-8'); ?>" data-theme="light"></div>
                </div>
                <?php endif; ?>

                <button type="submit" class="btn btn-primary btn-login">
                    <i class="bi bi-box-arrow-in-right me-2"></i>
                    Sign In
                </button>
            </form>
            <?php endif; ?>
            
            <div class="security-note">
                <i class="bi bi-info-circle-fill"></i>
                <strong>Security Notice:</strong> This is a restricted area. All access attempts are logged and monitored.
            </div>
        </div>
        
        <div class="login-footer">
            <p class="mb-0">
                <i class="bi bi-shield-check me-1"></i>
                Secured by <?php echo htmlspecialchars($brand_name); ?>
            </p>
            <p class="mb-0 mt-1">
                <small>&copy; <?php echo date('Y'); ?> <?php echo htmlspecialchars($brand_name); ?>. All rights reserved.</small>
            </p>
        </div>
    </div>
    
    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>

    <?php if ($captcha_active && $captcha_config['provider'] === 'recaptcha'): ?>
    <!-- Google reCAPTCHA Script -->
    <script src="https://www.google.com/recaptcha/api.js" async defer></script>
    <?php elseif ($captcha_active): ?>
    <!-- Cloudflare Turnstile Script -->
    <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
    <?php endif; ?>

    <?php if ($show_mfa_form): ?>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const codeInput = document.getElementById('mfa_code');
            if (codeInput) {
                codeInput.focus();
            }
        });
    </script>
    <?php else: ?>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const form = document.getElementById('loginForm');
            const submitBtn = form.querySelector('button[type="submit"]');
            
            form.addEventListener('submit', function() {
                // Show loading state
                submitBtn.disabled = true;
                submitBtn.innerHTML = '<span class="loading-spinner me-2"></span>Signing in...';
                
                // Re-enable after 10 seconds as fallback
                setTimeout(function() {
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = '<i class="bi bi-box-arrow-in-right me-2"></i>Sign In';
                }, 10000);
            });
            
            // Focus on first empty field
            const username = document.getElementById('username');
            const password = document.getElementById('password');
            
            if (!username.value) {
                username.focus();
            } else if (!password.value) {
                password.focus();
            }
            
            // Show caps lock warning
            function checkCapsLock(event) {
                const capsLockOn = event.getModifierState && event.getModifierState('CapsLock');
                const warning = document.getElementById('capsLockWarning');
                
                if (capsLockOn) {
                    if (!warning) {
                        const alertHTML = `
                            <div class="alert alert-warning alert-sm d-flex align-items-center" id="capsLockWarning" role="alert">
                                <i class="bi bi-caps-lock me-2"></i>
                                <small>Caps Lock is on</small>
                            </div>
                        `;
                        password.parentNode.insertAdjacentHTML('afterend', alertHTML);
                    }
                } else {
                    if (warning) {
                        warning.remove();
                    }
                }
            }
            
            password.addEventListener('keydown', checkCapsLock);
            password.addEventListener('keyup', checkCapsLock);
        });
        
        // Handle authentication errors with progressive delays
        let loginAttempts = <?php echo $_SESSION['admin_login_attempts'] ?? 0; ?>;
        
        if (loginAttempts > 2) {
            const delay = Math.min(loginAttempts * 2, 30); // Max 30 seconds
            const submitBtn = document.querySelector('button[type="submit"]');
            
            submitBtn.disabled = true;
            submitBtn.innerHTML = `<span class="loading-spinner me-2"></span>Please wait ${delay} seconds...`;
            
            let countdown = delay;
            const interval = setInterval(function() {
                countdown--;
                if (countdown > 0) {
                    submitBtn.innerHTML = `<span class="loading-spinner me-2"></span>Please wait ${countdown} seconds...`;
                } else {
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = '<i class="bi bi-box-arrow-in-right me-2"></i>Sign In';
                    clearInterval(interval);
                }
            }, 1000);
        }
    </script>
    <?php endif; ?>
</body>
</html>
