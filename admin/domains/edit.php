<?php
/**
 * Admin Domain Management - Edit Domain
 */

require_once __DIR__ . '/../inc/bootstrap.php';

// Check permissions
requireAdminLogin();
if (!hasAdminPermission('edit_domains')) {
    header('Location: /403.php');
    exit();
}

$domain_id = intval($_GET['id'] ?? 0);
if (!$domain_id) {
    header('Location: /domains/');
    exit();
}

// Get domain details
$stmt = $conn->prepare("
    SELECT d.*,
           dns.dns_status, dns.dns_last_checked, dns.spf_status, dns.dkim_status, dns.dmarc_status,
           dns.spf_rec, dns.dkim_rec, dns.dmarc_rec
    FROM dmarc_domains d
    LEFT JOIN dmarc_dns_status dns ON d.id = dns.dom_id
    WHERE d.id = ?
");
$stmt->bind_param("i", $domain_id);
$stmt->execute();
$domain = $stmt->get_result()->fetch_assoc();

if (!$domain) {
    header('Location: /domains/');
    exit();
}


// Get domain statistics
$stats_query = "
    SELECT 
        (SELECT COUNT(*) FROM dmarc_reports WHERE domain_id = ? AND DATE(loaded_time) >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)) as reports_30_days,
        (SELECT COUNT(*) FROM dmarc_reports WHERE domain_id = ? AND DATE(loaded_time) >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)) as reports_7_days,
        (SELECT COUNT(*) FROM dmarc_reports WHERE domain_id = ?) as total_reports,
        (SELECT MIN(loaded_time) FROM dmarc_reports WHERE domain_id = ?) as first_report,
        (SELECT MAX(loaded_time) FROM dmarc_reports WHERE domain_id = ?) as last_report
";
$stats_stmt = $conn->prepare($stats_query);
$stats_stmt->bind_param("iiiii", $domain_id, $domain_id, $domain_id, $domain_id, $domain_id);
$stats_stmt->execute();
$stats = $stats_stmt->get_result()->fetch_assoc();

$errors = [];
$success_message = '';

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Validate CSRF token
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['admin_csrf_token']) {
        $errors[] = 'Invalid security token. Please try again.';
    } else {
        $action = $_POST['action'] ?? '';
        
        if ($action === 'update_domain') {
            // Update basic domain information
            $fqdn = trim(strtolower($_POST['fqdn'] ?? ''));
            $active = intval($_POST['active'] ?? 0);
            
            // Validation
            if (empty($fqdn)) {
                $errors[] = 'Domain name (FQDN) is required.';
            } elseif (!filter_var($fqdn, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
                $errors[] = 'Please enter a valid domain name.';
            }
            
            // Check if domain already exists (excluding current domain)
            if (!empty($fqdn)) {
                $domain_check = $conn->prepare("SELECT id FROM dmarc_domains WHERE fqdn = ? AND id != ?");
                $domain_check->bind_param("si", $fqdn, $domain_id);
                $domain_check->execute();
                if ($domain_check->get_result()->num_rows > 0) {
                    $errors[] = 'This domain name is already registered in the system.';
                }
            }
            
            // Update domain if no errors
            if (empty($errors)) {
                try {
                    $stmt = $conn->prepare("UPDATE dmarc_domains SET fqdn = ?, active = ?, updated_time = NOW() WHERE id = ?");
                    $stmt->bind_param("sii", $fqdn, $active, $domain_id);
                    $stmt->execute();
                    
                    // Log the activity
                    logAdminActivity(
                        getCurrentAdmin()['id'],
                        'update_domain',
                        'domain',
                        $domain_id,
                        [
                            'old_fqdn' => $domain['fqdn'],
                            'new_fqdn' => $fqdn,
                            'old_active' => $domain['active'],
                            'new_active' => $active
                        ],
                        $domain['fqdn']
                    );
                    
                    $success_message = 'Domain updated successfully.';
                    
                    // Refresh domain data
                    $stmt = $conn->prepare("SELECT * FROM dmarc_domains WHERE id = ?");
                    $stmt->bind_param("i", $domain_id);
                    $stmt->execute();
                    $domain = array_merge($domain, $stmt->get_result()->fetch_assoc());
                    
                } catch (Exception $e) {
                    $errors[] = 'Error updating domain: ' . $e->getMessage();
                }
            }
        }
    }
}

// Helper function to get DNS status badge
function getDNSStatusBadge($status, $label) {
    $class = $status ? 'bg-success' : 'bg-danger';
    $icon = $status ? 'check-circle' : 'x-circle';
    $text = $status ? 'Pass' : 'Fail';
    return "<span class=\"badge $class\"><i class=\"bi bi-$icon me-1\"></i>$label: $text</span>";
}

