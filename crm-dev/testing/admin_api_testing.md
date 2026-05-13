# Admin API — Phase 4 Testing Guide

**Project:** EarWax CRM  
**File under test:** `backend/admin_api.php`  
**Date:** 2026-05-10  
**Status:** All phases 1–3 built. This document covers Phase 4 (testing every endpoint before frontend migration begins).

---

## Table of Contents

1. [Setup](#1-setup)
2. [Auth Tests (run first)](#2-auth-tests-run-first)
3. [Leads](#3-leads)
4. [Appointments](#4-appointments)
5. [Shipping](#5-shipping)
6. [Courses](#6-courses)
7. [Users & Profile](#7-users--profile)
8. [Stats & Reports](#8-stats--reports)
9. [Email Queue & Templates](#9-email-queue--templates)
10. [SMS Queue & Templates](#10-sms-queue--templates)
11. [Settings & Config](#11-settings--config)
12. [Export, Labels & Invoice PDF](#12-export-labels--invoice-pdf)
13. [WooCommerce](#13-woocommerce)
14. [Frontend Regression Check](#14-frontend-regression-check)
15. [Result Tracking](#15-result-tracking)

---

## 1. Setup

### 1.1 Tool

Use **Postman** or **Insomnia**. Browser devtools Network tab works for read-only GETs but cannot easily send POST JSON bodies.

Download Postman free: https://www.postman.com/downloads/

### 1.2 Base URL

```
http://localhost/crm-dev/backend/admin_api.php
```

Adjust the hostname/port to match your local server (XAMPP default is `localhost`, port 80).

### 1.3 Getting a session cookie (required for every request)

The admin API uses PHP sessions. You must log in through the browser first so a `PHPSESSID` cookie exists.

**Step 1** — Open the admin UI login page in Chrome:
```
http://localhost/crm-dev/frontend/login.php
```
Log in with an **admin** account.

**Step 2** — Open Chrome DevTools → Application tab → Cookies → select `http://localhost`.

**Step 3** — Copy the value of `PHPSESSID`.

**Step 4** — In Postman, for every request add a cookie header:

| Header | Value |
|--------|-------|
| `Cookie` | `PHPSESSID=<paste value here>` |

**Important:** If you close the browser or the session expires, repeat steps 1–4 and get a fresh cookie.

### 1.4 POST request format

All mutation endpoints expect a JSON body. In Postman:

- Method: `POST`
- Tab: **Body** → **raw** → select **JSON** from the dropdown
- Add the `Content-Type: application/json` header (Postman may add it automatically when you select JSON)

### 1.5 Two test user accounts needed

| Account | Role | Used for |
|---------|------|---------|
| `admin_user` | `admin` | Admin-only endpoint tests |
| `staff_user` | `staff` | Role-rejection tests (403) |

Create both in MySQL first if they don't exist:
```sql
INSERT INTO crm_users (username, password_hash, full_name, email, role, is_active)
VALUES
  ('test_admin', '$2y$10$...', 'Test Admin', 'admin@test.com', 'admin', 1),
  ('test_staff', '$2y$10$...', 'Test Staff', 'staff@test.com', 'staff', 1);
```
Or use `admin_user_create` once you've verified that endpoint works.

---

## 2. Auth Tests (run first)

These apply to every single endpoint. Run them once at the start using `?action=leads` as the representative endpoint, then spot-check again on admin-only endpoints.

### TEST A-01 — No session cookie → 401

**Request**
```
GET /backend/admin_api.php?action=leads
(send with NO Cookie header)
```

**Expected response**
```json
{
  "success": false,
  "message": "Session expired. Please log in.",
  "data": [],
  "error_code": "ERR_AUTH"
}
```
**HTTP status:** `401`

---

### TEST A-02 — Invalid/expired session → 401

**Setup:** In Postman set `Cookie: PHPSESSID=invalidvalue999`

**Request**
```
GET /backend/admin_api.php?action=leads
```

**Expected response**
```json
{
  "success": false,
  "message": "Session invalid.",
  "data": [],
  "error_code": "ERR_AUTH"
}
```
**HTTP status:** `401`

---

### TEST A-03 — Unknown action → 404

**Request (valid session)**
```
GET /backend/admin_api.php?action=does_not_exist
```

**Expected response**
```json
{
  "success": false,
  "message": "Unknown action: does_not_exist",
  "data": [],
  "error_code": "ERR_NOT_FOUND"
}
```
**HTTP status:** `404`

---

### TEST A-04 — No action param → 404

**Request (valid session)**
```
GET /backend/admin_api.php
```

**Expected response**
```json
{
  "success": false,
  "message": "No action specified.",
  "data": [],
  "error_code": "ERR_NOT_FOUND"
}
```
**HTTP status:** `404`

---

### TEST A-05 — Staff user on admin-only endpoint → 403

**Setup:** Log in as `test_staff`, get that session cookie.

**Request**
```
GET /backend/admin_api.php?action=users
Cookie: PHPSESSID=<staff session>
```

**Expected response**
```json
{
  "success": false,
  "message": "Admin role required.",
  "data": [],
  "error_code": "ERR_FORBIDDEN"
}
```
**HTTP status:** `403`

---

## 3. Leads

### TEST L-01 — List leads (basic)

**Request**
```
GET /backend/admin_api.php?action=leads
```

**Expected response shape**
```json
{
  "success": true,
  "message": "OK",
  "data": {
    "leads": [ { "id": 1, "first_name": "...", "last_name": "...", "email": "...", "phone": "...", "status": "...", "woo_order_id": null, ... } ],
    "total": 42,
    "page": 1,
    "per_page": 25,
    "total_pages": 2,
    "dup_emails": {},
    "dup_phones": {},
    "dup_names": {}
  }
}
```

**Checks:**
- `leads` array present (may be empty if no data)
- `total`, `page`, `per_page`, `total_pages` present as integers
- `dup_emails`, `dup_phones`, `dup_names` present as objects
- Each lead has `woo_order_id`, `woo_order_status`, `woo_product_name` fields (admin-only columns)

---

### TEST L-02 — List leads with filters

**Request**
```
GET /backend/admin_api.php?action=leads&status=new&search=john&page=1&sort=created_at&dir=desc
```

**Checks:**
- Returns only leads matching `status=new` AND name/email/phone contains "john"
- `page` is 1 in the response
- `sort` and `dir` accepted without errors

---

### TEST L-03 — List leads — archived filter

**Request**
```
GET /backend/admin_api.php?action=leads&archived=1
```

**Checks:** All returned leads have `archived = 1` in the DB.

---

### TEST L-04 — List leads — duplicates filter

**Request**
```
GET /backend/admin_api.php?action=leads&dupes=1
```

**Checks:** Every returned lead has a matching entry in `dup_emails`, `dup_phones`, or `dup_names`.

---

### TEST L-05 — Single lead

**Setup:** Note a valid `id` from TEST L-01 response.

**Request**
```
GET /backend/admin_api.php?action=lead&id=<valid_id>
```

**Expected response shape**
```json
{
  "success": true,
  "data": {
    "lead": { "id": 1, "first_name": "...", ... },
    "appointments": [ ... ],
    "activity": [ { "action": "...", "description": "...", "created_by": "...", "created_at": "..." } ],
    "email_history": [ ... ],
    "sms_history": [ ... ]
  }
}
```

**Checks:** All five keys present in `data`.

---

### TEST L-06 — Single lead — missing id → 400

**Request**
```
GET /backend/admin_api.php?action=lead
```

**Expected:** `400 ERR_VALIDATION` — `"id is required."`

---

### TEST L-07 — Single lead — invalid id → 404

**Request**
```
GET /backend/admin_api.php?action=lead&id=999999
```

**Expected:** `404 ERR_NOT_FOUND` — `"Lead not found."`

---

### TEST L-08 — Create lead

**Request**
```
POST /backend/admin_api.php?action=lead_create
Content-Type: application/json

{
  "first_name": "Jane",
  "last_name": "Testlead",
  "email": "jane.testlead@example.com",
  "phone": "07700900001",
  "gender": "female",
  "qualification": "level_1",
  "status": "new",
  "notes": "Created via API test"
}
```

**Expected response**
```json
{
  "success": true,
  "data": { "id": 123 }
}
```
**HTTP status:** `201`

**DB check:** Run in MySQL:
```sql
SELECT * FROM leads WHERE email = 'jane.testlead@example.com' ORDER BY id DESC LIMIT 1;
```
Confirm row exists with correct values and a `submission_id` generated.

**Note the returned `id`** — used in tests L-09 through L-14.

---

### TEST L-09 — Update lead (patch)

**Request**
```
POST /backend/admin_api.php?action=lead_update
Content-Type: application/json

{
  "id": <id from L-08>,
  "city": "London",
  "postcode": "E1 6RF"
}
```

**Expected:** `success: true`, `data.lead` contains the updated lead.

**DB check:** `city` and `postcode` changed in `leads` table.

---

### TEST L-10 — Update lead status (with email/SMS check)

**Request**
```
POST /backend/admin_api.php?action=lead_update_status
Content-Type: application/json

{
  "id": <id from L-08>,
  "status": "contacted"
}
```

**Expected response shape**
```json
{
  "success": true,
  "data": {
    "email_check": { "queued": 1 },
    "sms_check":   { "queued": 0 }
  }
}
```

**DB check:** `leads.status = 'contacted'` for that lead. If email templates are configured for `contacted` status, check `email_queue` for a new pending row.

---

### TEST L-11 — Add note to lead

**Request**
```
POST /backend/admin_api.php?action=lead_add_note
Content-Type: application/json

{
  "id": <id from L-08>,
  "note": "This is a test note added via the API."
}
```

**Expected:** `success: true`, `data.note` contains the note text.

**DB check:** `leads.notes` now contains the note text appended. An `activity_log` row exists for this lead with action `note_added`.

---

### TEST L-12 — Archive lead (admin only)

**Setup:** Log in as admin user.

**Request**
```
POST /backend/admin_api.php?action=lead_archive
Content-Type: application/json

{
  "id": <id from L-08>,
  "archive": true
}
```

**Expected:** `success: true`, `data.archived: true`.

**DB check:** `leads.archived = 1` for that lead.

**Role check:** Repeat with staff session → expect `403 ERR_FORBIDDEN`.

---

### TEST L-13 — Unarchive lead

**Request**
```
POST /backend/admin_api.php?action=lead_archive
Content-Type: application/json

{
  "id": <id from L-08>,
  "archive": false
}
```

**Expected:** `data.archived: false`. DB: `archived = 0`.

---

### TEST L-14 — Delete lead (admin only)

**Request**
```
POST /backend/admin_api.php?action=lead_delete
Content-Type: application/json

{
  "id": <id from L-08>
}
```

**Expected:** `success: true`, `data.deleted: true`.

**DB check:** Row no longer in `leads` table. Any appointments for that lead also deleted.

**Role check:** Staff session → `403 ERR_FORBIDDEN`.

---

### TEST L-15 — Form leads list

**Request**
```
GET /backend/admin_api.php?action=form_leads
```

**Expected:** Same pagination shape as `leads`. All returned leads have `lead_type = 'form'` in DB.

---

### TEST L-16 — Cancel pending emails for a lead

**Setup:** Find a `queue_id` from `email_queue` table for a pending email (`status = 'pending'`).

**Request**
```
POST /backend/admin_api.php?action=lead_cancel_emails
Content-Type: application/json

{
  "queue_ids": [<queue_id>]
}
```

**Expected:** `data.cancelled: 1`.

**DB check:** `email_queue` row now has `status = 'cancelled'` (or is deleted, depending on implementation).

---

### TEST L-17 — Force-trigger email for a lead

**Request**
```
POST /backend/admin_api.php?action=lead_trigger_email
Content-Type: application/json

{
  "lead_id": <valid lead id>,
  "status": "new"
}
```

**Expected:** `success: true`, `data.queued` count.

---

## 4. Appointments

### TEST AP-01 — List appointments (all)

**Request**
```
GET /backend/admin_api.php?action=appointments
```

**Expected response shape**
```json
{
  "success": true,
  "data": {
    "appointments": [ { "id": 1, "appointment_ref": "...", "student_name": "...", "course_name": "...", ... } ],
    "total": 15,
    "page": 1,
    "per_page": 25,
    "total_pages": 1,
    "stats": { "total": 15, "upcoming": 8, "attended": 4, "no_show": 1, "revenue": "1250.00" },
    "locations": [ "London", "Manchester" ],
    "courses": [ { "id": 1, "name": "..." } ]
  }
}
```

**Checks:** `stats`, `locations`, `courses` blocks all present.

---

### TEST AP-02 — List appointments with view filter

**Request**
```
GET /backend/admin_api.php?action=appointments&view=upcoming
GET /backend/admin_api.php?action=appointments&view=today
GET /backend/admin_api.php?action=appointments&view=past
```

**Checks:** Each returns only appointments matching the date condition.

---

### TEST AP-03 — List appointments with location/course/date filter

**Request**
```
GET /backend/admin_api.php?action=appointments&location=London&date_from=2026-01-01&date_to=2026-12-31
```

**Checks:** All returned appointments have `training_location = 'London'` and date in range.

---

### TEST AP-04 — Single appointment

**Request**
```
GET /backend/admin_api.php?action=appointment&id=<valid_id>
```

**Expected:** `data` contains `appointment`, `lead`, `activity`, `email_history`, `sms_history`.

---

### TEST AP-05 — Create appointment

**Setup:** Use the lead `id` created in TEST L-08 (recreate it if you deleted in L-14). Note a valid `course_id` from the courses list.

**Request**
```
POST /backend/admin_api.php?action=appointment_create
Content-Type: application/json

{
  "lead_id": <lead id>,
  "course_id": <course id>,
  "appointment_date": "2026-08-15",
  "appointment_time": "10:00:00",
  "duration": 60,
  "amount_paid": "150.00",
  "transaction_fee": "3.50",
  "payment_method": "card",
  "payment_ref": "TEST-REF-001",
  "payment_date": "2026-08-10",
  "status": "booked",
  "notes": "Test appointment"
}
```

**Expected:** `success: true`, `data.id` set. HTTP `201`.

**DB check:** Row in `appointments`. Activity log entry. Check push notification fired if configured.

**Note the `id`** — used in tests AP-06 through AP-11.

---

### TEST AP-06 — Update appointment

**Request**
```
POST /backend/admin_api.php?action=appointment_update
Content-Type: application/json

{
  "id": <id from AP-05>,
  "notes": "Updated note via API test"
}
```

**Expected:** `success: true`, `data.appointment` returned.

---

### TEST AP-07 — Update appointment status

**Request**
```
POST /backend/admin_api.php?action=appointment_update_status
Content-Type: application/json

{
  "id": <id from AP-05>,
  "status": "attended"
}
```

**Expected:** `data.email_check` and `data.sms_check` present.

**DB check:** `appointments.status = 'attended'`.

---

### TEST AP-08 — Archive appointment (admin only)

**Request**
```
POST /backend/admin_api.php?action=appointment_archive
Content-Type: application/json

{
  "id": <id from AP-05>,
  "archive": true
}
```

**Expected:** `data.archived: true`. DB: `archived = 1`.

**Role check:** Staff → `403`.

---

### TEST AP-09 — Unarchive appointment

**Request**
```
POST /backend/admin_api.php?action=appointment_archive
Content-Type: application/json

{
  "id": <id from AP-05>,
  "archive": false
}
```

**Expected:** `data.archived: false`.

---

### TEST AP-10 — Delete appointment (admin only)

**Request**
```
POST /backend/admin_api.php?action=appointment_delete
Content-Type: application/json

{
  "id": <id from AP-05>
}
```

**Expected:** `data.deleted: true`. DB: row gone from `appointments`.

---

### TEST AP-11 — Cancel/trigger emails for appointment

Same pattern as L-16 / L-17 but with `appointment_cancel_emails` and `appointment_trigger_email`.

**Request**
```
POST /backend/admin_api.php?action=appointment_trigger_email
Content-Type: application/json

{
  "appt_id": <valid appointment id>,
  "status": "booked"
}
```

**Expected:** `data.queued` count. New row in `email_queue` table.

---

## 5. Shipping

### TEST SH-01 — List shipping

**Request**
```
GET /backend/admin_api.php?action=shipping
```

**Expected:** Paginated list of appointments that have shipping information (shipping columns not null).

---

### TEST SH-02 — Update shipping status

**Setup:** Find an `appt_id` that has shipping data, or use any valid appointment id.

**Request**
```
POST /backend/admin_api.php?action=shipping_update_status
Content-Type: application/json

{
  "appt_id": <valid id>,
  "status": "processing"
}
```

**Allowed status values:** `pending`, `processing`, `shipped`, `delivered`, `returned`

**Expected:** `success: true`.

**DB check:** `appointments.shipping_status = 'processing'`.

**Invalid status test:**
```json
{ "appt_id": <id>, "status": "flying" }
```
**Expected:** `400 ERR_VALIDATION`.

---

### TEST SH-03 — Update shipping address

**Request**
```
POST /backend/admin_api.php?action=shipping_update_address
Content-Type: application/json

{
  "appt_id": <valid id>,
  "shipping_first_name": "Jane",
  "shipping_last_name": "Doe",
  "shipping_address_line1": "10 Test Street",
  "shipping_city": "London",
  "shipping_postcode": "E1 6RF",
  "shipping_country": "GB",
  "shipping_phone": "07700900002"
}
```

**Expected:** `success: true`. DB: shipping address fields updated.

---

### TEST SH-04 — Archive & delete shipping (admin only)

```
POST ?action=shipping_archive   { "appt_id": <id>, "archive": true }
POST ?action=shipping_delete    { "appt_id": <id> }
```

Both require admin role. Role check with staff → `403`.

---

## 6. Courses

### TEST C-01 — List courses

**Request**
```
GET /backend/admin_api.php?action=courses
```

**Expected:** Array of all courses (active and inactive), each with `id`, `name`, `location`, `course_type`, `price`, `duration`, `max_capacity`, `is_active`, `description`.

---

### TEST C-02 — Create course (admin only)

**Request**
```
POST /backend/admin_api.php?action=course_create
Content-Type: application/json

{
  "name": "Test Hearing Course",
  "location": "London",
  "course_type": "standard",
  "price": "299.00",
  "duration": 120,
  "max_capacity": 10,
  "description": "Test course for API testing",
  "is_active": 1
}
```

**Expected:** `data.id` set. HTTP `201`.

**DB check:** Row in `courses` table.

**Note the `id`** — used in C-03 through C-05.

**Role check:** Staff → `403`.

---

### TEST C-03 — Update course (admin only)

**Request**
```
POST /backend/admin_api.php?action=course_update
Content-Type: application/json

{
  "id": <id from C-02>,
  "price": "349.00",
  "description": "Updated description"
}
```

**Expected:** `data.course` returned with new values. DB updated.

---

### TEST C-04 — Toggle course active status (admin only)

**Request**
```
POST /backend/admin_api.php?action=course_toggle
Content-Type: application/json

{
  "id": <id from C-02>
}
```

**Expected:** `data.is_active` flipped from 1 → 0. Send again → 0 → 1. DB reflects each change.

---

### TEST C-05 — Delete course (admin only)

**Setup:** The test course from C-02 should have no appointments linked.

**Request**
```
POST /backend/admin_api.php?action=course_delete
Content-Type: application/json

{
  "id": <id from C-02>
}
```

**Expected:** `data.deleted: true`. Row gone from `courses`.

**Conflict test:** Try deleting a course that HAS appointments → expect `409 ERR_CONFLICT`.

---

## 7. Users & Profile

### TEST U-01 — List users (admin only)

**Request**
```
GET /backend/admin_api.php?action=users
```

**Expected:** Array of all users, each with `id`, `username`, `full_name`, `email`, `role`, `is_active`, `last_login`. No `password_hash` in response.

**Role check:** Staff → `403`.

---

### TEST U-02 — Get current user (me)

**Request**
```
GET /backend/admin_api.php?action=me
```

**Expected:** `data.user` with `id`, `username`, `full_name`, `email`, `role`, `is_active`. No password. Works for both admin and staff sessions.

---

### TEST U-03 — Create user (admin only)

**Request**
```
POST /backend/admin_api.php?action=user_create
Content-Type: application/json

{
  "username": "api_test_user",
  "password": "TestPass123",
  "full_name": "API Test User",
  "email": "apitest@example.com",
  "role": "staff"
}
```

**Expected:** `data.user_id` set. HTTP `201`.

**Validation checks:**
- Missing `username` → `400 ERR_VALIDATION`
- Password shorter than 8 chars → `400 ERR_VALIDATION`
- Invalid email format → `400 ERR_VALIDATION`
- Duplicate username → `409 ERR_CONFLICT`

**Note the `user_id`** — used in U-04 and U-05.

---

### TEST U-04 — Update user (admin only)

**Request**
```
POST /backend/admin_api.php?action=user_update
Content-Type: application/json

{
  "id": <id from U-03>,
  "full_name": "Updated Test User",
  "role": "admin"
}
```

**Expected:** `success: true`. DB updated.

---

### TEST U-05 — Deactivate user (admin only)

**Request**
```
POST /backend/admin_api.php?action=user_deactivate
Content-Type: application/json

{
  "id": <id from U-03>,
  "active": false
}
```

**Expected:** `success: true`. DB: `is_active = 0` for that user.

**Self-deactivation check:** Send with `id` equal to your own logged-in user's id → expect `400` or rejection error.

---

### TEST U-06 — Change password (own account)

**Request**
```
POST /backend/admin_api.php?action=change_password
Content-Type: application/json

{
  "current_password": "yourCurrentPassword",
  "new_password": "newSecurePass99"
}
```

**Expected:** `success: true`.

**Wrong current password check:** Send incorrect `current_password` → `400 ERR_VALIDATION` or `403`.

---

### TEST U-07 — Update profile (own account)

**Request**
```
POST /backend/admin_api.php?action=update_profile
Content-Type: application/json

{
  "full_name": "My Updated Name",
  "email": "myupdated@example.com"
}
```

**Expected:** `success: true`. DB updated.

---

## 8. Stats & Reports

### TEST S-01 — Dashboard

**Request**
```
GET /backend/admin_api.php?action=dashboard
```

**Expected response shape**
```json
{
  "success": true,
  "data": {
    "kpis": { "total_leads": 100, "new_leads_today": 3, "upcoming_appointments": 8, ... },
    "upcoming_appointments": [ ... ],
    "recent_leads": [ ... ],
    "email_stats": { "pending": 5, "sent_today": 12 },
    "sms_stats": { "pending": 2, "sent_today": 6 }
  }
}
```

**Checks:** All keys present. Numbers are integers. No PHP errors in response.

---

### TEST S-02 — Reports with date range

**Request**
```
GET /backend/admin_api.php?action=reports&date_from=2026-01-01&date_to=2026-12-31
```

**Expected response shape**
```json
{
  "success": true,
  "data": {
    "summary": { "total_bookings": 42, "gross_revenue": "6300.00", "net_revenue": "6153.00", "avg_booking_value": "150.00" },
    "monthly": [ { "ym": "2026-01", "label": "Jan 2026", "bookings": 5, "gross": "750.00", "net": "733.00" } ],
    "by_location": [ { "location": "London", "bookings": 20, "revenue": "3000.00" } ],
    "by_status": [ { "status": "attended", "count": 30 } ],
    "by_source": [ { "source": "website", "count": 25 } ],
    "by_qualification": [ { "qualification": "level_1", "count": 15 } ],
    "by_course": [ { "course_name": "Hearing Test", "bookings": 10, "revenue": "1500.00" } ]
  }
}
```

**Checks:** All 7 report sections present.

---

### TEST S-03 — Reports without date filter

**Request**
```
GET /backend/admin_api.php?action=reports
```

**Expected:** Same shape, all-time data.

---

### TEST S-04 — Cross-entity search

**Request**
```
GET /backend/admin_api.php?action=search&q=john
```

**Expected:** Results from leads and/or appointments matching "john".

**Short query check:**
```
GET /backend/admin_api.php?action=search&q=j
```
**Expected:** `400 ERR_VALIDATION` — minimum 2 characters.

---

## 9. Email Queue & Templates

### TEST EM-01 — Email logs (pending queue)

**Request**
```
GET /backend/admin_api.php?action=email_logs&tab=pending
```

**Expected:** List of pending emails with `id`, `subject`, `status`, `scheduled_at`, etc.

---

### TEST EM-02 — Email logs (Brevo history)

**Request**
```
GET /backend/admin_api.php?action=email_logs&tab=brevo&date_from=2026-01-01&date_to=2026-12-31
```

**Expected:** List of sent email history from Brevo logs.

---

### TEST EM-03 — Email preview

**Setup:** Note a valid email `id` from `email_queue` or email logs.

**Request**
```
GET /backend/admin_api.php?action=email_preview&id=<valid_id>
```

**Expected:** `data.body_html` with the full email HTML. `data.subject` present.

---

### TEST EM-04 — Cancel single email from queue (admin only)

**Setup:** Find a `queue_id` for a `pending` row in `email_queue`.

**Request**
```
POST /backend/admin_api.php?action=email_queue_cancel
Content-Type: application/json

{
  "queue_id": <pending queue id>
}
```

**Expected:** `data.cancelled: true`. DB: row status changed or deleted.

**Role check:** Staff → `403`.

---

### TEST EM-05 — Clear sent/failed emails (admin only)

**Request**
```
POST /backend/admin_api.php?action=email_queue_clear
Content-Type: application/json

{
  "type": "sent"
}
```

**Expected:** `data.cleared` count. DB: sent rows removed from queue.

**Also test:**
```json
{ "type": "failed" }
```

---

### TEST EM-06 — List email templates

**Request**
```
GET /backend/admin_api.php?action=email_templates
```

**Expected:** Array of templates with `id`, `title` (or `name`), `is_active`, `condition_count`.

---

### TEST EM-07 — Single email template

**Setup:** Note a valid template `id` from EM-06.

**Request**
```
GET /backend/admin_api.php?action=email_template&id=<valid_id>
```

**Expected:** `data.template` (full details) + `data.conditions` array.

---

### TEST EM-08 — Create email template (admin only)

**Request**
```
POST /backend/admin_api.php?action=email_template_save
Content-Type: application/json

{
  "name": "Test Template API",
  "subject": "Hello {{first_name}}",
  "body_html": "<p>Dear {{first_name}},</p><p>Test body.</p>",
  "is_active": 1,
  "conditions": [
    { "entity_type": "lead", "trigger_status": "new", "delay_hours": 0 }
  ]
}
```

**Expected:** `data.id` set. DB: row in `email_templates`, condition rows in `email_template_conditions`.

**Note the `id`** — used in EM-09 through EM-11.

---

### TEST EM-09 — Update email template (admin only)

**Request**
```
POST /backend/admin_api.php?action=email_template_save
Content-Type: application/json

{
  "id": <id from EM-08>,
  "name": "Test Template API (Updated)",
  "subject": "Updated subject",
  "body_html": "<p>Updated body.</p>",
  "is_active": 1,
  "conditions": []
}
```

**Expected:** `data.id` same as input. DB updated.

---

### TEST EM-10 — Toggle email template (admin only)

**Request**
```
POST /backend/admin_api.php?action=email_template_toggle
Content-Type: application/json

{ "id": <id from EM-08> }
```

**Expected:** `data.is_active` flipped. Send again → flipped back.

---

### TEST EM-11 — Delete email template (admin only)

**Request**
```
POST /backend/admin_api.php?action=email_template_delete
Content-Type: application/json

{ "id": <id from EM-08> }
```

**Expected:** `data.deleted: true`. Row gone from `email_templates`.

---

### TEST EM-12 — Import email template from JSON (admin only)

**Request**
```
POST /backend/admin_api.php?action=email_template_import
Content-Type: application/json

{
  "json": "{\"name\":\"Imported Template\",\"subject\":\"Imported Subject\",\"body_html\":\"<p>Imported body</p>\",\"is_active\":1,\"conditions\":[]}"
}
```

**Expected:** `data.imported: true`. New row in `email_templates`.

---

## 10. SMS Queue & Templates

Same pattern as Section 9 — use the `sms_*` action variants.

### TEST SMS-01 — SMS logs

```
GET /backend/admin_api.php?action=sms_logs
GET /backend/admin_api.php?action=sms_logs&status=pending&search=john
```

---

### TEST SMS-02 — Cancel single SMS (admin only)

```
POST /backend/admin_api.php?action=sms_queue_cancel
{ "queue_id": <pending sms queue id> }
```

---

### TEST SMS-03 — Clear SMS queue (admin only)

```
POST /backend/admin_api.php?action=sms_queue_clear
{ "type": "sent" }
```

---

### TEST SMS-04 — List SMS templates

```
GET /backend/admin_api.php?action=sms_templates
```

---

### TEST SMS-05 — Single SMS template

```
GET /backend/admin_api.php?action=sms_template&id=<valid_id>
```

---

### TEST SMS-06 — Create SMS template (admin only)

```
POST /backend/admin_api.php?action=sms_template_save
{
  "name": "Test SMS Template",
  "message": "Hello {{first_name}}, your appointment is confirmed.",
  "is_active": 1,
  "conditions": [
    { "entity_type": "appointment", "trigger_status": "booked", "delay_hours": 0 }
  ]
}
```

---

### TEST SMS-07 — Toggle / Delete SMS template (admin only)

```
POST /backend/admin_api.php?action=sms_template_toggle   { "id": <id> }
POST /backend/admin_api.php?action=sms_template_delete   { "id": <id> }
```

---

## 11. Settings & Config

### TEST ST-01 — Read general settings

**Request**
```
GET /backend/admin_api.php?action=settings
```

**Expected:** `data.settings` — key/value pairs from `settings` table.

---

### TEST ST-02 — Save general settings (admin only)

**Request**
```
POST /backend/admin_api.php?action=settings_save
Content-Type: application/json

{
  "company_name": "EarWax CRM Test",
  "timezone": "Europe/London"
}
```

**Expected:** `data.saved: true`. DB: `settings` table updated.

---

### TEST ST-03 — Read email config

**Request**
```
GET /backend/admin_api.php?action=email_config
```

**Expected:** SMTP settings returned with password **masked** (e.g., `"smtp_pass": "***"` or similar). No plaintext password in response.

---

### TEST ST-04 — Save email config (admin only)

**Request**
```
POST /backend/admin_api.php?action=email_config_save
Content-Type: application/json

{
  "smtp_host": "smtp.brevo.com",
  "smtp_port": 587,
  "smtp_user": "test@example.com",
  "smtp_pass": "testpassword123",
  "smtp_from": "noreply@excelhearing.co.uk",
  "smtp_from_name": "EarWax CRM"
}
```

**Expected:** `data.saved: true`.

---

### TEST ST-05 — Send test email (admin only)

**Request**
```
POST /backend/admin_api.php?action=email_test_send
Content-Type: application/json

{
  "to_email": "info@excelhearing.co.uk"
}
```

**Expected:** `data.sent: true` if SMTP is configured and working, or a clear error message if SMTP is not configured.

---

### TEST ST-06 — Read SMS config

**Request**
```
GET /backend/admin_api.php?action=sms_config
```

**Expected:** Brevo SMS settings with API key **masked**.

---

### TEST ST-07 — Save SMS config & send test (admin only)

```
POST /backend/admin_api.php?action=sms_config_save
{
  "brevo_api_key": "xkeysib-test",
  "sms_from": "EarWax"
}

POST /backend/admin_api.php?action=sms_test_send
{
  "to_phone": "+447700900001"
}
```

---

## 12. Export, Labels & Invoice PDF

### TEST EX-01 — CSV export leads (admin only)

**Request**
```
POST /backend/admin_api.php?action=export
Content-Type: application/json

{
  "type": "leads",
  "filters": {}
}
```

**Expected:**
- HTTP response `Content-Type: text/csv`
- Response body is a valid CSV file (not JSON)
- First row is a header row
- Subsequent rows contain lead data

In Postman: response body will appear as raw text. Save as `.csv` and open in Excel to verify.

**Role check:** Staff → `403`.

---

### TEST EX-02 — CSV export appointments

```
POST /backend/admin_api.php?action=export
Content-Type: application/json

{
  "type": "appointments",
  "filters": { "date_from": "2026-01-01", "date_to": "2026-12-31" }
}
```

---

### TEST EX-03 — CSV export form leads

```
POST /backend/admin_api.php?action=export
Content-Type: application/json

{ "type": "form_leads", "filters": {} }
```

---

### TEST EX-04 — Print labels PDF

**Setup:** Note one or more valid appointment `id` values.

**Request**
```
GET /backend/admin_api.php?action=print_labels&appointment_ids=1,2,3
```

**Expected:**
- HTTP response `Content-Type: application/pdf`
- Response body is a valid PDF binary
- NOT a JSON response

In Postman: click **Save Response** → **Save to a file** → open the `.pdf` to verify label layout.

---

### TEST EX-05 — Invoice PDF

**Request**
```
GET /backend/admin_api.php?action=invoice_pdf&id=<valid_appointment_id>
```

**Expected:** PDF download. Same check as EX-04.

**Invalid id:**
```
GET /backend/admin_api.php?action=invoice_pdf&id=999999
```
**Expected:** `404 ERR_NOT_FOUND` as JSON (Content-Type: application/json, not PDF).

---

## 13. WooCommerce

### TEST WC-01 — List WooCommerce products

**Request**
```
GET /backend/admin_api.php?action=woo_products
```

**Expected:** Array of synced WooCommerce products. May be empty if WooCommerce sync has not been run. No PHP errors.

---

### TEST WC-02 — Trigger WooCommerce sync (admin only)

**Request**
```
POST /backend/admin_api.php?action=woo_sync
Content-Type: application/json

{}
```

**Expected:** `data.synced: true`, `data.products` count.

**Role check:** Staff → `403`.

**Note:** This hits the WooCommerce API externally. If WooCommerce credentials are not configured in settings, expect an error message (not a PHP crash).

---

## 14. Frontend Regression Check

After all API tests pass, verify the existing frontend has not been affected.

Open each page listed below in the browser (logged in as admin). The pages must load correctly and all forms must still save data — they still use the old service files, not the new admin API.

| Page | URL | What to verify |
|------|-----|---------------|
| Dashboard | `/frontend/dashboard.php` | Loads, KPI data shows |
| Leads list | `/frontend/leads.php` | Table loads, search works |
| Add lead form | `/frontend/add_lead.php` | Form submits, lead created in DB |
| Lead detail | `/frontend/lead_detail.php?id=1` | Lead + appointments visible |
| Appointments | `/frontend/appointments.php` | Table loads |
| Add appointment | `/frontend/add_appointment.php` | Form submits, appointment created |
| Courses | `/frontend/courses.php` | List loads |
| Email templates | `/frontend/email_templates.php` | List loads |
| Settings | `/frontend/settings.php` | Page loads, save works |
| Login | `/frontend/login.php` | Login works |
| Logout | `/frontend/logout.php` | Clears session, redirects to login |

**Check PHP error log after each page visit:**
```
C:\xampp\php\logs\php_error_log
```
Or enable `display_errors` in your local php.ini during testing only.

---

## 15. Result Tracking

Use this table to record pass/fail for each test. Mark each row as you go.

| Test ID | Endpoint | Result | Notes |
|---------|----------|--------|-------|
| A-01 | No session → 401 | | |
| A-02 | Bad session → 401 | | |
| A-03 | Unknown action → 404 | | |
| A-04 | No action → 404 | | |
| A-05 | Staff on admin-only → 403 | | |
| L-01 | leads list | | |
| L-02 | leads with filters | | |
| L-03 | leads archived | | |
| L-04 | leads dupes filter | | |
| L-05 | lead single | | |
| L-06 | lead missing id | | |
| L-07 | lead invalid id | | |
| L-08 | lead_create | | |
| L-09 | lead_update | | |
| L-10 | lead_update_status | | |
| L-11 | lead_add_note | | |
| L-12 | lead_archive | | |
| L-13 | lead_unarchive | | |
| L-14 | lead_delete | | |
| L-15 | form_leads | | |
| L-16 | lead_cancel_emails | | |
| L-17 | lead_trigger_email | | |
| AP-01 | appointments list | | |
| AP-02 | appointments view filter | | |
| AP-03 | appointments location/date | | |
| AP-04 | appointment single | | |
| AP-05 | appointment_create | | |
| AP-06 | appointment_update | | |
| AP-07 | appointment_update_status | | |
| AP-08 | appointment_archive | | |
| AP-09 | appointment_unarchive | | |
| AP-10 | appointment_delete | | |
| AP-11 | appointment_trigger_email | | |
| SH-01 | shipping list | | |
| SH-02 | shipping_update_status | | |
| SH-03 | shipping_update_address | | |
| SH-04 | shipping_archive/delete | | |
| C-01 | courses list | | |
| C-02 | course_create | | |
| C-03 | course_update | | |
| C-04 | course_toggle | | |
| C-05 | course_delete | | |
| U-01 | users list | | |
| U-02 | me | | |
| U-03 | user_create | | |
| U-04 | user_update | | |
| U-05 | user_deactivate | | |
| U-06 | change_password | | |
| U-07 | update_profile | | |
| S-01 | dashboard | | |
| S-02 | reports with date | | |
| S-03 | reports no date | | |
| S-04 | search | | |
| EM-01 | email_logs pending | | |
| EM-02 | email_logs brevo | | |
| EM-03 | email_preview | | |
| EM-04 | email_queue_cancel | | |
| EM-05 | email_queue_clear | | |
| EM-06 | email_templates list | | |
| EM-07 | email_template single | | |
| EM-08 | email_template_save create | | |
| EM-09 | email_template_save update | | |
| EM-10 | email_template_toggle | | |
| EM-11 | email_template_delete | | |
| EM-12 | email_template_import | | |
| SMS-01 | sms_logs | | |
| SMS-02 | sms_queue_cancel | | |
| SMS-03 | sms_queue_clear | | |
| SMS-04 | sms_templates | | |
| SMS-05 | sms_template single | | |
| SMS-06 | sms_template_save | | |
| SMS-07 | sms_template toggle/delete | | |
| ST-01 | settings read | | |
| ST-02 | settings_save | | |
| ST-03 | email_config read | | |
| ST-04 | email_config_save | | |
| ST-05 | email_test_send | | |
| ST-06 | sms_config read | | |
| ST-07 | sms_config_save / test | | |
| EX-01 | export leads CSV | | |
| EX-02 | export appointments CSV | | |
| EX-03 | export form_leads CSV | | |
| EX-04 | print_labels PDF | | |
| EX-05 | invoice_pdf | | |
| WC-01 | woo_products | | |
| WC-02 | woo_sync | | |

---

## Common Failures & What to Check

| Symptom | Likely cause |
|---------|-------------|
| Every request returns 401 even with cookie | Session key mismatch — admin_helpers.php checks `$_SESSION['crm_user_id']`, confirm your login sets that key |
| 500 ERR_DB on any endpoint | Check PHP error log — usually a missing table or column name mismatch |
| PDF endpoint returns JSON error | Content-Type override likely missing — check controller sends header before any output |
| CSV export is empty | Filters may return no rows — test with no filters first |
| 403 on a non-admin endpoint | Check the controller — some endpoints incorrectly call `admin_require_role()` |
| Activity log not written | Check `activity_log` table schema matches what the controller INSERTs |
| Email not queued after status change | Check `email_trigger.php` include path in the controller, and that a matching template+condition exists |
