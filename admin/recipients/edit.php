<?php
/**
 * Admin Recipient Management - Edit Recipient
 */

require_once __DIR__ . '/../inc/bootstrap.php';

// Check permissions
requireAdminLogin();
if (!hasAdminPermission('edit_recipients')) {
    header('Location: /403.php');
    exit();
}

$recipient_id = intval($_GET['id'] ?? 0);
if (!$recipient_id) {
    header('Location: /recipients/');
    exit();
}

// Get recipient details
$stmt = $conn->prepare("
    SELECT u.*
    FROM dmarc_recipients u
    WHERE u.id = ?
");
$stmt->bind_param("i", $recipient_id);
$stmt->execute();
$recipient = $stmt->get_result()->fetch_assoc();

if (!$recipient) {
    header('Location: /recipients/');
    exit();
}

// Get all active monitored domains (for the domain-selection control)
$active_domains = [];
$domains_result = $conn->query("SELECT id, fqdn FROM dmarc_domains WHERE active = 1 ORDER BY fqdn");
while ($row = $domains_result->fetch_assoc()) {
    $active_domains[] = $row;
}

// Get the ids of the domains a recipient currently receives reports for
function getRecipientDomainIds($conn, $recipient_id) {
    $ids = [];
    $stmt = $conn->prepare("SELECT domain_id FROM dmarc_recipient_domains WHERE recipient_id = ? ORDER BY domain_id");
    $stmt->bind_param("i", $recipient_id);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $ids[] = intval($row['domain_id']);
    }
    $stmt->close();
    return $ids;
}

// Human-readable summary of which domains a recipient's reports cover
function recipientCoverageText($active_domains, $recipient_domain_ids) {
    $active_ids = array_map(function($d) { return intval($d['id']); }, $active_domains);
    $covered_ids = array_values(array_intersect($active_ids, $recipient_domain_ids));
    if (count($covered_ids) === count($active_ids)) {
        return 'Receives summary reports covering all monitored domains.';
    }
    if (empty($covered_ids)) {
        return 'Receives no summary reports (no domains selected).';
    }
    $names = [];
    foreach ($active_domains as $domain) {
        if (in_array(intval($domain['id']), $covered_ids, true)) {
            $names[] = $domain['fqdn'];
        }
    }
    return 'Receives summary reports covering ' . count($covered_ids) . ' of ' . count($active_ids) . ' monitored domains: ' . implode(', ', $names) . '.';
}

$recipient_domain_ids = getRecipientDomainIds($conn, $recipient_id);

