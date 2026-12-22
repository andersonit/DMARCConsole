<?php
// White-label brand (Settings -> Site Name / Logo URL); falls back to the
// built-in DMARCConsole identity when unset.
$brand = dmarc_brand($conn ?? $pdo ?? null);
$brand_name = $brand['name'];
$brand_logo = $brand['logo_url'] !== '' ? $brand['logo_url'] : '/assets/logo-white.svg';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo isset($page_title) ? htmlspecialchars($page_title) . ' - ' : ''; ?><?php echo htmlspecialchars($brand_name); ?></title>
    <link rel="icon" type="image/svg+xml" href="/favicon.svg">
    <link rel="icon" type="image/png" sizes="16x16" href="/favicon-16.png">
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32.png">
    <link rel="icon" type="image/png" sizes="48x48" href="/favicon-48.png">
    <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
    
    <!-- Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootswatch@5.3.7/dist/spacelab/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    
    <!-- Admin Custom CSS -->
    <style>
        :root {
            --admin-primary: #0d6efd;
            --admin-secondary: #6c757d;
            --admin-success: #198754;
            --admin-danger: #dc3545;
            --admin-warning: #ffc107;
            --admin-info: #0dcaf0;
            --admin-dark: #212529;
            --admin-sidebar-width: 250px;
        }
        
        body {
            font-size: 0.9rem;
            background-color: #f8f9fa;
        }
        
        .admin-wrapper {
            display: flex;
            min-height: 100vh;
        }
        
        .admin-sidebar {
            width: var(--admin-sidebar-width);
            background: linear-gradient(#7191b3, #446e9b 50%, #3f658f);
            color: white;
            position: fixed;
            height: 100vh;
            overflow-y: auto;
            z-index: 1000;
            transition: transform 0.3s ease;
        }
        
        .admin-sidebar.collapsed {
            transform: translateX(-100%);
        }
        
        .admin-content {
            flex: 1;
            margin-left: var(--admin-sidebar-width);
            transition: margin-left 0.3s ease;
        }
        
        .admin-content.expanded {
            margin-left: 0;
        }
        
        .admin-header {
            background: white;
            border-bottom: 1px solid #dee2e6;
            padding: 1rem 1.5rem;
            position: sticky;
            top: 0;
            z-index: 999;
        }
        
        .admin-main {
            padding: 1.5rem;
        }
        
        .sidebar-brand {
            padding: 1.5rem 1rem;
            border-bottom: 1px solid rgba(255,255,255,0.1);
            text-decoration: none;
            color: white;
            display: block;
        }
        
        .sidebar-brand:hover {
            color: white;
            text-decoration: none;
        }
        
        .sidebar-nav {
            padding: 1rem 0;
        }
        
        .nav-item {
            margin: 0.25rem 0;
        }
        
        .nav-link {
            color: rgba(255,255,255,0.8);
            padding: 0.75rem 1rem;
            border-radius: 0;
            transition: all 0.3s ease;
            display: flex;
            align-items: center;
        }
        
        .nav-link:hover {
            color: white;
            background: rgba(255,255,255,0.1);
        }
        
        .nav-link.active {
            color: white;
            background: rgba(255,255,255,0.2);
            border-right: 3px solid white;
        }
        
        .nav-link i {
            width: 1.5rem;
            margin-right: 0.5rem;
        }
        
        .submenu {
            background: rgba(0,0,0,0.1);
            padding: 0;
        }
        
        .submenu .nav-link {
            padding-left: 3rem;
            font-size: 0.85rem;
        }

        /* Phase 3.19: Spacelab primary card and table headers, site-wide
           (graduated from the Phase 3.17 Settings-page trial). */
        .card-header {
            background-image: linear-gradient(#7191b3, #446e9b 50%, #3f658f);
            color: #fff;
            border-bottom: 1px solid #36587c;
        }

        .card-header .text-muted {
            color: rgba(255, 255, 255, 0.75) !important;
        }

        /* Table column headers use the theme's Light gradient with dark
           text, so they sit quietly under the Primary card headers. */
        .table > thead > tr > th {
            background-image: linear-gradient(#f2f2f2, #eeeeee 50%, #dbdbdb);
            color: #333;
            border-color: #bebebe;
        }

        .table > thead > tr > th a {
            color: #333;
            text-decoration: none;
        }
        
        .user-dropdown .dropdown-toggle::after {
            display: none;
        }
        
        .stats-card {
            border: none;
            border-radius: 10px;
            box-shadow: 0 0.125rem 0.25rem rgba(0,0,0,0.075);
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }
        
        .stats-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 0.5rem 1rem rgba(0,0,0,0.15);
        }
        
        .stats-icon {
            width: 3rem;
            height: 3rem;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.5rem;
            color: white;
        }
        
        .table-actions {
            white-space: nowrap;
        }
        
        .table-actions .btn {
            padding: 0.25rem 0.5rem;
            font-size: 0.75rem;
        }
        
        .activity-item {
            padding: 0.75rem;
            border-bottom: 1px solid #dee2e6;
        }
        
        .activity-item:last-child {
            border-bottom: none;
        }
        
        .activity-icon {
            width: 2rem;
            height: 2rem;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 0.875rem;
            color: white;
            margin-right: 0.75rem;
        }
        
        @media (max-width: 768px) {
            .admin-sidebar {
                transform: translateX(-100%);
            }
            
            .admin-sidebar.show {
                transform: translateX(0);
            }
            
            .admin-content {
                margin-left: 0;
            }
        }
        
        .sidebar-toggle {
            display: none;
            background: none;
            border: none;
            font-size: 1.25rem;
            color: #6c757d;
        }
        
        @media (max-width: 768px) {
            .sidebar-toggle {
                display: inline-block;
            }
        }
        
        .loading-spinner {
            display: inline-block;
            width: 1rem;
            height: 1rem;
            border: 2px solid #f3f3f3;
            border-top: 2px solid #007bff;
            border-radius: 50%;
            animation: spin 1s linear infinite;
        }
        
        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }
        
        .status-indicator {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            display: inline-block;
            margin-right: 0.5rem;
        }
        
        .status-indicator.online {
            background-color: #28a745;
        }
        
        .status-indicator.offline {
            background-color: #dc3545;
        }
        
        .status-indicator.warning {
            background-color: #ffc107;
        }
    </style>
    
    <?php if (isset($additional_css)): ?>
        <?php echo $additional_css; ?>
    <?php endif; ?>
</head>
<body>
    <div class="admin-wrapper">
        <!-- Sidebar -->
        <nav class="admin-sidebar" id="adminSidebar">
            <a href="/" class="sidebar-brand">
                <div class="d-flex align-items-center">
                    <img src="<?php echo htmlspecialchars($brand_logo); ?>" alt="<?php echo htmlspecialchars($brand_name); ?> logo" height="26" class="me-2">
                    <div>
                        <strong><?php echo htmlspecialchars($brand_name); ?></strong><br>
                        <small class="opacity-75">Admin Panel</small>
                    </div>
                </div>
            </a>
            
            <div class="sidebar-nav">
                <?php 
                $menuItems = getAdminMenuItems();
                $currentPath = $_SERVER['REQUEST_URI'];
                $currentPath = strtok($currentPath, '?'); // Remove query string
                
                foreach ($menuItems as $item): 
                    $isActive = isMenuItemActive($item['url']);
                    $hasSubmenu = isset($item['submenu']) && !empty($item['submenu']);
                    if (!$isActive && $hasSubmenu) {
                        foreach ($item['submenu'] as $subitem) {
                            if (isMenuItemActive($subitem['url'])) {
                                $isActive = true;
                                break;
                            }
                        }
                    }
                ?>
                    <div class="nav-item">
                        <?php if ($hasSubmenu): ?>
                            <a class="nav-link <?php echo $isActive ? 'active' : ''; ?>" 
                               data-bs-toggle="collapse" 
                               href="#submenu-<?php echo md5($item['title']); ?>" 
                               role="button" 
                               aria-expanded="<?php echo $isActive ? 'true' : 'false'; ?>">
                                <i class="<?php echo $item['icon']; ?>"></i>
                                <?php echo htmlspecialchars($item['title']); ?>
                                <i class="bi bi-chevron-down ms-auto"></i>
                            </a>
                            <div class="collapse submenu <?php echo $isActive ? 'show' : ''; ?>" 
                                 id="submenu-<?php echo md5($item['title']); ?>">
                                <?php foreach ($item['submenu'] as $subitem): ?>
                                    <a class="nav-link <?php echo isMenuItemActive($subitem['url']) ? 'active' : ''; ?>" 
                                       href="<?php echo htmlspecialchars($subitem['url']); ?>">
                                        <?php if (!empty($subitem['icon'])): ?><i class="<?php echo htmlspecialchars($subitem['icon']); ?> me-2"></i><?php endif; ?>
                                        <?php echo htmlspecialchars($subitem['title']); ?>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <a class="nav-link <?php echo $isActive ? 'active' : ''; ?>" 
                               href="<?php echo htmlspecialchars($item['url']); ?>">
                                <i class="<?php echo $item['icon']; ?>"></i>
                                <?php echo htmlspecialchars($item['title']); ?>
                            </a>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </nav>
        
        <!-- Main Content -->
        <div class="admin-content" id="adminContent">
            <!-- Header -->
            <header class="admin-header">
                <div class="d-flex justify-content-between align-items-center">
                    <div class="d-flex align-items-center">
                        <button class="sidebar-toggle me-3" id="sidebarToggle">
                            <i class="bi bi-list"></i>
                        </button>
                        
                        <?php if (isset($breadcrumb) && !empty($breadcrumb)): ?>
                            <?php echo renderBreadcrumb($breadcrumb); ?>
                        <?php endif; ?>
                    </div>
                    
                    <div class="d-flex align-items-center">
                        <!-- Notifications -->
                        <div class="dropdown me-3">
                            <?php $unread_count = getUnreadNotificationCount(); ?>
                            <?php $recent_notifications = getRecentAdminNotifications(null, 5); ?>
                            <button class="btn btn-outline-secondary btn-sm dropdown-toggle position-relative" 
                                    type="button" 
                                    data-bs-toggle="dropdown">
                                <i class="bi bi-bell"></i>
                                <?php if ($unread_count > 0): ?>
                                    <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" 
                                          style="font-size: 0.6rem;">
                                        <?php echo $unread_count > 99 ? '99+' : $unread_count; ?>
                                    </span>
                                <?php endif; ?>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end" style="min-width: 320px; max-width: 92vw;">
                                <li><h6 class="dropdown-header">Notifications</h6></li>
                                <?php if (empty($recent_notifications)): ?>
                                    <li><span class="dropdown-item-text text-muted"><small>No notifications</small></span></li>
                                <?php else: ?>
                                    <?php foreach ($recent_notifications as $rn): ?>
                                        <?php
                                        $rn_icon = match($rn['type']) {
                                            'info' => 'bi-info-circle text-info',
                                            'success' => 'bi-check-circle text-success',
                                            'warning' => 'bi-exclamation-triangle text-warning',
                                            'error' => 'bi-x-circle text-danger',
                                            'system' => 'bi-gear text-secondary',
                                            default => 'bi-bell text-primary'
                                        };
                                        $rn_url = !empty($rn['action_url']) ? $rn['action_url'] : '/notifications/';
                                        ?>
                                        <li>
                                            <a class="dropdown-item <?php echo !$rn['is_read'] ? 'fw-semibold' : ''; ?>" href="<?php echo htmlspecialchars($rn_url); ?>" style="white-space: normal;">
                                                <div class="d-flex align-items-start">
                                                    <i class="<?php echo $rn_icon; ?> me-2 mt-1"></i>
                                                    <div class="flex-grow-1">
                                                        <div class="d-flex justify-content-between align-items-center">
                                                            <span><?php echo htmlspecialchars($rn['title']); ?></span>
                                                            <?php if (!$rn['is_read']): ?><span class="badge bg-primary ms-2">New</span><?php endif; ?>
                                                        </div>
                                                        <small class="text-muted d-block"><?php echo htmlspecialchars(mb_strimwidth($rn['message'], 0, 80, '...')); ?></small>
                                                        <small class="text-muted"><?php echo formatAdminDate($rn['created_at'], 'M j, g:i A'); ?></small>
                                                    </div>
                                                </div>
                                            </a>
                                        </li>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                                <li><hr class="dropdown-divider"></li>
                                <li><a class="dropdown-item text-center" href="/notifications/">View All</a></li>
                            </ul>
                        </div>
                        
                        <!-- User Dropdown -->
                        <div class="dropdown user-dropdown">
                            <?php $admin = getCurrentAdmin(); ?>
                            <button class="btn btn-outline-primary btn-sm dropdown-toggle" 
                                    type="button" 
                                    data-bs-toggle="dropdown">
                                <i class="bi bi-person-circle me-1"></i>
                                <?php echo htmlspecialchars($admin['first_name'] . ' ' . $admin['last_name']); ?>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end">
                                <li><h6 class="dropdown-header">
                                    <?php echo htmlspecialchars($admin['username']); ?><br>
                                    <small class="text-muted"><?php echo ucfirst($admin['role']); ?></small>
                                </h6></li>
                                <li><hr class="dropdown-divider"></li>
                                <li><a class="dropdown-item" href="/profile.php">
                                    <i class="bi bi-person me-2"></i>Profile
                                </a></li>
                                <li><a class="dropdown-item" href="/settings/">
                                    <i class="bi bi-gear me-2"></i>Settings
                                </a></li>
                                <li><a class="dropdown-item" href="https://dmarcconsole.com/docs/" target="_blank" rel="noopener">
                                    <i class="bi bi-question-circle me-2"></i>Documentation
                                </a></li>
                                <li><a class="dropdown-item" href="https://dmarcconsole.com/client/support.php" target="_blank" rel="noopener">
                                    <i class="bi bi-life-preserver me-2"></i>Support
                                </a></li>
                                <li><hr class="dropdown-divider"></li>
                                <li><a class="dropdown-item text-danger" href="/logout.php">
                                    <i class="bi bi-box-arrow-right me-2"></i>Logout
                                </a></li>
                            </ul>
                        </div>
                    </div>
                </div>
            </header>
            
            <!-- Main Content Area -->
            <main class="admin-main">
                <?php echo renderAdminAlert(); ?>
                
                <?php if (isset($page_header)): ?>
                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <div>
                            <h1 class="h3 mb-0"><?php echo htmlspecialchars($page_header); ?></h1>
                            <?php if (isset($page_description)): ?>
                                <p class="text-muted mt-1 mb-0"><?php echo htmlspecialchars($page_description); ?></p>
                            <?php endif; ?>
                        </div>
                        
                        <?php if (isset($page_actions)): ?>
                            <div class="d-flex gap-2">
                                <?php echo $page_actions; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
