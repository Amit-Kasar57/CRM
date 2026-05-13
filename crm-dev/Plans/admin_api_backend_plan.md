# Admin API Backend Plan — EarWax CRM

**Date:** 2026-05-10  
**Goal:** Build `backend/admin_api.php` — a session-authenticated REST API that gives the admin UI (and eventually mobile admin) access to all CRM operations through clean JSON endpoints.

**Constraint:** Zero changes to `frontend/` files, zero changes to `backend/services/`, zero changes to `backend/mobile_api.php` or its controllers. Current UI must keep working identically throughout.

---

## Why This Plan Exists

The previous `frontend_api_first_plan.md` raised an unresolved question:

> The mobile API already covers lead_create, appointment_create, user management, etc.  
> Should the admin UI reuse those endpoints, or get its own?

This plan resolves that question definitively and adds the necessary backend tasks.

---

## Architecture Decision

### Option chosen: Separate `admin_api.php` with session auth

| Option | Verdict | Reason |
|--------|---------|--------|
| Admin UI calls mobile API (JWT in browser) | ❌ Rejected | JWT in localStorage = XSS risk; mixing auth systems in the browser is fragile |
| Extend `mobile_api.php` to accept both JWT and session | ❌ Rejected | Mixes two auth paradigms in one file; risk of breaking the mobile app |
| **Separate `admin_api.php` with session auth** | ✅ Chosen | Clean separation; no risk to mobile API; session stays session |

### The two APIs are independent — both correct

```
Mobile App (React Native)
  → backend/mobile_api.php      JWT auth    → controllers/*.php   (inline SQL)
                                                                    ↓
                                                                   MySQL

Admin Browser UI (frontend/)
  → backend/admin_api.php       Session auth → controllers/admin/*.php (inline SQL)
                                                                    ↓
                                                                   MySQL
```