$errors = [];
$success_message = '';

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Validate CSRF token
    if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['admin_csrf_token']) {
        $errors[] = 'Invalid security token. Please try again.';
    } else {
        $action = $_POST['action'] ?? '';
        
        if ($action === 'update_recipient') {
            // Get form data
            $email = trim(strtolower($_POST['email'] ?? ''));
            $recipient_name = trim($_POST['recipient_name'] ?? '');
            $report_frequency = $_POST['report_frequency'] ?? 'weekly';
            $enabled = intval($_POST['enabled'] ?? 0);
            $verified = intval($_POST['verified'] ?? 0);

            // Selected domains. An absent field means an empty selection,
            // which is valid: the recipient then receives no summary reports.
            // Posted ids are filtered against the active domains, so stale
            // or forged values can never create rows for unknown domains.
            $posted_domains = $_POST['domains'] ?? [];
            if (!is_array($posted_domains)) {
                $posted_domains = [];
            }
            $active_domain_ids = array_map(function($d) { return intval($d['id']); }, $active_domains);
            $selected_domain_ids = [];
            foreach ($posted_domains as $posted_id) {
                $posted_id = intval($posted_id);
                if (in_array($posted_id, $active_domain_ids, true) && !in_array($posted_id, $selected_domain_ids, true)) {
                    $selected_domain_ids[] = $posted_id;
                }
            }
            sort($selected_domain_ids);

            // Validation
            if (empty($email)) {
                $errors[] = 'Email address is required.';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Please enter a valid email address.';
            }
            
            if (!in_array($report_frequency, ['daily', 'weekly'])) {
                $errors[] = 'Invalid report frequency selected.';
            }
            
            // Check if email already exists (excluding current recipient)
            if (!empty($email)) {
                $email_check = $conn->prepare("SELECT id FROM dmarc_recipients WHERE email = ? AND id != ?");
                $email_check->bind_param("si", $email, $recipient_id);
                $email_check->execute();
                if ($email_check->get_result()->num_rows > 0) {
                    $errors[] = 'A recipient with this email address already exists.';
                }
            }
            
            // Update recipient if no errors
            if (empty($errors)) {
                try {
                    $conn->begin_transaction();
                    
                    // Update recipient
                    $email_verified_at = $verified && !$recipient['verified'] ? date('Y-m-d H:i:s') : $recipient['email_verified_at'];
                    
                    $stmt = $conn->prepare("
                        UPDATE dmarc_recipients 
                        SET email = ?, recipient_name = ?, report_frequency = ?, enabled = ?, verified = ?, email_verified_at = ?, updated_time = NOW() 
                        WHERE id = ?
                    ");
                    $stmt->bind_param("sssiisi", $email, $recipient_name, $report_frequency, $enabled, $verified, $email_verified_at, $recipient_id);
                    $stmt->execute();

                    // Replace the recipient's domain selection
                    $old_domain_ids = $recipient_domain_ids;
                    $delete_domains = $conn->prepare("DELETE FROM dmarc_recipient_domains WHERE recipient_id = ?");
                    $delete_domains->bind_param("i", $recipient_id);
                    $delete_domains->execute();
                    $delete_domains->close();

                    if (!empty($selected_domain_ids)) {
                        $insert_domain = $conn->prepare("INSERT INTO dmarc_recipient_domains (recipient_id, domain_id) VALUES (?, ?)");
                        foreach ($selected_domain_ids as $domain_id) {
                            $insert_domain->bind_param("ii", $recipient_id, $domain_id);
                            $insert_domain->execute();
                        }
                        $insert_domain->close();
                    }

                    $conn->commit();
                    
                    // Log the activity
                    logAdminActivity(
                        getCurrentAdmin()['id'],
                        'update_recipient',
                        'recipient',
                        $recipient_id,
                        [
                            'old_email' => $recipient['email'],
                            'new_email' => $email,
                            'old_enabled' => $recipient['enabled'],
                            'new_enabled' => $enabled,
                            'old_verified' => $recipient['verified'],
                            'new_verified' => $verified,
                            'old_domain_ids' => $old_domain_ids,
                            'new_domain_ids' => $selected_domain_ids
                        ],
                        $recipient['email']
                    );
                    
                    $success_message = 'Recipient updated successfully.';
                    
                    // Refresh recipient data
                    $stmt = $conn->prepare("SELECT * FROM dmarc_recipients WHERE id = ?");
                    $stmt->bind_param("i", $recipient_id);
                    $stmt->execute();
                    $recipient = $stmt->get_result()->fetch_assoc();
                    $recipient_domain_ids = getRecipientDomainIds($conn, $recipient_id);

                } catch (Exception $e) {
                    $conn->rollback();
                    $errors[] = 'Error updating recipient: ' . $e->getMessage();
                }
            }
            
        } elseif ($action === 'delete_recipient') {
            if (hasAdminPermission('delete_recipients')) {
                try {
                    $conn->begin_transaction();

                    // Delete the recipient's domain selections
                    $delete_domains = $conn->prepare("DELETE FROM dmarc_recipient_domains WHERE recipient_id = ?");
                    $delete_domains->bind_param("i", $recipient_id);
                    $delete_domains->execute();
                    $delete_domains->close();

                    // Delete recipient
                    $delete_recipient = $conn->prepare("DELETE FROM dmarc_recipients WHERE id = ?");
                    $delete_recipient->bind_param("i", $recipient_id);
                    $delete_recipient->execute();
                    
                    $conn->commit();
                    
                    // Log the activity
                    logAdminActivity(
                        getCurrentAdmin()['id'],
                        'delete_recipient',
                        'recipient',
                        $recipient_id,
                        [
                            'email' => $recipient['email']
                        ],
                        $recipient['email']
                    );
                    
                    // Redirect to recipients list
                    header("Location: /recipients/?success=" . urlencode('Recipient deleted successfully.'));
                    exit();
                    
                } catch (Exception $e) {
                    $conn->rollback();
                    $errors[] = 'Error deleting recipient: ' . $e->getMessage();
                }
            } else {
                $errors[] = 'You do not have permission to delete recipients.';
            }
        }
    }
}

