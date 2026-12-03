<?php
/**
 * MFA (TOTP) functions for the DMARCConsole admin panel.
 *
 * Ported from the Smarthost admin panel's inc/mfa_functions.php and adapted to
 * this codebase (admin_users table, `id` primary key) and to the locally
 * installed RobThree TwoFactorAuth v1.8.2 API.
 *
 * Deliberate deviation from Smarthost: Smarthost renders the enrollment QR
 * code with RobThree's QRServerProvider, which sends the otpauth URL —
 * including the TOTP secret — to the third-party api.qrserver.com service.
 * Here getMfaOtpAuthUrl() returns the otpauth URL and the profile page renders
 * the QR code entirely in the browser with a bundled JS library
 * (admin/assets/js/qrcode.js, MIT, Kazuhiko Arase), so the secret never
 * leaves this server/browser.
 */

use RobThree\Auth\TwoFactorAuth;
use RobThree\Auth\Providers\Rng\CSRNGProvider;

/**
 * Initialize TwoFactorAuth instance
 */
function getMfaInstance() {
    return new TwoFactorAuth(
        MFA_ISSUER,
        MFA_DIGITS,
        MFA_PERIOD,
        'sha1',
        null, // No server-side QR provider (see header note)
        new CSRNGProvider()
    );
}

/**
 * Generate a new MFA secret for a user
 */
function generateMfaSecret() {
    $tfa = getMfaInstance();
    return $tfa->createSecret();
}

/**
 * Get the otpauth:// URL for MFA setup (rendered as a QR code client-side,
 * and the secret from it is also shown as a manual entry key)
 */
function getMfaOtpAuthUrl($email, $secret) {
    $tfa = getMfaInstance();
    return $tfa->getQRText($email, $secret);
}

/**
 * Verify TOTP code
 */
function verifyMfaCode($secret, $code) {
    $tfa = getMfaInstance();
    return $tfa->verifyCode($secret, trim($code));
}

/**
 * Generate backup codes for MFA
 */
function generateBackupCodes($count = 10) {
    $codes = [];
    for ($i = 0; $i < $count; $i++) {
        $codes[] = strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
    }
    return $codes;
}

/**
 * Check if a backup code is valid and mark it as used
 */
function verifyBackupCode($conn, $admin_id, $code) {
    $stmt = $conn->prepare("SELECT mfa_backup_codes FROM admin_users WHERE id = ?");
    $stmt->bind_param("i", $admin_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $admin = $result->fetch_assoc();

    if (!$admin || !$admin['mfa_backup_codes']) {
        return false;
    }

    $backupCodes = json_decode($admin['mfa_backup_codes'], true);
    if (!is_array($backupCodes)) {
        return false;
    }
    $codeUpper = strtoupper(trim($code));

    $codeIndex = array_search($codeUpper, $backupCodes);
    if ($codeIndex !== false) {
        // Remove the used code (backup codes are single-use)
        unset($backupCodes[$codeIndex]);
        $backupCodes = array_values($backupCodes); // Re-index array

        // Update database
        $updateStmt = $conn->prepare("UPDATE admin_users SET mfa_backup_codes = ? WHERE id = ?");
        $updatedCodes = json_encode($backupCodes);
        $updateStmt->bind_param("si", $updatedCodes, $admin_id);
        $updateStmt->execute();

        return true;
    }

    return false;
}

/**
 * Enable MFA for an admin (stores the verified secret and generates a fresh
 * set of backup codes; read them back with getAdminMfaDetails())
 */
function enableMfa($conn, $admin_id, $secret) {
    $backupCodes = generateBackupCodes();
    $backupCodesJson = json_encode($backupCodes);

    $stmt = $conn->prepare("UPDATE admin_users SET mfa_secret = ?, mfa_enabled = 1, mfa_backup_codes = ? WHERE id = ?");
    $stmt->bind_param("ssi", $secret, $backupCodesJson, $admin_id);

    return $stmt->execute();
}

/**
 * Disable MFA for an admin (clears secret and backup codes)
 */
function disableMfa($conn, $admin_id) {
    $stmt = $conn->prepare("UPDATE admin_users SET mfa_secret = NULL, mfa_enabled = 0, mfa_backup_codes = NULL WHERE id = ?");
    $stmt->bind_param("i", $admin_id);

    return $stmt->execute();
}

/**
 * Replace an admin's backup codes with a fresh set.
 * Returns the new codes array, or false on failure.
 */
function regenerateBackupCodes($conn, $admin_id) {
    $backupCodes = generateBackupCodes();
    $backupCodesJson = json_encode($backupCodes);

    $stmt = $conn->prepare("UPDATE admin_users SET mfa_backup_codes = ? WHERE id = ?");
    $stmt->bind_param("si", $backupCodesJson, $admin_id);

    return $stmt->execute() ? $backupCodes : false;
}

/**
 * Check if admin has MFA enabled
 */
function adminHasMfa($conn, $admin_id) {
    $stmt = $conn->prepare("SELECT mfa_enabled FROM admin_users WHERE id = ?");
    $stmt->bind_param("i", $admin_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $admin = $result->fetch_assoc();

    return $admin && $admin['mfa_enabled'] == 1;
}

/**
 * Get admin MFA details
 */
function getAdminMfaDetails($conn, $admin_id) {
    $stmt = $conn->prepare("SELECT mfa_secret, mfa_enabled, mfa_backup_codes FROM admin_users WHERE id = ?");
    $stmt->bind_param("i", $admin_id);
    $stmt->execute();
    $result = $stmt->get_result();
    return $result->fetch_assoc();
}

/**
 * Count remaining backup codes for an admin
 */
function countBackupCodes($conn, $admin_id) {
    $stmt = $conn->prepare("SELECT mfa_backup_codes FROM admin_users WHERE id = ?");
    $stmt->bind_param("i", $admin_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $admin = $result->fetch_assoc();

    if ($admin && $admin['mfa_backup_codes']) {
        $backupCodes = json_decode($admin['mfa_backup_codes'], true);
        return is_array($backupCodes) ? count($backupCodes) : 0;
    }

    return 0;
}
