# Frontend → API-First Migration Plan — EarWax CRM

**Date:** 2026-05-10  
**Goal:** Make the admin `frontend/` zero-logic — pure HTML/JS rendering only.  
Every read and every write goes through an HTTP API endpoint.  
No PHP business logic, SQL, or `require_once` of service files in any frontend page.

---

## Current State

```
frontend/page.php
  → require_once backend/services/SomeService.php   ← PROBLEM
  → handleAction()                                   ← PROBLEM (SQL, redirects, email triggers)
  → getData()                                        ← PROBLEM (SQL queries)
  → echo HTML                                        ← OK
```

## Target State

```
frontend/page.php
  → echo HTML shell only (no PHP logic, no DB, no service includes)
  → JS fetch('/backend/admin_api.php?action=...')    ← all data fetching
  → JS fetch('/backend/admin_api.php?action=...')    ← all mutations
```

---

## Architecture Decision

### Why a separate `admin_api.php` (not reuse `mobile_api.php`)

| Concern | Mobile API | Admin API |
|---------|-----------|-----------|
| Auth | JWT Bearer token | PHP session (`requireLogin()`) |
| Audience | React Native app | Admin browser UI |
| Response format | Always JSON | JSON for AJAX, redirects for legacy forms |
| Breaking risk | Must stay stable | Can evolve freely |

The mobile API stays **untouched**. A new `backend/admin_api.php` is created — thin router, session-based auth, same service files as shared business logic.

### Shared service layer (already exists, stays as-is)

```
backend/services/
  LeadService.php          ← all lead SQL + business rules
  AppointmentService.php   ← all appointment SQL + rules
  ReportService.php        ← report aggregations
  ShippingService.php      ← shipping mutations
  EmailSmsService.php      ← queue management
  ExportService.php        ← CSV/PDF export
  DashboardService.php     ← dashboard KPIs
  SettingsService.php      ← settings persistence
  CourseService.php        ← course CRUD
  NoteService.php          ← note management
  UserService.php          ← user management
  WooProductsService.php   ← WooCommerce sync
  PrintLabelService.php    ← label generation
  InvoiceService.php       ← invoice PDF
  AuthService.php          ← login/logout
  mailer.php               ← email sending
```

Both the admin API and the mobile API controllers call these same service functions.  
**Never duplicate logic. Always call the service.**

---

## Golden Rules for This Migration

1. **Never import a service file into a frontend PHP page.** All service calls go through API endpoints.
2. **Never write SQL in a frontend file.** SQL lives only in service files.
3. **Never put a `header('Location: ...')` redirect inside a service.** Services return data; controllers redirect.
4. **Frontend PHP pages may only:** output HTML, read `$_SESSION` for flash messages, include layout partials.
5. **All state changes** (create, update, archive, delete) must go through a POST to `admin_api.php`.
6. **All data reads** (list, detail, stats) must go through a GET to `admin_api.php`.
7. **Session auth stays** for the admin UI — do not introduce JWT into `frontend/`.

---

## File Structure (Target)

```
backend/
  config.php                        ← unchanged
  mobile_api.php                    ← unchanged (JWT, React Native)
  admin_api.php                     ← NEW thin router (session auth)
  services/                         ← unchanged — shared business logic
    LeadService.php
    AppointmentService.php
    ... (all 16 service files)
  controllers/                      ← existing mobile API controllers (unchanged)
    AuthController.php
    LeadController.php
    ...
  controllers/admin/                ← NEW admin API controllers (session auth)
    AdminLeadController.php
    AdminAppointmentController.php
    AdminCourseController.php
    AdminUserController.php
    AdminStatsController.php
    AdminEmailSmsController.php
    AdminShippingController.php
    AdminSettingsController.php
    AdminExportController.php
    AdminWooController.php

frontend/
  leads.php                         ← HTML shell only; JS fetches admin_api.php
  lead_view.php                     ← HTML shell only
  lead_add.php                      ← HTML form only; submits via JS
  lead_edit.php                     ← HTML form only; submits via JS
  appointments.php                  ← HTML shell only
  appointment_add.php               ← HTML form only
  appointment_view.php              ← HTML shell only
  reports.php                       ← HTML shell only
  shipping.php                      ← HTML shell only
  email_logs.php                    ← HTML shell only
  sms_logs.php                      ← HTML shell only
  email_templates.php               ← HTML shell only
  sms_templates.php                 ← HTML shell only
  courses.php                       ← HTML shell only
  settings.php                      ← HTML shell only
  email_config.php                  ← HTML shell only
  sms_settings.php                  ← HTML shell only
  export.php                        ← HTML shell only
  index.php (dashboard)             ← HTML shell only
  login.php                         ← stays — session POST is fine (not business logic)
  logout.php                        ← stays — session destroy is fine
```

