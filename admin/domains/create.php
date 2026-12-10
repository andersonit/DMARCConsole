<?php
/**
 * Admin Domain Management - Add Domain
 */

require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/dns_check_functions.php';

// Check permissions
requireAdminLogin();
if (!hasAdminPermission('create_domains')) {
    header('Location: /403.php');
    exit();
}

$errors = [];
$success_message = '';

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Validate CSRF token
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['admin_csrf_token']) {
        $errors[] = 'Invalid security token. Please try again.';
    } else {
        // Validate input
        $fqdn = trim(strtolower($_POST['fqdn'] ?? ''));
        $active = intval($_POST['active'] ?? 1);
        $run_dns_check = isset($_POST['run_dns_check']) && $_POST['run_dns_check'] == '1';
        
        // Validation
        if (empty($fqdn)) {
            $errors[] = 'Domain name (FQDN) is required.';
        } elseif (!filter_var($fqdn, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            $errors[] = 'Please enter a valid domain name.';
        }
        
        // Check if domain already exists
        if (!empty($fqdn)) {
            $domain_check = $conn->prepare("SELECT id FROM dmarc_domains WHERE fqdn = ?");
            $domain_check->bind_param("s", $fqdn);
            $domain_check->execute();
            if ($domain_check->get_result()->num_rows > 0) {
                $errors[] = 'This domain is already registered in the system.';
            }
        }
        
        // Hosted-tier plan cap (0 = unlimited): refuse at the limit
        // with an upgrade message. Enforced here and in the API
        // add-domain path via the shared resolver helper.
        if (empty($errors)) {
            $domain_cap = dmarc_domain_cap_status($conn);
            if ($domain_cap['reached']) {
                $errors[] = 'Your plan allows up to ' . $domain_cap['limit'] . ' monitored domains and this instance already has ' . $domain_cap['count'] . '. Upgrade your plan to add more domains.';
            }
        }
        
        // If no validation errors, create the domain
        if (empty($errors)) {
            try {
                $conn->begin_transaction();
                
                // Insert domain
                $stmt = $conn->prepare("
                    INSERT INTO dmarc_domains (fqdn, active, created_time, updated_time) 
                    VALUES (?, ?, NOW(), NOW())
                ");
                $stmt->bind_param("si", $fqdn, $active);
                $stmt->execute();
                $domain_id = $conn->insert_id;
                
                // Create DNS status record
                $dns_stmt = $conn->prepare("
                    INSERT INTO dmarc_dns_status (dom_id, dns_status, dns_last_checked) 
                    VALUES (?, 0, NULL)
                ");
                $dns_stmt->bind_param("i", $domain_id);
                $dns_stmt->execute();
                
                // Log the activity
                logAdminActivity(
                    getCurrentAdmin()['id'],
                    'create_domain',
                    'domain',
                    $domain_id,
                    [
                        'domain' => $fqdn,
                        'active' => $active,
                        'run_dns_check' => $run_dns_check
                    ],
                    $fqdn
                );
                
                $conn->commit();

                // Run the DNS check at add time so the domains list and the
                // dashboard show the real status immediately — the stub row
                // inserted above otherwise reads as "fail" until someone
                // opens the checker manually. Never block creation on it.
                try {
                    runDomainDnsCheck($conn, $domain_id, $fqdn, getDmarcReportAddress($conn));
                } catch (Exception $e) {
                    // The manual checker remains available from the domains list.
                }
                
                // Redirect based on options
                if (isset($_POST['redirect_back']) && $_POST['redirect_back'] == '1') {
                    // Quick add from domain list - redirect back with success message
                    header('Location: /domains/?added=1&domain=' . urlencode($fqdn));
                    exit();
                } elseif ($run_dns_check) {
                    // Redirect to DNS check page
                    header('Location: /domains/dns-check.php?id=' . $domain_id . '&created=1');
                    exit();
                } else {
                    // Redirect back to domain list
                    header('Location: /domains/?added=1&domain=' . urlencode($fqdn));
                    exit();
                }
                
            } catch (Exception $e) {
                $conn->rollback();
                $errors[] = 'Error creating domain: ' . $e->getMessage();
            }
        }
    }
}

$page_title = 'Add Domain';
$page_header = 'Add Domain';
$page_description = 'Add a new monitored domain';

include __DIR__ . '/../inc/header.php';
?>

<!-- Back Navigation -->
<div class="d-flex justify-content-end mb-4">
    <a href="/domains/" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-left me-2"></i>Back to Domains
    </a>
</div>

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

<!-- Add Domain Form -->
<form method="POST" class="needs-validation" novalidate>
    <?php echo generateCSRFField(); ?>
    
    <div class="row">
        <div class="col-lg-8">
            <div class="card">
                <div class="card-header bg-white">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-globe me-2 text-primary"></i>
                        Domain Information
                    </h5>
                </div>
                <div class="card-body">
                    <div class="mb-4">
                        <label for="fqdn" class="form-label">Domain Name (FQDN) <span class="text-danger">*</span></label>
                        <input type="text" class="form-control form-control-lg" id="fqdn" name="fqdn" 
                               value="<?php echo htmlspecialchars($_POST['fqdn'] ?? ''); ?>" 
                               placeholder="example.com" required 
                               pattern="^[a-zA-Z0-9]([a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?(\.[a-zA-Z0-9]([a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?)*$">
                        <div class="form-text">
                            Enter the fully qualified domain name (e.g., example.com, subdomain.example.com)
                        </div>
                        <div class="invalid-feedback">
                            Please provide a valid domain name.
                        </div>
                    </div>
                    
                    <div class="mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="active" name="active" value="1" 
                                   <?php echo ($_POST['active'] ?? 1) ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="active">
                                <strong>Active Domain</strong>
                            </label>
                        </div>
                        <div class="form-text">
                            Active domains are monitored for DMARC reports and included in DNS checks.
                        </div>
                    </div>
                    
                    <div class="mb-3">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="run_dns_check" name="run_dns_check" value="1" checked>
                            <label class="form-check-label" for="run_dns_check">
                                <strong>Run DNS Check After Adding</strong>
                            </label>
                        </div>
                        <div class="form-text">
                            Automatically check SPF, DKIM, and DMARC records after creating the domain.
                        </div>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="col-lg-4">
            <div class="card">
                <div class="card-header bg-white">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-info-circle me-2 text-primary"></i>
                        Domain Setup Guide
                    </h5>
                </div>
                <div class="card-body">
                    <div class="alert alert-info">
                        <h6><i class="bi bi-lightbulb me-2"></i>Quick Setup Guide</h6>
                        <p class="mb-2">After adding the domain, you'll need to:</p>
                        <ol class="mb-0 ps-3">
                            <li>Run the DNS checker to verify current records</li>
                            <li>Update SPF record to include DMARC reporting</li>
                            <li>Configure DKIM signing</li>
                            <li>Set up DMARC policy record</li>
                        </ol>
                    </div>
                    
                    <div class="mb-3">
                        <h6>Domain Validation</h6>
                        <ul class="list-unstyled mb-0">
                            <li><i class="bi bi-check-circle text-success me-2"></i>Valid domain format</li>
                            <li><i class="bi bi-check-circle text-success me-2"></i>Domain uniqueness check</li>
                            <li><i class="bi bi-check-circle text-success me-2"></i>DNS status record created</li>
                        </ul>
                    </div>
                    
                </div>
            </div>
        </div>
    </div>
    
    <!-- Form Actions -->
    <div class="card mt-4">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <button type="submit" class="btn btn-primary btn-lg">
                        <i class="bi bi-plus-circle me-2"></i>Add Domain
                    </button>
                    <a href="/domains/" class="btn btn-outline-secondary btn-lg ms-3">
                        Cancel
                    </a>
                </div>
                
                <div class="text-muted">
                    <small><span class="text-danger">*</span> Required fields</small>
                </div>
            </div>
        </div>
    </div>
</form>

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

// Domain format validation
document.getElementById('fqdn').addEventListener('input', function() {
    let value = this.value.toLowerCase().trim();
    this.value = value;
    
    // Basic domain validation feedback
    const isValid = /^[a-zA-Z0-9]([a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?(\.[a-zA-Z0-9]([a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?)*$/.test(value);
    
    if (value && !isValid) {
        this.setCustomValidity('Please enter a valid domain name (e.g., example.com)');
    } else {
        this.setCustomValidity('');
    }
});
</script>

<?php include __DIR__ . '/../inc/footer.php'; ?>