$page_title = 'Edit Recipient - ' . $recipient['email'];
$page_header = 'Edit Recipient';
$page_description = 'Manage recipient settings';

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

<!-- Recipient Overview Card -->
<div class="row mb-4">
    <div class="col-12">
        <div class="card">
            <div class="card-header bg-primary text-white">
                <div class="row align-items-center">
                    <div class="col-md-6">
                        <h5 class="card-title mb-0">
                            <i class="bi bi-person me-2"></i>
                            <?php echo htmlspecialchars($recipient['email']); ?>
                        </h5>
                        <?php if ($recipient['recipient_name']): ?>
                            <small class="opacity-75"><?php echo htmlspecialchars($recipient['recipient_name']); ?></small>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-6 text-end">
                        <?php if ($recipient['enabled']): ?>
                            <span class="badge bg-success">Enabled</span>
                        <?php else: ?>
                            <span class="badge bg-danger">Disabled</span>
                        <?php endif; ?>
                        
                        <?php if ($recipient['verified']): ?>
                            <span class="badge bg-success">Verified</span>
                        <?php else: ?>
                            <span class="badge bg-warning">Unverified</span>
                        <?php endif; ?>
                        
                        <br><small class="opacity-75">Report Frequency: <?php echo ucfirst($recipient['report_frequency']); ?></small>
                    </div>
                </div>
            </div>
            <div class="card-body">
                <div class="row">
                    <div class="col-md-12">
                        <h6>Recipient Information</h6>
                        <div class="mb-3">
                            <strong><?php echo htmlspecialchars($recipient['recipient_name'] ?: $recipient['email']); ?></strong>
                            <br><small class="text-muted"><?php echo htmlspecialchars($recipient['email']); ?></small>
                            <br><small class="text-muted"><?php echo htmlspecialchars(recipientCoverageText($active_domains, $recipient_domain_ids)); ?></small>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Main Content -->
