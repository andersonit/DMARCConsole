            </main>
        </div>
    </div>
    
    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    
    <!-- Admin JavaScript -->
    <script>
        // Sidebar toggle functionality
        document.addEventListener('DOMContentLoaded', function() {
            const sidebarToggle = document.getElementById('sidebarToggle');
            const sidebar = document.getElementById('adminSidebar');
            const content = document.getElementById('adminContent');
            
            if (sidebarToggle) {
                sidebarToggle.addEventListener('click', function() {
                    if (window.innerWidth <= 768) {
                        sidebar.classList.toggle('show');
                    } else {
                        sidebar.classList.toggle('collapsed');
                        content.classList.toggle('expanded');
                    }
                });
            }
            
            // Close sidebar on mobile when clicking outside
            document.addEventListener('click', function(e) {
                if (window.innerWidth <= 768) {
                    if (!sidebar.contains(e.target) && !sidebarToggle.contains(e.target)) {
                        sidebar.classList.remove('show');
                    }
                }
            });
            
            // Handle window resize
            window.addEventListener('resize', function() {
                if (window.innerWidth > 768) {
                    sidebar.classList.remove('show');
                    if (sidebar.classList.contains('collapsed')) {
                        content.classList.add('expanded');
                    } else {
                        content.classList.remove('expanded');
                    }
                } else {
                    sidebar.classList.remove('collapsed');
                    content.classList.remove('expanded');
                }
            });
            
            // Auto-dismiss flash messages after 5 seconds. Opt-in only: alerts carrying
            // .alert-auto-dismiss are transient POST-result flashes. Every other alert
            // (status displays, in-form guidance, in-modal warnings) is persistent.
            const alerts = document.querySelectorAll('.alert.alert-auto-dismiss');
            alerts.forEach(function(alert) {
                setTimeout(function() {
                    const bsAlert = new bootstrap.Alert(alert);
                    bsAlert.close();
                }, 5000);
            });
            
            // Confirm delete actions
            const deleteButtons = document.querySelectorAll('[data-confirm-delete]');
            deleteButtons.forEach(function(button) {
                button.addEventListener('click', function(e) {
                    const message = this.getAttribute('data-confirm-delete') || 'Are you sure you want to delete this item?';
                    if (!confirm(message)) {
                        e.preventDefault();
                        return false;
                    }
                });
            });
            
            // Loading states for form submissions
            const forms = document.querySelectorAll('form[data-loading]');
            forms.forEach(function(form) {
                form.addEventListener('submit', function() {
                    const submitBtn = form.querySelector('button[type="submit"], input[type="submit"]');
                    if (submitBtn) {
                        const originalText = submitBtn.textContent || submitBtn.value;
                        const loadingText = form.getAttribute('data-loading') || 'Please wait...';
                        
                        submitBtn.disabled = true;
                        if (submitBtn.tagName === 'BUTTON') {
                            submitBtn.innerHTML = '<span class="loading-spinner me-2"></span>' + loadingText;
                        } else {
                            submitBtn.value = loadingText;
                        }
                        
                        // Re-enable after 30 seconds as fallback
                        setTimeout(function() {
                            submitBtn.disabled = false;
                            if (submitBtn.tagName === 'BUTTON') {
                                submitBtn.textContent = originalText;
                            } else {
                                submitBtn.value = originalText;
                            }
                        }, 30000);
                    }
                });
            });
            
            // Tooltips
            const tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
            const tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
                return new bootstrap.Tooltip(tooltipTriggerEl);
            });
            
            // Popovers
            const popoverTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="popover"]'));
            const popoverList = popoverTriggerList.map(function (popoverTriggerEl) {
                return new bootstrap.Popover(popoverTriggerEl);
            });
        });
        
        // Utility functions
        window.AdminUtils = {
            // Show loading state
            showLoading: function(element, text) {
                text = text || 'Loading...';
                element.disabled = true;
                element.innerHTML = '<span class="loading-spinner me-2"></span>' + text;
            },
            
            // Hide loading state
            hideLoading: function(element, originalText) {
                element.disabled = false;
                element.textContent = originalText;
            },
            
            // Show success message
            showSuccess: function(message) {
                this.showAlert(message, 'success');
            },
            
            // Show error message
            showError: function(message) {
                this.showAlert(message, 'danger');
            },
            
            // Show alert
            showAlert: function(message, type) {
                type = type || 'info';
                const alertHtml = `
                    <div class="alert alert-${type} alert-dismissible fade show" role="alert">
                        ${message}
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                `;
                
                const alertContainer = document.querySelector('.admin-main');
                if (alertContainer) {
                    alertContainer.insertAdjacentHTML('afterbegin', alertHtml);
                    
                    // Auto-dismiss after 5 seconds
                    setTimeout(function() {
                        const alert = alertContainer.querySelector('.alert');
                        if (alert) {
                            const bsAlert = new bootstrap.Alert(alert);
                            bsAlert.close();
                        }
                    }, 5000);
                }
            },
            
            // AJAX helper
            ajax: function(url, options) {
                options = options || {};
                
                const defaults = {
                    method: 'GET',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                };
                
                // Add CSRF token if available
                const csrfToken = document.querySelector('meta[name="csrf-token"]');
                if (csrfToken) {
                    defaults.headers['X-CSRF-Token'] = csrfToken.getAttribute('content');
                }
                
                const config = Object.assign(defaults, options);
                
                return fetch(url, config)
                    .then(response => {
                        if (!response.ok) {
                            throw new Error('Network response was not ok');
                        }
                        return response.json();
                    });
            },
            
            // Format number with commas
            formatNumber: function(num) {
                return num.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ',');
            },
            
            // Format bytes
            formatBytes: function(bytes, decimals) {
                decimals = decimals || 2;
                if (bytes === 0) return '0 Bytes';
                
                const k = 1024;
                const sizes = ['Bytes', 'KB', 'MB', 'GB', 'TB'];
                const i = Math.floor(Math.log(bytes) / Math.log(k));
                
                return parseFloat((bytes / Math.pow(k, i)).toFixed(decimals)) + ' ' + sizes[i];
            },
            
            // Copy to clipboard
            copyToClipboard: function(text) {
                if (navigator.clipboard) {
                    return navigator.clipboard.writeText(text);
                } else {
                    // Fallback for older browsers
                    const textArea = document.createElement('textarea');
                    textArea.value = text;
                    document.body.appendChild(textArea);
                    textArea.select();
                    document.execCommand('copy');
                    document.body.removeChild(textArea);
                    return Promise.resolve();
                }
            }
        };
        
        // Global error handler
        window.addEventListener('error', function(e) {
            console.error('Admin Panel Error:', e.error);
            // You could send this to a logging service
        });
        
        // Handle unhandled promise rejections
        window.addEventListener('unhandledrejection', function(e) {
            console.error('Unhandled Promise Rejection:', e.reason);
            // You could send this to a logging service
        });
    </script>
    
    <?php if (isset($additional_js)): ?>
        <?php echo $additional_js; ?>
    <?php endif; ?>
    
    <!-- Page-specific JavaScript -->
    <?php if (isset($page_js) && !empty($page_js)): ?>
        <script>
            <?php echo $page_js; ?>
        </script>
    <?php endif; ?>
</body>
</html>
