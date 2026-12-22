<?php
/**
 * Page shell for the unauthenticated account-recovery pages
 * (forgot-password.php, reset-password.php). Mirrors the login
 * page's branding and styling so the recovery flow looks like part
 * of the same panel; login.php keeps its own markup because of the
 * MFA form and its progressive-delay script.
 */

/**
 * Open the page: head, brand header, and the start of the card body.
 * $brand is the dmarc_brand() array; $pageTitle is the <title> stem.
 */
function authPageHeader($pageTitle, $brand) {
    $brand_name = $brand['name'];
    $brand_logo = $brand['logo_url'] !== '' ? $brand['logo_url'] : '/assets/logo-white.svg';
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($pageTitle); ?> - <?php echo htmlspecialchars($brand_name); ?></title>
    <link rel="icon" type="image/svg+xml" href="/favicon.svg">
    <link rel="icon" type="image/png" sizes="16x16" href="/favicon-16.png">
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32.png">
    <link rel="icon" type="image/png" sizes="48x48" href="/favicon-48.png">
    <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
    <link href="https://cdn.jsdelivr.net/npm/bootswatch@5.3.7/dist/spacelab/bootstrap.min.css" rel="stylesheet">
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
        .login-body { padding: 2rem; }
        .form-floating { margin-bottom: 1rem; }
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
        .login-footer {
            padding: 1rem 2rem 2rem;
            text-align: center;
            color: #6c757d;
            font-size: 0.85rem;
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
    <?php
}

/** Close the page opened by authPageHeader(). */
function authPageFooter($brand, $extraScripts = '') {
    $brand_name = $brand['name'];
    ?>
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
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <?php echo $extraScripts; ?>
</body>
</html>
    <?php
}