---

## Phase 1 — Create `admin_api.php` Foundation

**File:** `backend/admin_api.php`

### What it does
- Defines `CRM_ADMIN_API` constant (suppresses HTML content-type from config.php)
- `require_once config.php` and `require_once includes/api_helpers.php`
- Sets `Content-Type: application/json`
- Auth check: every protected request must pass `requireLogin()` — if not logged in, `respond(false, 'Unauthenticated', [], 401, 'ERR_AUTH')`
- Route map: `$action → 'AdminXxxController'`
- Dispatch: `require_once controllers/admin/AdminXxxController.php; handle_admin_{action}();`
- Catches `PDOException` → `ERR_DB`, `Throwable` → `ERR_SERVER`

### Route map (complete list)

```php
$routes = [
    // Leads
    'admin_leads'               => 'AdminLeadController',
    'admin_lead'                => 'AdminLeadController',
    'admin_lead_create'         => 'AdminLeadController',
    'admin_lead_update'         => 'AdminLeadController',
    'admin_lead_update_status'  => 'AdminLeadController',
    'admin_lead_archive'        => 'AdminLeadController',
    'admin_lead_delete'         => 'AdminLeadController',
    'admin_lead_add_note'       => 'AdminLeadController',
    'admin_lead_cancel_email'   => 'AdminLeadController',
    'admin_lead_cancel_sms'     => 'AdminLeadController',
    'admin_lead_trigger_email'  => 'AdminLeadController',
    'admin_lead_trigger_sms'    => 'AdminLeadController',
    // Appointments
    'admin_appointments'              => 'AdminAppointmentController',
    'admin_appointment'               => 'AdminAppointmentController',
    'admin_appointment_create'        => 'AdminAppointmentController',
    'admin_appointment_update'        => 'AdminAppointmentController',
    'admin_appointment_update_status' => 'AdminAppointmentController',
    'admin_appointment_archive'       => 'AdminAppointmentController',
    'admin_appointment_delete'        => 'AdminAppointmentController',
    'admin_appointment_cancel_email'  => 'AdminAppointmentController',
    'admin_appointment_cancel_sms'    => 'AdminAppointmentController',
    'admin_appointment_trigger_email' => 'AdminAppointmentController',
    'admin_appointment_trigger_sms'   => 'AdminAppointmentController',
    // Shipping
    'admin_shipping'                  => 'AdminShippingController',
    'admin_shipping_update_status'    => 'AdminShippingController',
    'admin_shipping_update_address'   => 'AdminShippingController',
    'admin_shipping_archive'          => 'AdminShippingController',
    'admin_shipping_delete'           => 'AdminShippingController',
    // Courses
    'admin_courses'             => 'AdminCourseController',
    'admin_course_create'       => 'AdminCourseController',
    'admin_course_update'       => 'AdminCourseController',
    'admin_course_delete'       => 'AdminCourseController',
    'admin_course_toggle'       => 'AdminCourseController',
    // Users
    'admin_users'               => 'AdminUserController',
    'admin_user_create'         => 'AdminUserController',
    'admin_user_update'         => 'AdminUserController',
    'admin_user_deactivate'     => 'AdminUserController',
    'admin_change_password'     => 'AdminUserController',
    'admin_update_profile'      => 'AdminUserController',
    // Stats & Dashboard
    'admin_dashboard'           => 'AdminStatsController',
    'admin_stats'               => 'AdminStatsController',
    'admin_reports'             => 'AdminStatsController',
    'admin_search'              => 'AdminStatsController',
    // Email / SMS queue management
    'admin_email_logs'          => 'AdminEmailSmsController',
    'admin_email_log_preview'   => 'AdminEmailSmsController',
    'admin_email_queue_cancel'  => 'AdminEmailSmsController',
    'admin_email_queue_clear'   => 'AdminEmailSmsController',
    'admin_sms_logs'            => 'AdminEmailSmsController',
    'admin_sms_queue_cancel'    => 'AdminEmailSmsController',
    'admin_sms_queue_clear'     => 'AdminEmailSmsController',
    // Email Templates
    'admin_email_templates'     => 'AdminEmailSmsController',
    'admin_email_template'      => 'AdminEmailSmsController',
    'admin_email_template_save' => 'AdminEmailSmsController',
    'admin_email_template_delete'  => 'AdminEmailSmsController',
    'admin_email_template_toggle'  => 'AdminEmailSmsController',
    'admin_email_template_import'  => 'AdminEmailSmsController',
    // SMS Templates
    'admin_sms_templates'       => 'AdminEmailSmsController',
    'admin_sms_template'        => 'AdminEmailSmsController',
    'admin_sms_template_save'   => 'AdminEmailSmsController',
    'admin_sms_template_delete' => 'AdminEmailSmsController',
    'admin_sms_template_toggle' => 'AdminEmailSmsController',
    // Settings & Config
    'admin_settings'            => 'AdminSettingsController',
    'admin_settings_save'       => 'AdminSettingsController',
    'admin_email_config'        => 'AdminSettingsController',
    'admin_email_config_save'   => 'AdminSettingsController',
    'admin_email_test_send'     => 'AdminSettingsController',
    'admin_sms_config'          => 'AdminSettingsController',
    'admin_sms_config_save'     => 'AdminSettingsController',
    'admin_sms_test_send'       => 'AdminSettingsController',
    // Export & Print
    'admin_export'              => 'AdminExportController',
    'admin_print_labels'        => 'AdminExportController',
    // WooCommerce
    'admin_woo_products'        => 'AdminWooController',
    'admin_woo_sync'            => 'AdminWooController',
    // Form leads (Elementor)
    'admin_form_leads'          => 'AdminLeadController',
    'admin_form_lead_archive'   => 'AdminLeadController',
    'admin_form_lead_delete'    => 'AdminLeadController',
    // Invoice
    'admin_invoice_pdf'         => 'AdminExportController',
];
```