They share the **database** and **config.php** and **includes/** (email_trigger, sms_trigger, push_notify).  
They do **not** share controller code.

### Why the service files cannot be reused directly

The 16 `backend/services/*.php` files were written for the current frontend. They:
- Read directly from `$_POST` and `$_GET`
- Call `header('Location: ...')` redirects
- Call `setFlash()` to store messages in session

None of that works in a JSON API context. **They are untouched.** The admin controllers write clean inline logic (exactly like the mobile controllers do), reading from the JSON request body and returning `respond()` calls.

When each frontend page is later migrated to call the admin API, the service file it currently uses simply becomes unreferenced and can be removed at that point. There is no forced refactor.

---

## What Already Exists vs What Needs Building

### Mobile API coverage (already built, JWT-only)

These actions exist in `mobile_api.php` but use JWT. The admin UI **cannot** call them with session auth. The admin API must have equivalent endpoints.

| Domain | Mobile action | Admin equivalent needed |
|--------|--------------|------------------------|
| Leads | `leads`, `lead`, `lead_create`, `lead_update`, `lead_update_status`, `lead_add_note`, `lead_archive` | All needed — admin has extra fields (woo_order_id, source, duplication detection, form leads) |
| Appointments | `appointments`, `appointment`, `appointment_create`, `appointment_update`, `appointment_update_status`, `appointment_archive` | All needed — admin adds delete, attendance update, full filter set |
| Courses | `courses` (read) | Admin needs full CRUD (create, update, delete, toggle) |
| Users | `user_list`, `user_create`, `user_update`, `user_deactivate` | Same — reuse logic, new controller |
| Auth | `change_password`, `update_profile`, `me` | Same — session version |
| Stats | `dashboard`, `stats` (6-month revenue) | Admin needs full reports: location revenue, source stats, qualification breakdown, monthly trends |
| Invoice | `invoice_pdf` | Admin needs same, session-gated |
| Search | `search` | Admin version with broader filters |

### Net-new — not in mobile API at all

| Domain | What needs building |
|--------|-------------------|
| Email queue | List queue, preview email body, cancel pending, clear sent/failed |
| SMS queue | List queue, cancel pending, clear sent/failed |
| Email templates | List, detail, create/update (with conditions), delete, toggle, import JSON |
| SMS templates | List, detail, create/update (with conditions), delete, toggle |
| Shipping | List, update status, update address, archive, delete |
| Reports (full) | Location revenue, source breakdown, qualification stats, month-by-month detailed |
| Export | CSV download (leads, appointments, form leads) |
| Print labels | PDF label generation |
| Email config | Read SMTP settings, save SMTP settings, send test email |
| SMS config | Read Brevo settings, save settings, send test SMS |
| System settings | Read/save general settings, API key management |
| WooCommerce | List products, trigger sync |
| Form leads | List Elementor form submissions, archive, delete |

---

## File Structure (After This Plan)

```
backend/
  config.php                         ← unchanged
  mobile_api.php                     ← unchanged
  admin_api.php                      ← NEW — thin session-auth router
  includes/
    api_helpers.php                  ← unchanged (jwt, respond, body, s, iget, sget)
    admin_helpers.php                ← NEW — session auth helpers for admin API
  controllers/
    AuthController.php               ← unchanged (mobile)
    LeadController.php               ← unchanged (mobile)
    AppointmentController.php        ← unchanged (mobile)
    CourseController.php             ← unchanged (mobile)
    UserController.php               ← unchanged (mobile)
    StatsController.php              ← unchanged (mobile)
    NotificationController.php       ← unchanged (mobile)
    InvoiceController.php            ← unchanged (mobile)
  controllers/admin/
    AdminLeadController.php          ← NEW
    AdminAppointmentController.php   ← NEW
    AdminCourseController.php        ← NEW
    AdminUserController.php          ← NEW
    AdminStatsController.php         ← NEW
    AdminEmailSmsController.php      ← NEW (queue + templates)
    AdminShippingController.php      ← NEW
    AdminSettingsController.php      ← NEW (email config, SMS config, system settings)
    AdminExportController.php        ← NEW (CSV export, print labels, invoice PDF)
    AdminWooController.php           ← NEW
  services/                          ← ALL UNCHANGED — still used by frontend pages
    LeadService.php
    AppointmentService.php
    ... (all 16 service files)
```

---

## Phase 1 — `admin_api.php` Router + Auth Helpers

**New file: `backend/admin_api.php`**

Structure mirrors `mobile_api.php` exactly, but uses session auth instead of JWT.

```php
define('CRM_API', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/admin_helpers.php';

header('Content-Type: application/json; charset=utf-8');
// No CORS — admin API is same-origin only (browser admin UI on same domain)

// Session check — every request (except none — admin API has no public endpoints)
$adminUser = admin_session_user(); // returns user array or respond(false, ..., 401)

// Route map
$routes = [ ... ]; // see full route list in Phase 2

$action = $_GET['action'] ?? '';
if (!array_key_exists($action, $routes)) {
    respond(false, $action ? "Unknown action: {$action}" : 'No action specified.', [], 404, 'ERR_NOT_FOUND');
}

try {
    require_once __DIR__ . '/controllers/admin/' . $routes[$action] . '.php';
    $handler = 'admin_' . $action;
    $handler($adminUser);   // user is passed in — no global state
} catch (PDOException $e) {
    error_log('[AdminAPI] DB: ' . $e->getMessage());
    respond(false, 'Database error.', [], 500, 'ERR_DB');
} catch (Throwable $e) {
    error_log('[AdminAPI] Error: ' . $e->getMessage());
    respond(false, 'Server error.', [], 500, 'ERR_SERVER');
}
```

**New file: `backend/includes/admin_helpers.php`**

```php
function admin_session_user(): array {
    if (!isset($_SESSION['user_id'])) {
        respond(false, 'Session expired. Please log in.', [], 401, 'ERR_AUTH');
    }
    $db   = getDB();
    $stmt = $db->prepare("SELECT id, username, full_name, email, role, is_active FROM crm_users WHERE id = ? AND is_active = 1");
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch();
    if (!$user) respond(false, 'Session invalid.', [], 401, 'ERR_AUTH');
    return $user;
}

function admin_require_role(array $user, string $role = 'admin'): void {
    if (($user['role'] ?? '') !== $role) {
        respond(false, 'Admin role required.', [], 403, 'ERR_FORBIDDEN');
    }
}
```

Note: `respond()` is already defined in `api_helpers.php` which is required by `admin_helpers.php`.

**Differences from mobile API:**
- No JWT, no token_version check — session ID is the credential
- No CORS headers — admin UI is same-origin
- No rate limiting block per IP — admin users are trusted
- No API versioning param — admin API is internal, no public contract to version
- Handler functions receive `$user` as a parameter — no global JWT claims

---

## Phase 2 — Admin Controllers (Read Endpoints)

All read endpoints return `{ success: true, data: { ... } }`. No redirects, no flash messages.

### AdminLeadController.php

| Function | HTTP | Action key | Description |
|----------|------|-----------|-------------|
| `admin_leads` | GET | `leads` | Paginated list. Params: status, search, page, sort, dir, archived, dupes, woo_status |
| `admin_lead` | GET | `lead` | Single lead + appointments + activity + email history + SMS history. Param: id |
| `admin_form_leads` | GET | `form_leads` | Elementor form leads list. Params: search, status, page |

Key differences from mobile `handle_leads()`:
- Includes `woo_order_id`, `woo_order_status`, `woo_product_name` columns (admin UI shows these)
- Includes duplicate detection (`dupEmails`, `dupPhones`, `dupNames` maps for badge display)
- Supports `dupes=1` filter (show only duplicates)
- Supports `archived=1` filter
- Returns 25 per page (admin table is denser)
- Sort options include `order_id`, `lead_type`, `lead_status`, `order_status` — not just `created_at`

### AdminAppointmentController.php

| Function | HTTP | Action key | Description |
|----------|------|-----------|-------------|
| `admin_appointments` | GET | `appointments` | List. Params: view (upcoming/today/past/all), location, course, status, from, to, search |
| `admin_appointment` | GET | `appointment` | Single appt + lead + activity + email history + SMS history. Param: id |
| `admin_shipping_list` | GET | `shipping` | Appointments with shipping info. Params: status, search, page |

Key differences from mobile:
- `admin_appointments` groups results by date (grouped array + flat array)
- Includes `stats` block (total, upcoming, attended, no_show, revenue)
- Includes `locations` and `courses` filter option arrays
- Supports `archived` status filter
- Returns all fields needed for the appointments table + scheduling views

### AdminCourseController.php

| Function | HTTP | Action key | Description |
|----------|------|-----------|-------------|
| `admin_courses` | GET | `courses` | All courses (active + inactive). Returns id, name, location, course_type, price, duration, max_capacity, is_active, description |

### AdminUserController.php

| Function | HTTP | Action key | Description |
|----------|------|-----------|-------------|
| `admin_users` | GET | `users` | All CRM users. Admin only. |
| `admin_me` | GET | `me` | Current session user's profile |

### AdminStatsController.php

| Function | HTTP | Action key | Description |
|----------|------|-----------|-------------|
| `admin_dashboard` | GET | `dashboard` | KPI cards + upcoming appts + recent leads + email/SMS automation stats |
| `admin_reports` | GET | `reports` | Full report data. Params: date_from, date_to |
| `admin_search` | GET | `search` | Cross-entity search. Param: q (min 2 chars) |

`admin_reports` returns (all date-range filtered):
- `summary`: total_bookings, gross_revenue, net_revenue, avg_booking_value
- `monthly`: array of {ym, label, bookings, gross, net}
- `by_location`: array of {location, bookings, revenue}
- `by_status`: array of {status, count}
- `by_source`: array of {source, count}
- `by_qualification`: array of {qualification, count}
- `by_course`: array of {course_name, bookings, revenue}

### AdminEmailSmsController.php (reads)

| Function | HTTP | Action key | Description |
|----------|------|-----------|-------------|
| `admin_email_logs` | GET | `email_logs` | Brevo history or pending queue. Params: tab (brevo/pending), bpage, email, event, date_from, date_to |
| `admin_email_preview` | GET | `email_preview` | Single email body. Param: id |
| `admin_sms_logs` | GET | `sms_logs` | SMS history. Params: status, search, page |
| `admin_email_templates` | GET | `email_templates` | All templates with condition counts |
| `admin_email_template` | GET | `email_template` | Single template + all conditions. Param: id |
| `admin_sms_templates` | GET | `sms_templates` | All SMS templates with condition counts |
| `admin_sms_template` | GET | `sms_template` | Single SMS template + conditions. Param: id |

### AdminSettingsController.php (reads)

| Function | HTTP | Action key | Description |
|----------|------|-----------|-------------|
| `admin_settings` | GET | `settings` | Current general settings |
| `admin_email_config` | GET | `email_config` | SMTP/email settings (mask password) |
| `admin_sms_config` | GET | `sms_config` | Brevo SMS settings (mask API key) |

### AdminWooController.php (reads)

| Function | HTTP | Action key | Description |
|----------|------|-----------|-------------|
| `admin_woo_products` | GET | `woo_products` | All synced WooCommerce products |

---

## Phase 3 — Admin Controllers (Mutation Endpoints)

All mutation endpoints: POST only. Read JSON body via `body()` (already in api_helpers.php). Return `respond()`.

### AdminLeadController.php (writes)

| Function | Action key | Admin only? | Body params | Notes |
|----------|-----------|-------------|-------------|-------|
| `admin_lead_create` | `lead_create` | No | first_name, last_name, email, phone, gender, address_line1, address_line2, city, county, postcode, qualification, experience, lead_date, status, device_type, notes, preferred_name | Generates submission_id. Returns `{ id }`. Fires push notify to admins. |
| `admin_lead_update` | `lead_update` | No | id + any editable field | Patch-style. Fires email/SMS check if status changed. Returns `{ lead }`. |
| `admin_lead_update_status` | `lead_update_status` | No | id, status | Updates status. Returns `{ email_check, sms_check }` so JS can show confirm dialog. |
| `admin_lead_archive` | `lead_archive` | Yes | id, archive (bool) | Cascades to appointments. Cancels pending emails. Returns `{ id, archived }`. |
| `admin_lead_delete` | `lead_delete` | Yes | id | Deletes appointments + lead. Cancels pending emails. Returns `{ deleted: true }`. |
| `admin_lead_add_note` | `lead_add_note` | No | id, note | Appends to `notes` column + writes activity log. Returns `{ note }`. |
| `admin_lead_cancel_emails` | `lead_cancel_emails` | No | queue_ids (array) | Cancels pending email queue items. Returns `{ cancelled }`. |
| `admin_lead_cancel_sms` | `lead_cancel_sms` | No | queue_ids (array) | Cancels pending SMS queue items. Returns `{ cancelled }`. |
| `admin_lead_trigger_email` | `lead_trigger_email` | No | lead_id, status | Force-fires email trigger. Returns `{ queued }`. |
| `admin_lead_trigger_sms` | `lead_trigger_sms` | No | lead_id, status | Force-fires SMS trigger. Returns `{ queued }`. |
| `admin_form_lead_archive` | `form_lead_archive` | Yes | id, archive (bool) | Same as lead_archive but redirects back to form leads context. |
| `admin_form_lead_delete` | `form_lead_delete` | Yes | id | Same as lead_delete. |

### AdminAppointmentController.php (writes)

| Function | Action key | Admin only? | Body params | Notes |
|----------|-----------|-------------|-------------|-------|
| `admin_appointment_create` | `appointment_create` | No | lead_id, course_id (or woo product prefix), appointment_date, appointment_time, duration, amount_paid, transaction_fee, payment_method, payment_ref, payment_date, status, notes | Runs status automations. Returns `{ id }`. Fires push notify. |
| `admin_appointment_update` | `appointment_update` | No | id + any editable field | Patch-style. Fires status automations if status changed. Returns `{ appointment }`. |
| `admin_appointment_update_status` | `appointment_update_status` | No | id, status | Updates status. Returns `{ email_check, sms_check }`. |
| `admin_appointment_archive` | `appointment_archive` | Yes | id, archive (bool) | Cancels pending emails. Returns `{ id, archived }`. |
| `admin_appointment_delete` | `appointment_delete` | Yes | id | Cancels pending emails, deletes appointment. Returns `{ deleted: true }`. |
| `admin_appointment_cancel_emails` | `appointment_cancel_emails` | No | queue_ids | Returns `{ cancelled }`. |
| `admin_appointment_cancel_sms` | `appointment_cancel_sms` | No | queue_ids | Returns `{ cancelled }`. |
| `admin_appointment_trigger_email` | `appointment_trigger_email` | No | appt_id, status | Returns `{ queued }`. |
| `admin_appointment_trigger_sms` | `appointment_trigger_sms` | No | appt_id, status | Returns `{ queued }`. |
| `admin_shipping_update_status` | `shipping_update_status` | No | appt_id, status | Allowed: pending, processing, shipped, delivered, returned. Sets shipping_date if shipped/delivered. Returns `{ success }`. |
| `admin_shipping_update_address` | `shipping_update_address` | No | appt_id, shipping_first_name, shipping_last_name, shipping_address_line1, shipping_address_line2, shipping_city, shipping_county, shipping_postcode, shipping_country, shipping_phone | Returns `{ success }`. |
| `admin_shipping_archive` | `shipping_archive` | Yes | appt_id, archive | Returns `{ success }`. |
| `admin_shipping_delete` | `shipping_delete` | Yes | appt_id | Returns `{ deleted: true }`. |

### AdminCourseController.php (writes)

| Function | Action key | Admin only? | Body params | Notes |
|----------|-----------|-------------|-------------|-------|
| `admin_course_create` | `course_create` | Yes | name, location, course_type, price, duration, max_capacity, description, is_active | Returns `{ id }`. |
| `admin_course_update` | `course_update` | Yes | id + any field | Patch-style. Returns `{ course }`. |
| `admin_course_delete` | `course_delete` | Yes | id | Checks for linked appointments first. Returns `{ deleted }` or `ERR_CONFLICT`. |
| `admin_course_toggle` | `course_toggle` | Yes | id | Flips `is_active`. Returns `{ id, is_active }`. |

### AdminUserController.php (writes)

| Function | Action key | Admin only? | Body params | Notes |
|----------|-----------|-------------|-------------|-------|
| `admin_user_create` | `user_create` | Yes | username, password, full_name, email, role | Same as mobile — different auth path. |
| `admin_user_update` | `user_update` | Yes | id + username/full_name/email/role | Validates uniqueness. |
| `admin_user_deactivate` | `user_deactivate` | Yes | id, active (bool) | Blocks self-deactivation. |
| `admin_change_password` | `change_password` | No | current_password, new_password | Own account only. |
| `admin_update_profile` | `update_profile` | No | full_name, email, username | Own account only. |

### AdminEmailSmsController.php (writes)

| Function | Action key | Admin only? | Body params | Notes |
|----------|-----------|-------------|-------------|-------|
| `admin_email_queue_cancel` | `email_queue_cancel` | Yes | queue_id | Deletes one pending item. Returns `{ cancelled }`. |
| `admin_email_queue_clear` | `email_queue_clear` | Yes | type (sent/failed) | Bulk clear. Returns `{ cleared }`. |
| `admin_sms_queue_cancel` | `sms_queue_cancel` | Yes | queue_id | Returns `{ cancelled }`. |
| `admin_sms_queue_clear` | `sms_queue_clear` | Yes | type | Returns `{ cleared }`. |
| `admin_email_template_save` | `email_template_save` | Yes | id? + name, subject, body_html, is_active, conditions (array) | Create or update. Returns `{ id }`. |
| `admin_email_template_delete` | `email_template_delete` | Yes | id | Returns `{ deleted }`. |
| `admin_email_template_toggle` | `email_template_toggle` | Yes | id | Flips `is_active`. Returns `{ id, is_active }`. |
| `admin_email_template_import` | `email_template_import` | Yes | json (string) | Imports template + conditions from JSON. Returns `{ imported }`. |
| `admin_sms_template_save` | `sms_template_save` | Yes | id? + name, message, is_active, conditions | Returns `{ id }`. |
| `admin_sms_template_delete` | `sms_template_delete` | Yes | id | Returns `{ deleted }`. |
| `admin_sms_template_toggle` | `sms_template_toggle` | Yes | id | Returns `{ id, is_active }`. |

### AdminSettingsController.php (writes)

| Function | Action key | Admin only? | Body params | Notes |
|----------|-----------|-------------|-------------|-------|
| `admin_settings_save` | `settings_save` | Yes | key-value pairs for settings table | Returns `{ saved }`. |
| `admin_email_config_save` | `email_config_save` | Yes | smtp_host, smtp_port, smtp_user, smtp_pass, smtp_from, smtp_from_name | Returns `{ saved }`. |
| `admin_email_test_send` | `email_test_send` | Yes | to_email | Sends test email. Returns `{ sent }` or `ERR_SERVER`. |
| `admin_sms_config_save` | `sms_config_save` | Yes | brevo_api_key, sms_from | Returns `{ saved }`. |
| `admin_sms_test_send` | `sms_test_send` | Yes | to_phone | Returns `{ sent }` or `ERR_SERVER`. |

### AdminExportController.php

| Function | Action key | Admin only? | Notes |
|----------|-----------|-------------|-------|
| `admin_export` | `export` | Yes | POST: type (leads/appointments/form_leads), filters. Overrides Content-Type to `text/csv`. Streams download. |
| `admin_print_labels` | `print_labels` | No | GET: appointment_ids (comma-separated). Returns PDF. |
| `admin_invoice_pdf` | `invoice_pdf` | No | GET: id. Same logic as mobile InvoiceController. Returns PDF. |

### AdminWooController.php

| Function | Action key | Admin only? | Notes |
|----------|-----------|-------------|-------|
| `admin_woo_sync` | `woo_sync` | Yes | Triggers WooCommerce product sync. Returns `{ synced, products }`. |

---

## Full Route Map for `admin_api.php`

```php
$routes = [
    // Leads
    'leads'                     => 'AdminLeadController',
    'lead'                      => 'AdminLeadController',
    'lead_create'               => 'AdminLeadController',
    'lead_update'               => 'AdminLeadController',
    'lead_update_status'        => 'AdminLeadController',
    'lead_archive'              => 'AdminLeadController',
    'lead_delete'               => 'AdminLeadController',
    'lead_add_note'             => 'AdminLeadController',
    'lead_cancel_emails'        => 'AdminLeadController',
    'lead_cancel_sms'           => 'AdminLeadController',
    'lead_trigger_email'        => 'AdminLeadController',
    'lead_trigger_sms'          => 'AdminLeadController',
    'form_leads'                => 'AdminLeadController',
    'form_lead_archive'         => 'AdminLeadController',
    'form_lead_delete'          => 'AdminLeadController',
    // Appointments
    'appointments'              => 'AdminAppointmentController',
    'appointment'               => 'AdminAppointmentController',
    'appointment_create'        => 'AdminAppointmentController',
    'appointment_update'        => 'AdminAppointmentController',
    'appointment_update_status' => 'AdminAppointmentController',
    'appointment_archive'       => 'AdminAppointmentController',
    'appointment_delete'        => 'AdminAppointmentController',
    'appointment_cancel_emails' => 'AdminAppointmentController',
    'appointment_cancel_sms'    => 'AdminAppointmentController',
    'appointment_trigger_email' => 'AdminAppointmentController',
    'appointment_trigger_sms'   => 'AdminAppointmentController',
    // Shipping
    'shipping'                  => 'AdminAppointmentController',
    'shipping_update_status'    => 'AdminAppointmentController',
    'shipping_update_address'   => 'AdminAppointmentController',
    'shipping_archive'          => 'AdminAppointmentController',
    'shipping_delete'           => 'AdminAppointmentController',
    // Courses
    'courses'                   => 'AdminCourseController',
    'course_create'             => 'AdminCourseController',
    'course_update'             => 'AdminCourseController',
    'course_delete'             => 'AdminCourseController',
    'course_toggle'             => 'AdminCourseController',
    // Users
    'users'                     => 'AdminUserController',
    'me'                        => 'AdminUserController',
    'user_create'               => 'AdminUserController',
    'user_update'               => 'AdminUserController',
    'user_deactivate'           => 'AdminUserController',
    'change_password'           => 'AdminUserController',
    'update_profile'            => 'AdminUserController',
    // Stats & Reports
    'dashboard'                 => 'AdminStatsController',
    'reports'                   => 'AdminStatsController',
    'search'                    => 'AdminStatsController',
    // Email & SMS
    'email_logs'                => 'AdminEmailSmsController',
    'email_preview'             => 'AdminEmailSmsController',
    'email_queue_cancel'        => 'AdminEmailSmsController',
    'email_queue_clear'         => 'AdminEmailSmsController',
    'sms_logs'                  => 'AdminEmailSmsController',
    'sms_queue_cancel'          => 'AdminEmailSmsController',
    'sms_queue_clear'           => 'AdminEmailSmsController',
    'email_templates'           => 'AdminEmailSmsController',
    'email_template'            => 'AdminEmailSmsController',
    'email_template_save'       => 'AdminEmailSmsController',
    'email_template_delete'     => 'AdminEmailSmsController',
    'email_template_toggle'     => 'AdminEmailSmsController',
    'email_template_import'     => 'AdminEmailSmsController',
    'sms_templates'             => 'AdminEmailSmsController',
    'sms_template'              => 'AdminEmailSmsController',
    'sms_template_save'         => 'AdminEmailSmsController',
    'sms_template_delete'       => 'AdminEmailSmsController',
    'sms_template_toggle'       => 'AdminEmailSmsController',
    // Settings & Config
    'settings'                  => 'AdminSettingsController',
    'settings_save'             => 'AdminSettingsController',
    'email_config'              => 'AdminSettingsController',
    'email_config_save'         => 'AdminSettingsController',
    'email_test_send'           => 'AdminSettingsController',
    'sms_config'                => 'AdminSettingsController',
    'sms_config_save'           => 'AdminSettingsController',
    'sms_test_send'             => 'AdminSettingsController',
    // Export & Print
    'export'                    => 'AdminExportController',
    'print_labels'              => 'AdminExportController',
    'invoice_pdf'               => 'AdminExportController',
    // WooCommerce
    'woo_products'              => 'AdminWooController',
    'woo_sync'                  => 'AdminWooController',
];
```

---

## Phase 4 — Testing (Before Touching Any Frontend)

Every endpoint must be verified before the frontend migration starts.

### Testing checklist per controller

For each admin controller, test with browser devtools or a REST client (Postman/Insomnia):

1. Unauthenticated request → `401 ERR_AUTH`
2. Non-admin request on admin-only endpoint → `403 ERR_FORBIDDEN`
3. GET read endpoint → correct data shape
4. POST mutation → data changes in DB, activity log written
5. Email/SMS triggers fire when status changes
6. PDF/CSV endpoints stream the file with correct Content-Type

### Existing frontend pages must still work

After each phase of backend work:
- Open each admin UI page in the browser
- Verify it loads correctly (it still uses the service files)
- Verify form submissions work (they still POST to themselves)
- Verify no PHP errors

The frontend pages are untouched throughout this entire plan. They keep using service files until the separate frontend migration plan is executed.

---

## What Happens to the Service Files

| Phase | Service files status |
|-------|---------------------|
| During this plan (Phases 1–4) | Untouched. Still used by all frontend pages. |
| During frontend migration | One by one, as each frontend page migrates to call admin API, the corresponding service function becomes unreferenced. |
| After all pages migrated | Service files can be deleted. |

**No service files are modified in this plan.**

---

## Implementation Order (Within This Plan)

```
Phase 1  →  admin_api.php + admin_helpers.php               ✅ DONE (2026-05-10)
Phase 2a →  AdminLeadController (reads)                     ✅ DONE (2026-05-10)
Phase 2b →  AdminAppointmentController (reads)              ✅ DONE (2026-05-10)
Phase 2c →  AdminStatsController + AdminCourseController    ✅ DONE (2026-05-10)
Phase 2d →  AdminEmailSmsController (reads)                 ✅ DONE (2026-05-10)
Phase 2e →  AdminUserController + AdminSettingsController   ✅ DONE (2026-05-10)
Phase 2f →  AdminWooController                              ✅ DONE (2026-05-10)
Phase 3a →  AdminLeadController (writes)                    ✅ DONE (2026-05-10)
Phase 3b →  AdminAppointmentController (writes + shipping)  ✅ DONE (2026-05-10)
Phase 3c →  AdminCourseController (writes)                  ✅ DONE (2026-05-10)
Phase 3d →  AdminUserController (writes)                    ✅ DONE (2026-05-10)
Phase 3e →  AdminEmailSmsController (writes)                ✅ DONE (2026-05-10)
Phase 3f →  AdminSettingsController (writes)                ✅ DONE (2026-05-10)
Phase 3g →  AdminExportController + AdminWooController      ✅ DONE (2026-05-10)
Phase 4  →  Testing all endpoints                           ⏳ NEXT

→ All admin API endpoints built
→ All frontend pages still working (untouched)
→ Ready for Phase 4 testing, then frontend migration (separate plan)
```

---

## Golden Rules for This Plan

1. **Never modify `frontend/`** during this plan — not a single file.
2. **Never modify `backend/services/`** — they stay as-is for the frontend.
3. **Never modify `backend/mobile_api.php` or its controllers** — mobile app must keep working.
4. **Test the existing frontend after every phase** — confirm no regressions.
5. **Admin controllers write clean inline logic** — they do not call service file functions (those are HTTP-context dependent).
6. **Admin controllers do call shared includes** — `email_trigger.php`, `sms_trigger.php`, `push_notify.php` are safe to require.
7. **Every mutation writes to `activity_log`** — same pattern as mobile controllers.
8. **PDF/CSV endpoints override `Content-Type`** before any output — same pattern as `InvoiceController.php`.