$page_title = 'Edit Domain - ' . $domain['fqdn'];
$page_header = 'Edit Domain';
$page_description = 'Manage domain settings and DNS configuration';

include __DIR__ . '/../inc/header.php';
?>

<!-- Back Navigation and Actions -->
<div class="d-flex justify-content-end mb-4">
    <a href="/domains/dns-check.php?id=<?php echo $domain_id; ?>" class="btn btn-outline-primary me-2">
        <i class="bi bi-search me-2"></i>DNS Check
    </a>
    <a href="/domains/" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-left me-2"></i>Back to Domains
    </a>
</div>

<!-- Success Message -->
<?php if ($success_message): ?>
    <div class="alert alert-success alert-dismissible fade show alert-auto-dismiss" role="alert">
        <i class="bi bi-check-circle me-2"></i>
        <?php echo htmlspecialchars($success_message); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<!-- Error Messages -->
<?php if (!empty($errors)): ?>
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
        <i class="bi bi-exclamation-triangle me-2"></i>
        <strong>Please correct the following errors:</strong>
        <ul class="mb-0 mt-2">
            <?php foreach ($errors as $error): ?>
                <li><?php echo htmlspecialchars($error); ?></li>
            <?php endforeach; ?>
        </ul>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<!-- Domain Overview Card -->
<div class="row mb-4">
    <div class="col-12">
        <div class="card">
            <div class="card-header bg-primary text-white">
                <div class="row align-items-center">
                    <div class="col-md-6">
                        <h5 class="card-title mb-0">
                            <i class="bi bi-globe me-2"></i>
                            <?php echo htmlspecialchars($domain['fqdn']); ?>
                        </h5>
                        <small class="opacity-75">Domain ID: <?php echo $domain_id; ?></small>
                    </div>
                    <div class="col-md-6 text-end">
                        <?php echo getStatusBadge($domain['active']); ?>
                        <?php if ($domain['dns_last_checked']): ?>
                            <br><small class="opacity-75">Last DNS Check: <?php echo date('M j, Y g:i A', strtotime($domain['dns_last_checked'])); ?></small>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="card-body">
                <div class="row">
                    <div class="col-md-8">
                        <!-- DNS Status -->
                        <h6>Current DNS Status</h6>
                        <div class="d-flex gap-2 flex-wrap">
                            <?php 
                            echo getDNSStatusBadge($domain['spf_status'], 'SPF');
                            echo getDNSStatusBadge($domain['dkim_status'], 'DKIM');
                            echo getDNSStatusBadge($domain['dmarc_status'], 'DMARC');
                            ?>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <h6>Domain Statistics</h6>
                        <div class="row g-2">
                            <div class="col-6">
                                <div class="card bg-light">
                                    <div class="card-body text-center p-2">
                                        <div class="h5 mb-0 text-primary"><?php echo number_format($stats['reports_30_days']); ?></div>
                                        <small class="text-muted">Reports (30d)</small>
                                    </div>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="card bg-light">
                                    <div class="card-body text-center p-2">
                                        <div class="h5 mb-0 text-info"><?php echo number_format($stats['total_reports']); ?></div>
                                        <small class="text-muted">Total Reports</small>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php if ($stats['first_report']): ?>
                            <small class="text-muted">
                                First Report: <?php echo date('M j, Y', strtotime($stats['first_report'])); ?>
                            </small>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Main Content -->