### Auth helper for admin controllers

```php
// In admin_api.php (or api_helpers.php)
function admin_session_required(): array {
    requireLogin();                    // redirects on failure in HTML context — override for API:
    $user = currentUser();
    if (!$user) {
        respond(false, 'Session expired. Please log in.', [], 401, 'ERR_AUTH');
    }
    return $user;
}

function admin_role_required(array $user): void {
    if (($user['role'] ?? '') !== 'admin') {
        respond(false, 'Admin role required.', [], 403, 'ERR_FORBIDDEN');
    }
}
```

---

## Phase 2 — Admin Controllers (Read Endpoints)

Each controller file is in `backend/controllers/admin/`. It calls the existing service functions — **it does not rewrite the SQL**.

### AdminLeadController.php

| Action | Method | Service called | Notes |
|--------|--------|----------------|-------|
| `admin_leads` | GET | `getLeadsData()` | Params: status, search, page, sort, dir, archived, dupes, woo_status |
| `admin_lead` | GET | `getLeadDetails(int $id)` | Returns lead + appointments + activity + email history + SMS history |
| `admin_form_leads` | GET | `getFormLeadsData()` | Form submission leads list |

### AdminAppointmentController.php

| Action | Method | Service called | Notes |
|--------|--------|----------------|-------|
| `admin_appointments` | GET | `getAppointmentListData()` | Params: view, location, course, status, from, to, search |
| `admin_appointment` | GET | `getAppointmentDetail(int $id)` | Returns appointment + lead + activity |
| `admin_shipping` | GET | `getShippingList()` | Shipping queue list |