<div class="row">
    <!-- Edit Form -->
    <div class="col-lg-8">
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-pencil me-2"></i>Recipient Settings
                </h5>
            </div>
            <div class="card-body">
                <form method="POST" class="needs-validation" novalidate>
                    <?php echo generateCSRFField(); ?>
                    <input type="hidden" name="action" value="update_recipient">
                    
                    <div class="mb-3">
                        <label for="email" class="form-label">Email Address <span class="text-danger">*</span></label>
                        <input type="email" class="form-control" id="email" name="email" 
                               value="<?php echo htmlspecialchars($recipient['email']); ?>" 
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
                               value="<?php echo htmlspecialchars($recipient['recipient_name']); ?>">
                        <div class="form-text">
                            Optional display name for the recipient.
                        </div>
                    </div>
                    
                    <div class="mb-3">
                        <label for="report_frequency" class="form-label">Report Frequency <span class="text-danger">*</span></label>
                        <select class="form-select" id="report_frequency" name="report_frequency" required>
                            <option value="weekly" <?php echo $recipient['report_frequency'] === 'weekly' ? 'selected' : ''; ?>>Weekly</option>
                            <option value="daily" <?php echo $recipient['report_frequency'] === 'daily' ? 'selected' : ''; ?>>Daily</option>
                        </select>
                        <div class="form-text">
                            How frequently the recipient should receive DMARC reports.
                        </div>
                    </div>
                    
                    <div class="mb-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="enabled" name="enabled" value="1" 
                                   <?php echo $recipient['enabled'] ? 'checked' : ''; ?>>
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
                                   <?php echo $recipient['verified'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="verified">
                                <strong>Email Verified</strong>
                            </label>
                        </div>
                        <div class="form-text">
                            Only verified recipients will receive DMARC reports.
                            <?php if ($recipient['email_verified_at']): ?>
                                <br><small class="text-success">Verified on <?php echo date('M j, Y g:i A', strtotime($recipient['email_verified_at'])); ?></small>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <div class="mb-4">
                        <label class="form-label">Monitored Domains</label>
                        <div class="border rounded p-3">
                            <div class="d-flex gap-2 mb-2">
                                <button type="button" class="btn btn-sm btn-outline-primary" onclick="setAllDomains(true)">
                                    <i class="bi bi-check-square me-1"></i>Select all
                                </button>
                                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="setAllDomains(false)">
                                    <i class="bi bi-square me-1"></i>Clear all
                                </button>
                            </div>
                            <div class="row">
                                <?php foreach ($active_domains as $domain): ?>
                                    <div class="col-md-6">
                                        <div class="form-check">
                                            <input class="form-check-input recipient-domain-checkbox" type="checkbox"
                                                   id="domain_<?php echo $domain['id']; ?>" name="domains[]"
                                                   value="<?php echo $domain['id']; ?>">
                                                   <?php echo in_array(intval($domain['id']), $recipient_domain_ids, true) ? 'checked' : ''; ?>>
                                            <label class="form-check-label" for="domain_<?php echo $domain['id']; ?>">
                                                <?php echo htmlspecialchars($domain['fqdn']); ?>
                                            </label>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="form-text">
                            This recipient's summary reports include only the selected domains.
                            Leave every box unchecked to stop summary emails for this recipient without disabling it.
                        </div>
                    </div>

                    <div class="d-flex justify-content-between">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-circle me-2"></i>Update Recipient
                        </button>
                        <div class="text-muted">
                            <small>Created: <?php echo date('M j, Y g:i A', strtotime($recipient['created_time'])); ?></small>
                            <?php if ($recipient['updated_time'] !== $recipient['created_time']): ?>
                                <br><small>Updated: <?php echo date('M j, Y g:i A', strtotime($recipient['updated_time'])); ?></small>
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
                    <?php if (!$recipient['verified']): ?>
                        <button type="button" class="btn btn-outline-success" onclick="quickVerify()">
                            <i class="bi bi-check-circle me-2"></i>Mark Verified
                        </button>
                    <?php endif; ?>
                    
                    <?php if (hasAdminPermission('delete_recipients')): ?>
                    <hr>
                    <button type="button" class="btn btn-outline-danger" onclick="confirmDelete()">
                        <i class="bi bi-trash me-2"></i>Delete Recipient
                    </button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Delete Confirmation Modal -->
<?php if (hasAdminPermission('delete_recipients')): ?>
<div class="modal fade" id="deleteModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Delete Recipient</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-danger alert-permanent">
                    <i class="bi bi-exclamation-triangle me-2"></i>
                    <strong>Warning!</strong> This action cannot be undone.
                </div>
                <p>Are you sure you want to delete the recipient <strong><?php echo htmlspecialchars($recipient['email']); ?></strong>?</p>
                <p>This will also remove:</p>
                <ul>
                    <li>All recipient settings and preferences</li>
                    <li>Their domain selections for summary reports</li>
                </ul>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <form method="POST" style="display: inline;">
                    <?php echo generateCSRFField(); ?>
                    <input type="hidden" name="action" value="delete_recipient">
                    <button type="submit" class="btn btn-danger">
                        <i class="bi bi-trash me-2"></i>Delete Recipient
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

// Domain selection helpers
function setAllDomains(checked) {
    document.querySelectorAll('.recipient-domain-checkbox').forEach(function(cb) {
        cb.checked = checked;
    });
}

// Delete confirmation
function confirmDelete() {
    const modal = new bootstrap.Modal(document.getElementById('deleteModal'));
    modal.show();
}

// Quick verify
function quickVerify() {
    if (confirm('Mark this recipient as verified?')) {
        document.getElementById('verified').checked = true;
        // Auto-submit the form
        document.querySelector('form').submit();
    }
}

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
