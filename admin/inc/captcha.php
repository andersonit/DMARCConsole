<?php
/**
 * Login CAPTCHA verification (Cloudflare Turnstile or Google
 * reCAPTCHA, selectable in Settings — see dmarc_resolve_captcha() in
 * inc/config_resolver.php). Shared by admin/login.php and
 * admin/forgot-password.php so both unauthenticated forms enforce the
 * same check. Verification fails closed: a missing token or any
 * verification error returns false. Uses REMOTE_ADDR, the same
 * client-IP source as the login logging (the vhost resolves the real
 * IP from CF-Connecting-IP).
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
 * Verify the selected provider's CAPTCHA token from the current POST.
 */
function verifyCaptchaToken($config) {
    if ($config['provider'] === 'recaptcha') {
        return verifyRecaptchaToken($_POST['g-recaptcha-response'] ?? '', $config['secret_key']);
    }
    return verifyTurnstileToken($_POST['cf-turnstile-response'] ?? '', $config['secret_key']);
}

/**
 * Whether the CAPTCHA is enforced: enabled in Settings AND the
 * selected provider's keys are both non-empty. Otherwise the
 * unauthenticated forms behave exactly as they did before the
 * feature existed.
 */
function captchaIsActive($config) {
    return !empty($config['enabled'])
        && $config['site_key'] !== ''
        && $config['secret_key'] !== '';
}

/** The CAPTCHA widget markup for a form (empty when not active). */
function captchaWidgetHtml($config) {
    if (!captchaIsActive($config)) {
        return '';
    }
    if ($config['provider'] === 'recaptcha') {
        return '<div class="mb-3"><div class="g-recaptcha" data-sitekey="'
            . htmlspecialchars($config['site_key'], ENT_QUOTES, 'UTF-8')
            . '" data-theme="light"></div></div>';
    }
    return '<div class="mb-3"><div class="cf-turnstile" data-sitekey="'
        . htmlspecialchars($config['site_key'], ENT_QUOTES, 'UTF-8')
        . '" data-theme="light"></div></div>';
}

/** The CAPTCHA provider script tag (empty when not active). */
function captchaScriptHtml($config) {
    if (!captchaIsActive($config)) {
        return '';
    }
    if ($config['provider'] === 'recaptcha') {
        return '<script src="https://www.google.com/recaptcha/api.js" async defer></script>';
    }
    return '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>';
}