### AdminStatsController.php

| Action | Method | Service called | Notes |
|--------|--------|----------------|-------|
| `admin_dashboard` | GET | `getDashboardData()` | KPI cards + upcoming + recent leads |
| `admin_stats` | GET | `getReportSummary()`, `getMonthlyRevenue()` | Params: date_from, date_to |
| `admin_reports` | GET | All `ReportService` functions | Full reports page data |
| `admin_search` | GET | Inline or new `getSearchResults()` | Params: q (min 2 chars) |

### AdminEmailSmsController.php (reads)

| Action | Method | Service called | Notes |
|--------|--------|----------------|-------|
| `admin_email_logs` | GET | `getEmailLogData()` | Params: tab, bpage, email, event, date_from, date_to |
| `admin_email_log_preview` | GET | `getEmailPreview(int $id)` | Returns body_html, subject, recipient |
| `admin_sms_logs` | GET | `getSmsLogData()` | SMS history list |
| `admin_email_templates` | GET | `getEmailTemplates()` | Template list |
| `admin_email_template` | GET | `getEmailTemplateDetail(int $id)` | Single template + conditions |
| `admin_sms_templates` | GET | `getSmsTemplates()` | SMS template list |
| `admin_sms_template` | GET | `getSmsTemplateDetail(int $id)` | Single SMS template |

### AdminCourseController.php (reads)

| Action | Method | Service called | Notes |
|--------|--------|----------------|-------|
| `admin_courses` | GET | `getCourseList()` | All courses (active + inactive) |

### AdminUserController.php (reads)

| Action | Method | Service called | Notes |
|--------|--------|----------------|-------|
| `admin_users` | GET | `getUserList()` | All users — admin only |
| `admin_settings` | GET | `getSettings()` | Current settings values |
| `admin_email_config` | GET | `getEmailConfig()` | SMTP/email settings |
| `admin_sms_config` | GET | `getSmsConfig()` | Brevo SMS settings |

### AdminWooController.php (reads)

| Action | Method | Service called | Notes |
|--------|--------|----------------|-------|
| `admin_woo_products` | GET | `getWooProducts()` | WooCommerce product list |

---

## Phase 3 — Admin Controllers (Mutation Endpoints)

### AdminLeadController.php (writes)

| Action | Method | Service called | Admin-only? | Notes |
|--------|--------|----------------|-------------|-------|
| `admin_lead_create` | POST | `handleLeadAdd()` refactored | No | Returns new lead id |
| `admin_lead_update` | POST | `handleLeadEdit()` refactored | No | Patch-style |
| `admin_lead_update_status` | POST | inline DB update + triggers | No | Fires email/SMS check |
| `admin_lead_archive` | POST | archive/unarchive logic | Yes | `archive=true/false` |
| `admin_lead_delete` | POST | delete logic | Yes | Cascades appointments |
| `admin_lead_add_note` | POST | `NoteService.addNote()` | No | Appends to `notes` column + activity log |
| `admin_lead_cancel_email` | POST | `cancelPendingEmails()` | No | Body: `{ queue_ids: [1,2,3] }` |
| `admin_lead_cancel_sms` | POST | `cancelPendingSms()` | No | Body: `{ queue_ids: [1,2,3] }` |
| `admin_lead_trigger_email` | POST | `triggerEmailsOnLeadStatusChange()` | No | Body: `{ lead_id, status }` |
| `admin_lead_trigger_sms` | POST | `triggerSmsOnLeadStatusChange()` | No | Body: `{ lead_id, status }` |
| `admin_form_lead_archive` | POST | same archive logic | Yes | |
| `admin_form_lead_delete` | POST | same delete logic | Yes | |

