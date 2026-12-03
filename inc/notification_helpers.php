<?php
/**
 * Notification Helper Functions
 * Safe wrappers that can be called from backend scripts and the admin
 * panel; they only invoke the admin notification functions when those
 * are loaded in the current context.
 */

/**
 * Safe notification wrapper - only calls if admin functions are available
 */
function safeNotify($function_name, ...$args) {
    if (function_exists($function_name)) {
        try {
            call_user_func_array($function_name, $args);
        } catch (Exception $e) {
            error_log("Notification error in {$function_name}: " . $e->getMessage());
        }
    }
}

function safeNotifySystemError($error_message, $file = null, $line = null, $context = []) {
    safeNotify('notifySystemError', $error_message, $file, $line, $context);
}
