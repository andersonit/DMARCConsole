# AI Coding Instructions for DMARCConsole DMARC Reporting Service

## Architecture Overview

DMARCConsole is a **dual-architecture** DMARC reporting platform with clear separation between customer-facing and administrative interfaces:

### Core Components
- **Customer Portal** (`/public/`) - Customer registration, domain management, report viewing
- **Admin Panel** (`/admin/`) - Full administrative control with role-based permissions
- **Backend Scripts** (`/backend/`) - CLI automation for report fetching, cleanup, and summary generation
- **Database** - Complex relational schema with 15+ tables handling customers, domains, reports, and billing

### Key Architectural Patterns

**Dual Configuration System:**
- Public uses `public/inc/config.php` with constants (`DB_HOST`, `DB_NAME`)
- Admin uses `admin/inc/bootstrap.php` which imports public config + PDO connections
- Backend uses `config/conf.php` with array-based configuration

**Database Connection Strategy:**
- Public/Admin: mysqli (`$conn`) + PDO (`$pdo`) for new features
- Backend: mysqli only (`$this->db` in classes)
- Always use prepared statements, UTF8MB4 charset

## Critical Development Workflows

### Database Schema Management
- **Migration files:** Use the numbered files in `db/migrations/` as templates
- **Smart migrations:** Always check column existence before ALTER TABLE
- **Core tables:** `dmarc_customers`, `dmarc_domains`, `dmarc_reports`, `dmarc_rptrecords`
- **Admin tables:** All prefixed with `admin_*`, linked via foreign keys

### DMARC Data Flow
1. **Ingestion:** `backend/fetch_reports.php` parses XML from IMAP → `dmarc_reports` + `dmarc_rptrecords`
2. **Processing:** Domain filtering (only process existing customer domains)
3. **Reporting:** `backend/summary_report.php` aggregates data → email summaries
4. **Cleanup:** `backend/cleanup_reports.php` removes old data per package retention

### Authentication Patterns
```php
// Customer auth (public)
require_once 'inc/bootstrap.php';
requireLogin(); // Redirect to login.php if not authenticated

// Admin auth 
require_once '../inc/bootstrap.php';
requireAdminAuth(); // Different session prefix, IP binding
```

## Project-Specific Conventions

### File Organization
- **Route pattern:** `/admin/section/action.php` (e.g., `/admin/customers/view.php?id=123`)
- **Includes:** `inc/bootstrap.php` (setup), `inc/header.php` (UI), `inc/footer.php`
- **Assets:** Bootstrap 5, FontAwesome, custom CSS in `assets/`

### Database Patterns
```php
// Always check domain ownership for security
$stmt = $conn->prepare("SELECT d.* FROM dmarc_domains d WHERE d.id = ? AND d.cust_id = ?");
$stmt->bind_param("ii", $domain_id, $_SESSION['cust_id']);

// DMARC report queries use specific field mappings
CASE rr.disposition 
    WHEN 0 THEN 'none'
    WHEN 1 THEN 'quarantine' 
    WHEN 2 THEN 'reject'
END as disposition
```

### Error Handling & Logging
- **Customer errors:** Set session flash messages, redirect with feedback
- **Admin errors:** Use `setAdminAlert()` function for consistent messaging  
- **Backend logging:** Class-based with `$this->log()` and `$this->logError()`

### Security Patterns
- **CSRF:** All forms require `csrf_token` validation
- **SQL Injection:** Prepared statements mandatory, never string concatenation
- **Authorization:** Customer data isolated by `cust_id`, admin permissions checked per action

## Integration Points

### Stripe Billing
- Webhooks at `/public/stripe_webhook.php` handle subscription changes
- Customer portal at `/public/stripe-portal.php` for subscription management
- Admin tracking in `admin_stripe_log` table for audit trail

### Email Processing
- **IMAP:** `backend/fetch_reports.php` connects to configured mailboxes
- **Parsing:** ZIP/GZIP → XML → database records with domain validation
- **Templates:** HTML email templates in `backend/summary_report.php` with GeoIP data

### DNS Integration  
- **Validation:** Built-in DNS checker at `/public/dns-checker.php`
- **Status tracking:** `dmarc_dns_status` table caches SPF/DKIM/DMARC results
- **Customer guidance:** Integrated help system with DNS configuration

## Essential Commands

### Backend Processing
```bash
# Process DMARC reports (run via cron)
php backend/fetch_reports.php

# Generate customer summaries  
php backend/summary_report.php --all
php backend/summary_report.php --customer=123

# Database cleanup per retention policies
php backend/cleanup_reports.php --reports-only
```

### Database Operations
```bash
# Apply admin panel migration
mysql -u user -p database < db/migrations/001_api_tokens.sql

# Create test admin user
php create_test_admin.php
```

### Development Setup
- **Dependencies:** `composer install` for PHPMailer, Stripe SDK
- **Config:** Copy `config/conf.sample.php` → `config/conf.php`
- **Database:** Import schema from `db/` directory, run migrations

## Domain-Specific Logic

### DMARC Report Structure
- **Aggregate reports:** XML format with policy evaluation results
- **Authentication data:** SPF/DKIM results stored as `domain:result:selector` strings
- **IP geolocation:** Resolved using MaxMind GeoLite2 databases
- **Disposition mapping:** 0=none, 1=quarantine, 2=reject (database integers)

### Customer Relationship Model
```
Customer (dmarc_customers) 
  → Domains (dmarc_domains)
    → Reports (dmarc_reports) 
      → Records (dmarc_rptrecords)
  → Recipients (dmarc_users)
    → Domain associations (dmarc_userdomains)
```

### Package-Based Features
- **Retention:** Days to keep reports based on subscription tier
- **Limits:** Max domains/recipients per customer package
- **Admin-only:** Special packages visible only in admin panel

This codebase prioritizes **data security**, **scalable processing**, and **multi-tenant isolation**. When making changes, always validate customer data ownership and test with the provided backend scripts.

## PLEASE LISTEN TO MY PREFERENCES:
This is on my development server, so many changes I need to test myself.
Do NOT go craze making test PHP files to test your changes.  
Check the syntax and logic, but do not create new test files.
The development server does connect to a development database, so you can test your changes there using MYSQL commands using the credentials from /public/inc/config.php.