### AdminAppointmentController.php (writes)

| Action | Method | Service called | Admin-only? | Notes |
|--------|--------|----------------|-------------|-------|
| `admin_appointment_create` | POST | `handleAppointmentAdd()` refactored | No | Returns new appointment id |
| `admin_appointment_update` | POST | `handleScheduleUpdate()` refactored | No | Patch-style; fires triggers |
| `admin_appointment_update_status` | POST | `handleAttendanceUpdate()` refactored | No | Fires email/SMS check |
| `admin_appointment_archive` | POST | archive/unarchive logic | Yes | |
| `admin_appointment_delete` | POST | delete logic | Yes | |
| `admin_appointment_cancel_email` | POST | `cancelPendingEmails()` | No | Body: `{ queue_ids }` |
| `admin_appointment_cancel_sms` | POST | `cancelPendingSms()` | No | Body: `{ queue_ids }` |
| `admin_appointment_trigger_email` | POST | `triggerEmailsOnStatusChange()` | No | Body: `{ appt_id, status }` |
| `admin_appointment_trigger_sms` | POST | `triggerSmsOnStatusChange()` | No | Body: `{ appt_id, status }` |

### AdminShippingController.php (writes)

| Action | Method | Service called | Notes |
|--------|--------|----------------|-------|
| `admin_shipping_update_status` | POST | `handleShippingStatusUpdate()` | Returns `{ success }` |
| `admin_shipping_update_address` | POST | `handleShippingAddressUpdate()` | Returns `{ success }` |
| `admin_shipping_archive` | POST | archive logic | |
| `admin_shipping_delete` | POST | delete logic | Admin only |

### AdminCourseController.php (writes)

| Action | Method | Service called | Admin-only? | Notes |
|--------|--------|----------------|-------------|-------|
| `admin_course_create` | POST | `CourseService` | Yes | |
| `admin_course_update` | POST | `CourseService` | Yes | |
| `admin_course_delete` | POST | `CourseService` | Yes | |
| `admin_course_toggle` | POST | `CourseService` | Yes | Toggle `is_active` |

### AdminEmailSmsController.php (writes)

| Action | Method | Service called | Admin-only? | Notes |
|--------|--------|----------------|-------------|-------|
| `admin_email_queue_cancel` | POST | `cancelPendingEmails()` | Yes | Body: `{ queue_id }` |
| `admin_email_queue_clear` | POST | clear sent/failed | Yes | Body: `{ type: 'sent'/'failed' }` |
| `admin_sms_queue_cancel` | POST | `cancelPendingSms()` | Yes | Body: `{ queue_id }` |
| `admin_sms_queue_clear` | POST | clear sent/failed | Yes | |
| `admin_email_template_save` | POST | save template + conditions | Yes | Create or update |
| `admin_email_template_delete` | POST | delete template | Yes | |
| `admin_email_template_toggle` | POST | toggle active | Yes | |
| `admin_email_template_import` | POST | import JSON | Yes | |
| `admin_sms_template_save` | POST | save SMS template + conditions | Yes | |
| `admin_sms_template_delete` | POST | delete SMS template | Yes | |
| `admin_sms_template_toggle` | POST | toggle SMS active | Yes | |

### AdminSettingsController.php (writes)

| Action | Method | Service called | Admin-only? | Notes |
|--------|--------|----------------|-------------|-------|
| `admin_settings_save` | POST | `SettingsService` | Yes | |
| `admin_email_config_save` | POST | SMTP settings save | Yes | |
| `admin_email_test_send` | POST | send test email via `mailer.php` | Yes | |
| `admin_sms_config_save` | POST | Brevo SMS config save | Yes | |
| `admin_sms_test_send` | POST | send test SMS via `SmsService` | Yes | |
| `admin_change_password` | POST | `AuthService` or `UserService` | No | Own password only |
| `admin_update_profile` | POST | `UserService` | No | Own profile |
| `admin_user_create` | POST | `UserService` | Yes | |
| `admin_user_update` | POST | `UserService` | Yes | |
| `admin_user_deactivate` | POST | `UserService` | Yes | |

