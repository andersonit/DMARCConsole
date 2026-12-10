<?php
/**
 * Admin Recipient Management - Add Recipient
 */

require_once __DIR__ . '/../inc/bootstrap.php';

// Check permissions
requireAdminLogin();
if (!hasAdminPermission('create_recipients')) {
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
        // Get form data
        $email = trim(strtolower($_POST['email'] ?? ''));
        $recipient_name = trim($_POST['recipient_name'] ?? '');
        $report_frequency = $_POST['report_frequency'] ?? 'weekly';
        $enabled = intval($_POST['enabled'] ?? 1);
        $verified = intval($_POST['verified'] ?? 0);
        
        // Validation
        if (empty($email)) {
            $errors[] = 'Email address is required.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Please enter a valid email address.';
        }
        
        if (!in_array($report_frequency, ['daily', 'weekly'])) {
            $errors[] = 'Invalid report frequency selected.';
        }
        
        // Check if email already exists
        if (!empty($email)) {
            $email_check = $conn->prepare("SELECT id FROM dmarc_recipients WHERE email = ?");
            $email_check->bind_param("s", $email);
            $email_check->execute();
            if ($email_check->get_result()->num_rows > 0) {
                $errors[] = 'A recipient with this email address already exists.';
            }
        }
        
        // Create recipient if no errors
        if (empty($errors)) {
            try {
                $conn->begin_transaction();
                
                // Insert recipient
                $stmt = $conn->prepare("
                    INSERT INTO dmarc_recipients (email, recipient_name, report_frequency, enabled, verified, email_verified_at, created_time, updated_time) 
                    VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())
                ");
                
                $email_verified_at = $verified ? date('Y-m-d H:i:s') : null;
                $stmt->bind_param("sssiis", $email, $recipient_name, $report_frequency, $enabled, $verified, $email_verified_at);
                $stmt->execute();
                $recipient_id = $conn->insert_id;

                // New recipients start out covering all active monitored
                // domains; trim the selection afterwards via Edit Recipient.
                $domain_stmt = $conn->prepare("
                    INSERT INTO dmarc_recipient_domains (recipient_id, domain_id)
                    SELECT ?, id FROM dmarc_domains WHERE active = 1
                ");
                $domain_stmt->bind_param("i", $recipient_id);
                $domain_stmt->execute();
                $domain_stmt->close();

                $conn->commit();
                
                // Log the activity
                logAdminActivity(
                    getCurrentAdmin()['id'],
                    'create_recipient',
                    'recipient',
                    $recipient_id,
                    [
                        'email' => $email,
                        'recipient_name' => $recipient_name,
                        'report_frequency' => $report_frequency,
                        'enabled' => $enabled,
                        'verified' => $verified
                    ],
                    $email
                );
                
                $success_message = 'Recipient created successfully.';
                
                // Clear form data
                $email = $recipient_name = '';
                $report_frequency = 'weekly';
                $enabled = 1;
                $verified = 0;
                
            } catch (Exception $e) {
                $conn->rollback();
                $errors[] = 'Error creating recipient: ' . $e->getMessage();
            }
        }
    }
}

$page_title = 'Add Recipient';
$page_header = 'Add Recipient';
$page_description = 'Create a new summary report recipient';

include __DIR__ . '/../inc/header.php';
?>

<!-- Back Navigation -->
<div class="d-flex justify-content-end mb-4">
    <a href="/recipients/" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-left me-2"></i>Back to Recipients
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