<div class="row">
    <!-- Domain Settings -->
    <div class="col-lg-8">
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-gear me-2"></i>Domain Settings
                </h5>
            </div>
            <div class="card-body">
                <form method="POST" class="needs-validation" novalidate>
                    <?php echo generateCSRFField(); ?>
                    <input type="hidden" name="action" value="update_domain">
                    
                    <div class="mb-3">
                        <label for="fqdn" class="form-label">Domain Name (FQDN) <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="fqdn" name="fqdn" 
                               value="<?php echo htmlspecialchars($domain['fqdn']); ?>" 
                               required pattern="^[a-zA-Z0-9]([a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?(\.[a-zA-Z0-9]([a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?)*$">
                        <div class="form-text">
                            The fully qualified domain name for DMARC monitoring.
                        </div>
                        <div class="invalid-feedback">
                            Please provide a valid domain name.
                        </div>
                    </div>
                    
                    <div class="mb-4">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="active" name="active" value="1" 
                                   <?php echo $domain['active'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="active">
                                <strong>Active Domain</strong>
                            </label>
                        </div>
                        <div class="form-text">
                            Active domains are monitored for DMARC reports and included in DNS checks.
                        </div>
                    </div>
                    
                    <div class="d-flex justify-content-between">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-circle me-2"></i>Update Domain
                        </button>
                        <div class="text-muted">
                            <small>Created: <?php echo date('M j, Y g:i A', strtotime($domain['created_time'])); ?></small>
                            <?php if ($domain['updated_time'] !== $domain['created_time']): ?>
                                <br><small>Updated: <?php echo date('M j, Y g:i A', strtotime($domain['updated_time'])); ?></small>
                            <?php endif; ?>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <!-- Sidebar -->
    <div class="col-lg-4">
        <!-- Quick Actions -->
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-lightning me-2"></i>Quick Actions
                </h5>
            </div>
            <div class="card-body">
                <div class="d-grid gap-2">
                    <a href="/domains/dns-check.php?id=<?php echo $domain_id; ?>" class="btn btn-outline-primary">
                        <i class="bi bi-search me-2"></i>Run DNS Check
                    </a>
                    
                    <?php if ($stats['total_reports'] > 0): ?>
                    <a href="/reports/index.php?domain=<?php echo urlencode($domain['fqdn']); ?>" class="btn btn-outline-info">
                        <i class="bi bi-file-text me-2"></i>View Reports (<?php echo $stats['total_reports']; ?>)
                    </a>
                    <?php endif; ?>
                    

                    
                    <?php if (hasAdminPermission('delete_domains')): ?>
                    <hr>
                    <button type="button" class="btn btn-outline-danger" onclick="confirmDelete()">
                        <i class="bi bi-trash me-2"></i>Delete Domain
                    </button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        
        <!-- DNS Records -->
        <?php if ($domain['spf_rec'] || $domain['dkim_rec'] || $domain['dmarc_rec']): ?>
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-dns me-2"></i>Current DNS Records
                </h5>
            </div>
            <div class="card-body">
                <?php if ($domain['spf_rec']): ?>
                    <div class="mb-3">
                        <h6>SPF Record</h6>
                        <code class="d-block p-2 bg-light text-wrap"><?php echo htmlspecialchars($domain['spf_rec']); ?></code>
                    </div>
                <?php endif; ?>
                
                <?php if ($domain['dkim_rec']): ?>
                    <div class="mb-3">
                        <h6>DKIM Record</h6>
                        <code class="d-block p-2 bg-light text-wrap"><?php echo htmlspecialchars($domain['dkim_rec']); ?></code>
                    </div>
                <?php endif; ?>
                
                <?php if ($domain['dmarc_rec']): ?>
                    <div class="mb-3">
                        <h6>DMARC Record</h6>
                        <code class="d-block p-2 bg-light text-wrap"><?php echo htmlspecialchars($domain['dmarc_rec']); ?></code>
                    </div>
                <?php endif; ?>
                
                <div class="text-end">
                    <small class="text-muted">
                        Last checked: <?php echo $domain['dns_last_checked'] ? date('M j, Y g:i A', strtotime($domain['dns_last_checked'])) : 'Never'; ?>
                    </small>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- Delete Confirmation Modal -->
<?php if (hasAdminPermission('delete_domains')): ?>
<div class="modal fade" id="deleteModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Delete Domain</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-danger alert-permanent">
                    <i class="bi bi-exclamation-triangle me-2"></i>
                    <strong>Warning!</strong> This action cannot be undone.
                </div>
                <p>Are you sure you want to delete the domain <strong><?php echo htmlspecialchars($domain['fqdn']); ?></strong>?</p>
                <p>This will also delete:</p>
                <ul>
                    <li>All DMARC reports (<?php echo number_format($stats['total_reports']); ?> reports)</li>
                    <li>DNS status history</li>
                    <li>All associated data</li>
                </ul>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <form method="POST" style="display: inline;">
                    <?php echo generateCSRFField(); ?>
                    <input type="hidden" name="action" value="delete_domain">
                    <button type="submit" class="btn btn-danger">
                        <i class="bi bi-trash me-2"></i>Delete Domain
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
// Form validation
(function() {
    'use strict';
    window.addEventListener('load', function() {
        var forms = document.getElementsByClassName('needs-validation');
        var validation = Array.prototype.filter.call(forms, function(form) {
            form.addEventListener('submit', function(event) {
                if (form.checkValidity() === false) {
                    event.preventDefault();
                    event.stopPropagation();
                }
                form.classList.add('was-validated');
            }, false);
        });
    }, false);
})();

// Delete confirmation
function confirmDelete() {
    const modal = new bootstrap.Modal(document.getElementById('deleteModal'));
    modal.show();
}

// Domain format validation
document.getElementById('fqdn').addEventListener('input', function() {
    let value = this.value.toLowerCase().trim();
    this.value = value;
    
    const isValid = /^[a-zA-Z0-9]([a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?(\.[a-zA-Z0-9]([a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?)*$/.test(value);
    
    if (value && !isValid) {
        this.setCustomValidity('Please enter a valid domain name (e.g., example.com)');
    } else {
        this.setCustomValidity('');
    }
});
</script>

<?php include __DIR__ . '/../inc/footer.php'; ?>