### AdminExportController.php (writes)

| Action | Method | Service called | Notes |
|--------|--------|----------------|-------|
| `admin_export` | POST | `handleExport()` | Returns CSV download |
| `admin_print_labels` | GET/POST | `PrintLabelService` | Returns PDF |
| `admin_invoice_pdf` | GET | `InvoiceService` / dompdf | Returns PDF |

### AdminWooController.php (writes)

| Action | Method | Notes |
|--------|--------|-------|
| `admin_woo_sync` | POST | Trigger WooCommerce product sync |

---

## Phase 4 — Frontend Page Cleanup

For each frontend page, the transformation is:

**Before:**
```php
<?php
require_once '../backend/config.php';
require_once '../backend/services/LeadService.php';
requireLogin();
handleLeadActions();             // ← mutation logic in PHP
$data = getLeadsData();          // ← DB query in PHP
?>
<html>... <?= $data['leads'] ?> ...</html>
```

**After:**
```php
<?php
require_once '../backend/config.php';
requireLogin();
$flash = getFlash();
?>
<html>
  <div id="app"><!-- JS renders everything here --></div>
  <script>
    // Fetch data from API
    fetch('/crm/backend/admin_api.php?action=admin_leads')
      .then(r => r.json()).then(data => renderLeads(data));
    // Submit mutations via fetch POST
    function archiveLead(id) {
      fetch('/crm/backend/admin_api.php?action=admin_lead_archive', {
        method: 'POST', body: JSON.stringify({ id, archive: true })
      });
    }
  </script>
</html>
```

### Page-by-page transformation table

