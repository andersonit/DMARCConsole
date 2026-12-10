<?php
/**
 * Admin 403 Forbidden Page
 */

require_once __DIR__ . '/inc/bootstrap.php';

// Require admin login (will redirect to login if not logged in)
requireAdminLogin();

$page_title = 'Access Denied';
$page_header = 'Access Denied';
$page_description = 'You do not have permission to access this resource';
$breadcrumb = [
    ['title' => 'Dashboard', 'url' => '/'],
    ['title' => 'Access Denied']
];

// Set HTTP status
http_response_code(403);

$admin = getCurrentAdmin();
?>
<?php include __DIR__ . '/inc/header.php'; ?>

<div class="row justify-content-center">
    <div class="col-lg-6">
        <div class="text-center">
            <div class="mb-4">
                <i class="bi bi-shield-x display-1 text-danger"></i>
            </div>
            
            <h1 class="display-4 fw-bold text-danger mb-3">403</h1>
            <h2 class="h4 mb-3">Access Denied</h2>
            
            <p class="text-muted mb-4">
                Sorry, you don't have permission to access this resource. 
                Your current role is <strong><?php echo ucfirst($admin['role']); ?></strong>.
            </p>
            
            <div class="d-flex gap-3 justify-content-center">
                <a href="/" class="btn btn-primary">
                    <i class="bi bi-house me-2"></i>Go to Dashboard
                </a>
                <a href="javascript:history.back()" class="btn btn-secondary">
                    <i class="bi bi-arrow-left me-2"></i>Go Back
                </a>
            </div>
            
            <hr class="my-4">
            
            <div class="card border-0 bg-light">
                <div class="card-body">
                    <h6 class="card-title">Need access to this feature?</h6>
                    <p class="card-text text-muted mb-3">
                        Contact your system administrator to request additional permissions.
                    </p>
                    <small class="text-muted">
                        <i class="bi bi-info-circle me-1"></i>
                        This access attempt has been logged for security purposes.
                    </small>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
// Log the access attempt
$admin = getCurrentAdmin();
if ($admin) {
    logAdminActivity($admin['id'], 'access_denied', null, null, 'Attempted to access forbidden resource', $_SERVER['REQUEST_URI']);
}
?>

<?php include __DIR__ . '/inc/footer.php'; ?>