<!-- Add Recipient Form -->
<div class="row">
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-person-plus me-2"></i>Recipient Information
                </h5>
            </div>
            <div class="card-body">
                <form method="POST" class="needs-validation" novalidate>
                    <?php echo generateCSRFField(); ?>
                    
                    <div class="mb-3">
                        <label for="email" class="form-label">Email Address <span class="text-danger">*</span></label>
                        <input type="email" class="form-control" id="email" name="email" 
                               value="<?php echo htmlspecialchars($email ?? ''); ?>" 
                               required>
                        <div class="form-text">
                            The email address where DMARC reports will be sent.
                        </div>
                        <div class="invalid-feedback">
                            Please provide a valid email address.
                        </div>
                    </div>
                    
                    <div class="mb-3">
                        <label for="recipient_name" class="form-label">Display Name</label>
                        <input type="text" class="form-control" id="recipient_name" name="recipient_name" 
                               value="<?php echo htmlspecialchars($recipient_name ?? ''); ?>">
                        <div class="form-text">
                            Optional display name for the recipient (e.g., "John Smith" or "IT Security Team").
                        </div>
                    </div>
                    
                    <div class="mb-3">
                        <label for="report_frequency" class="form-label">Report Frequency <span class="text-danger">*</span></label>
                        <select class="form-select" id="report_frequency" name="report_frequency" required>
                            <option value="weekly" <?php echo ($report_frequency ?? 'weekly') === 'weekly' ? 'selected' : ''; ?>>Weekly</option>
                            <option value="daily" <?php echo ($report_frequency ?? 'weekly') === 'daily' ? 'selected' : ''; ?>>Daily</option>
                        </select>
                        <div class="form-text">
                            How frequently the recipient should receive DMARC reports.
                        </div>
                    </div>
                    
                    <div class="mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="enabled" name="enabled" value="1" 
                                   <?php echo ($enabled ?? 1) ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="enabled">
                                <strong>Enabled</strong>
                            </label>
                        </div>
                        <div class="form-text">
                            Enabled recipients will receive DMARC reports.
                        </div>
                    </div>
                    
                    <div class="mb-4">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="verified" name="verified" value="1" 
                                   <?php echo ($verified ?? 0) ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="verified">
                                <strong>Mark as Verified</strong>
                            </label>
                        </div>
                        <div class="form-text">
                            Skip email verification process and mark recipient as verified immediately.
                        </div>
                    </div>
                    
                    <div class="mb-4">
                        <div class="alert alert-info">
                            <i class="bi bi-info-circle me-2"></i>
                            New recipients start out covering <strong>all monitored domains</strong>. Use Edit Recipient afterwards to limit which domains a recipient receives reports for.
                        </div>
                    </div>
                    <div class="d-flex justify-content-between">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-circle me-2"></i>Create Recipient
                        </button>
                        <a href="/recipients/" class="btn btn-outline-secondary">
                            <i class="bi bi-x-circle me-2"></i>Cancel
                        </a>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <!-- Sidebar -->
    <div class="col-lg-4">
        <!-- Help Card -->
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-question-circle me-2"></i>Recipient Help
                </h5>
            </div>
            <div class="card-body">
                <h6>Email Address</h6>
                <p class="small text-muted">
                    The recipient will receive DMARC reports at this email address. Make sure it's a valid, monitored inbox.
                </p>
                
                <h6>Report Frequency</h6>
                <p class="small text-muted">
                    <strong>Weekly:</strong> Reports sent once per week (recommended)<br>
                    <strong>Daily:</strong> Reports sent daily (higher volume)
                </p>
                
                <h6>Verification</h6>
                <p class="small text-muted">
                    Normally recipients must verify their email address. Admin users can skip this step by checking "Mark as Verified".
                </p>
                
                <h6>Coverage</h6>
                <p class="small text-muted">
                    New recipients receive summary reports covering all monitored domains. Edit the recipient to choose a specific set of domains.
                </p>
            </div>
        </div>
    </div>
</div>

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

// Email validation
document.getElementById('email').addEventListener('input', function() {
    let value = this.value.toLowerCase().trim();
    this.value = value;
    
    const isValid = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value);
    
    if (value && !isValid) {
        this.setCustomValidity('Please enter a valid email address');
    } else {
        this.setCustomValidity('');
    }
});
</script>

<?php include __DIR__ . '/../inc/footer.php'; ?>