| Frontend File | PHP to Remove | API calls to add | Complexity |
|--------------|---------------|-----------------|------------|
| `index.php` | `getDashboardData()` | GET `admin_dashboard` | Low |
| `leads.php` | `handleLeadActions()`, `getLeadsData()` | GET `admin_leads`, POST `admin_lead_archive`, POST `admin_lead_delete` | Medium |
| `lead_view.php` | `handleLeadViewActions()`, `getLeadDetails()` | GET `admin_lead`, POST `admin_lead_update_status`, POST `admin_lead_archive`, POST `admin_lead_delete`, POST `admin_lead_cancel_email`, POST `admin_lead_cancel_sms`, POST `admin_lead_trigger_email`, POST `admin_lead_trigger_sms` | High |
| `lead_add.php` | `handleLeadAdd()` | POST `admin_lead_create` | Low |
| `lead_edit.php` | `handleLeadEdit()` | GET `admin_lead` (pre-fill), POST `admin_lead_update` | Medium |
| `appointments.php` | `handleAttendanceUpdate()`, `handleAppointmentAjaxActions()`, `getAppointmentListData()` | GET `admin_appointments`, POST `admin_appointment_update_status`, POST `admin_appointment_cancel_email`, POST `admin_appointment_cancel_sms`, POST `admin_appointment_trigger_email`, POST `admin_appointment_trigger_sms` | High |
| `appointment_add.php` | `handleAppointmentAdd()` | GET `admin_leads` (search for student), GET `admin_courses`, GET `admin_woo_products`, POST `admin_appointment_create` | Medium |
| `appointment_view.php` | `handleScheduleUpdate()`, `handleAppointmentActions()`, `handleAppointmentAjaxActions()` | GET `admin_appointment`, POST `admin_appointment_update`, POST `admin_appointment_update_status`, POST `admin_appointment_archive`, POST `admin_appointment_delete`, POST `admin_appointment_cancel_email/sms`, POST `admin_appointment_trigger_email/sms` | High |
| `shipping.php` | `handleShippingStatusUpdate()`, `handleShippingAddressUpdate()`, archive/delete logic | GET `admin_shipping`, POST `admin_shipping_update_status`, POST `admin_shipping_update_address`, POST `admin_shipping_archive`, POST `admin_shipping_delete` | Medium |
| `reports.php` | All `ReportService` calls | GET `admin_reports` (date_from, date_to) | Low |
| `email_logs.php` | `handleEmailLogAjax()`, `getEmailLogData()` | GET `admin_email_logs`, GET `admin_email_log_preview`, POST `admin_email_queue_cancel`, POST `admin_email_queue_clear` | Medium |
| `sms_logs.php` | `handleSmsLogAjax()`, `getSmsLogData()` | GET `admin_sms_logs`, POST `admin_sms_queue_cancel`, POST `admin_sms_queue_clear` | Medium |
| `email_templates.php` | All template CRUD + import/export | GET `admin_email_templates`, POST `admin_email_template_delete`, POST `admin_email_template_toggle`, POST `admin_email_queue_clear`, POST `admin_email_template_import` | Medium |
| `email_template_edit.php` | `handleEmailTemplateEdit()` | GET `admin_email_template`, POST `admin_email_template_save` | Medium |
| `sms_templates.php` | All SMS template CRUD | GET `admin_sms_templates`, POST `admin_sms_template_delete`, POST `admin_sms_template_toggle`, POST `admin_sms_queue_clear` | Medium |
| `sms_template_edit.php` | `handleSmsTemplateEdit()` | GET `admin_sms_template`, POST `admin_sms_template_save` | Medium |
| `courses.php` | CRUD actions | GET `admin_courses`, POST `admin_course_create/update/delete/toggle` | Medium |
| `settings.php` | POST save logic | GET `admin_settings`, POST `admin_settings_save`, POST `admin_change_password`, POST `admin_update_profile` | Low |
| `email_config.php` | Test send + save | GET `admin_email_config`, POST `admin_email_config_save`, POST `admin_email_test_send` | Low |
| `sms_settings.php` | Test send + save | GET `admin_sms_config`, POST `admin_sms_config_save`, POST `admin_sms_test_send` | Low |
| `export.php` | `handleExport()` | POST `admin_export` (returns CSV/PDF download) | Low |
| `notes.php` | `addNote()` | POST `admin_lead_add_note` | Low |
| `form_leads.php` | Archive/delete logic, `getFormLeadsData()` | GET `admin_form_leads`, POST `admin_form_lead_archive`, POST `admin_form_lead_delete` | Medium |
| `woo_products.php` | sync | GET `admin_woo_products`, POST `admin_woo_sync` | Low |
| `print_labels.php` | `PrintLabelService` | GET/POST `admin_print_labels` | Low |
| `invoice_pdf_diag.php` | dompdf render | GET `admin_invoice_pdf` | Low |
| `login.php` | **Keep as-is** — session POST is UI, not business logic | — | None |
| `logout.php` | **Keep as-is** — session destroy | — | None |

---

## Phase 5 — Service Consolidation (Remove Duplication)

Currently, some logic exists in **both** the mobile API controllers and the admin service files.  
After Phase 4 the admin API controllers call the same service files, creating a clean unified path.

### Audit of duplication to fix

| Logic | Mobile Controller | Admin Service | Action |
|-------|------------------|---------------|--------|
| Lead archive | `LeadController.handle_lead_archive()` inline SQL | `LeadService.handleLeadActions()` | Extract to `LeadService.archiveLead(int $id, bool $archive, PDO $db)` |
| Appointment archive | `AppointmentController.handle_appointment_archive()` | `AppointmentService.handleAppointmentActions()` | Extract to `AppointmentService.archiveAppointment(int $id, bool $archive, PDO $db)` |
| Lead create | `LeadController.handle_lead_create()` inline SQL | `LeadService.handleLeadAdd()` | Extract to `LeadService.createLead(array $data, PDO $db): int` |
| Appointment create | `AppointmentController.handle_appointment_create()` | `AppointmentService.handleAppointmentAdd()` | Extract to `AppointmentService.createAppointment(array $data, PDO $db): int` |
| Status automation | `AppointmentController` | `AppointmentService.processAppointmentStatusAutomations()` | Mobile controller should call service function — not duplicate |

**Target after consolidation:**
```
mobile API controller → calls service function → DB
admin API controller  → calls same service function → DB
```

---

## Phase 6 — What Does NOT Change

These files are **out of scope** — they must remain untouched:

| File | Reason |
|------|--------|
| `frontend/login.php` | Session-based login is UI responsibility |
| `frontend/logout.php` | Session destroy is UI responsibility |
| `backend/email_process.php` | Cron queue processor — not API |
| `backend/sms_process.php` | Cron queue processor — not API |
| `backend/api/sms_webhook.php` | Brevo webhook — not frontend |
| `backend/mobile_api.php` | Mobile API — untouched |
| `backend/controllers/*.php` | Mobile controllers — untouched |
| `backend/includes/email_trigger.php` | Shared library |
| `backend/includes/sms_trigger.php` | Shared library |
| All service files | They gain callers, never lose them |

---

## Implementation Order (Recommended)

```
Phase 1: admin_api.php router + auth helper                  (1 file)
Phase 2: Read-only controllers                               (8 controller files)
          → AdminLeadController (read actions only)
          → AdminAppointmentController (read actions only)
          → AdminStatsController
          → AdminEmailSmsController (read actions only)
          → AdminCourseController (read actions only)
          → AdminUserController (read actions only)
          → AdminWooController (read actions only)
Phase 3: Mutation controllers                                (same files, add write functions)
Phase 4: Frontend cleanup — one page at a time:
          → Start with simple pages: dashboard, reports, settings
          → Then medium: leads list, appointments list, export
          → Last: lead_view, appointment_view (most complex — have inline email/SMS trigger flows)
Phase 5: Service consolidation — remove mobile controller duplication
```

---

## JS Approach for Frontend Pages

No framework required. Recommendations:

- **Vanilla `fetch` + template literals** — sufficient for simple pages (dashboard, reports, settings)
- **Alpine.js** — already a good fit for interactive pages (leads list with filters, appointment view with status updates). If not already in the project, add via CDN — no build step needed.
- **Form pages (lead_add, appointment_add):** Stay as regular HTML forms but submit via `fetch` instead of native form POST. On success redirect via `window.location`.
- **Modal/inline edit pages (lead_view, appointment_view):** Fetch all data on page load; update individual sections on mutation success.

The goal is NOT to build a SPA. Frontend pages still server-render their HTML shells with PHP (`requireLogin()`, flash messages, layout). Only the **data** comes from the API.

---

## Response Format (Admin API)

Identical to the mobile API:

```json
{ "success": true,  "message": "...", "data": { ... } }
{ "success": false, "message": "...", "data": [], "error_code": "ERR_VALIDATION" }
```

Same error codes: `ERR_AUTH`, `ERR_FORBIDDEN`, `ERR_NOT_FOUND`, `ERR_VALIDATION`, `ERR_CONFLICT`, `ERR_DB`, `ERR_SERVER`.

PDF/CSV export endpoints override `Content-Type` and stream the file directly (same pattern as `InvoiceController.php`).

---

## Success Criteria

- No `frontend/*.php` file contains `$db->prepare()`, `$db->query()`, or any SQL.
- No `frontend/*.php` file contains `require_once` of any `backend/services/*.php`.
- No `frontend/*.php` file contains business logic functions (create, update, delete, validate).
- Every data read goes through a GET to `admin_api.php`.
- Every data write goes through a POST to `admin_api.php`.
- All existing admin UI features work identically to before.
- Mobile API is completely unchanged.
- All service files remain intact and are called by both API layers.
