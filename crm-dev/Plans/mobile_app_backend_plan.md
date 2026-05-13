# Mobile App Backend Plan — EarWax CRM

**Date:** 2026-05-10  
**Goal:** Extend the existing PHP backend to fully support a React Native (or any mobile) app — **without breaking the existing server-rendered admin UI**.

---

## Core Constraint — Dual Compatibility

> **The backend must serve two clients simultaneously:**
> 1. **Admin UI** (`frontend/` PHP pages) — existing, session-based, server-rendered. Must not be broken.
> 2. **Mobile App** (React Native) — new, JWT-based REST API via `mobile_api.php`.

Both clients talk to the **same MySQL database**. All changes must be:
- **Additive** — new columns, new tables, new API actions only. No renaming or removing existing columns/tables.
- **Backward compatible** — the frontend uses `columnExists()` guards already; new DB columns must have safe `DEFAULT` values so existing UI queries don't break.
- **Isolated** — the mobile API never touches `frontend/` files; the frontend never requires JWT. The two layers are completely separate code paths sharing only the DB.

---

## Current State Summary

The backend currently has:

- `backend/mobile_api.php` — A working JWT REST API covering core CRM operations (leads, appointments, courses, auth, dashboard, search, stats).
- `backend/api/sms_webhook.php` — Brevo SMS delivery webhook.
- `backend/email_process.php` / `sms_process.php` — Queue processors (support CLI, cron, and browser rendering — used by the admin UI).
- `frontend/` — Server-rendered PHP pages for the admin CRM, using session-based auth (`requireLogin()`). **These pages must keep working exactly as they do today.**

The mobile API is a **good foundation** but is **incomplete** for a full mobile experience.

---

## What's Missing (Gap Analysis)

### 1. Authentication & Security
- [ ] JWT secret is hardcoded — move to `config.php` as a proper constant
- [ ] No token refresh mechanism — users get logged out after 7 days with no silent refresh
- [ ] No logout/token revocation (blacklist or version counter)
- [ ] No device/push token registration endpoint
- [ ] Password reset flow not available via API

### 2. Appointments — Incomplete CRUD
- [ ] No `appointment_create` endpoint (can only update status via mobile)
- [ ] No `appointment_update` endpoint (edit date, time, course, amount, location)
- [ ] No `appointment_delete` / archive endpoint

### 3. Leads — Incomplete CRUD
- [ ] No `lead_update` endpoint (edit name, email, phone, address, qualification, etc.)
- [ ] No `lead_delete` / archive endpoint
- [ ] No `lead_restore` endpoint

### 4. Courses — Read Only
- [ ] No `course_create` / `course_update` / `course_delete` via API

### 5. Users — No API
- [ ] No `user_list` endpoint (admin)
- [ ] No `user_create` / `user_update` endpoint (admin)
- [ ] No `change_password` endpoint (own account)
- [ ] No `update_profile` endpoint (own account)

### 6. Notes — Limited
- [ ] Notes are appended as plain text to a single `notes` column — no structured notes table
- [ ] No `note_delete` or `note_edit` endpoint
- **UI constraint:** The `notes` text column must stay — the admin UI reads and displays it. A future `lead_notes` table should sync back to the `notes` column (or the UI updated to read both), not replace it.

### 7. File Uploads
- [ ] No endpoint to upload profile photos or attachments for leads
- [ ] No endpoint to retrieve/download invoice PDFs

### 8. Notifications
- [ ] No push notification infrastructure (FCM/APNs token storage)
- [ ] No in-app notification feed

### 9. Email & SMS Templates — No API
- [ ] Email template CRUD not exposed via API (admin-only but needed for mobile admin)
- [ ] SMS template CRUD not exposed via API

### 10. Reports & Export
- [ ] No API endpoint for exporting leads/appointments as CSV or PDF
- [ ] `stats` endpoint only covers 6-month revenue — needs more flexibility (date range params)

### 11. Error & Validation
- [ ] Input validation is inconsistent across actions (some check, some don't)
- [ ] No standard error code system (just free-text `message` strings)

### 12. API Structure & Standards
- [ ] All routes share one file (`mobile_api.php`) — will become hard to maintain as it grows
- [ ] No API versioning (`/v1/`, `/v2/`)
- [ ] No OpenAPI / Swagger documentation

---

## Recommended Next Steps (Priority Order)

### Phase 1 — Security Hardening ✅ DONE (2026-05-10)
1. ✅ Moved `MOBILE_JWT_SECRET`, `MOBILE_ACCESS_TTL`, `MOBILE_REFRESH_TTL` into `config.php`
2. ✅ Added `refresh` action — issues short-lived access token (1h) + long-lived refresh token (30d), rotates on each use
3. ✅ Added `logout` action — increments `token_version` in DB, instantly invalidates all active tokens on all devices
4. ✅ Added `change_password` action — verifies current password, updates hash, invalidates all tokens
5. ✅ DB migration auto-runs on first request: adds `token_version`, `refresh_token`, `refresh_token_expires_at` to `crm_users`
6. ✅ `auth_required()` now checks `token_version` against DB on every protected request

### Phase 2 — Complete Core CRUD ✅ DONE (2026-05-10)
5. ✅ Added `appointment_create` — creates appointment, auto-generates ref, fires email/SMS triggers, activity-logged
6. ✅ Added `appointment_update` — patch-style update (only sent fields are changed), fires triggers on status change, activity-logged
7. ✅ Added `lead_update` — patch-style update for all editable lead fields, fires email/SMS triggers on status change
8. ✅ Added `lead_archive` — admin only, cascades to appointments, cancels pending emails, supports unarchive via `archive=false`
9. ✅ Added `appointment_archive` — admin only, cancels pending emails, supports unarchive via `archive=false`

### Phase 3 — Users & Profile ✅ DONE (2026-05-10)
10. ✅ Added `update_profile` — patch-style, updates own `full_name`, `email`, `username`; validates uniqueness; returns updated profile
11. ✅ Added `user_list` — returns all users (id, username, full_name, email, role, is_active, last_login); admin only
12. ✅ Added `user_create` — validates username uniqueness + password length; sets `is_active=1`; admin only
13. ✅ Added `user_update` — patch-style update of `full_name`, `email`, `username`, `role`; validates uniqueness; admin only
14. ✅ Added `user_deactivate` — blocks self-deactivation; revokes all tokens on deactivate; `active=true` to reactivate; admin only

### Phase 4 — Push Notifications ✅ DONE (2026-05-10)
13. ✅ Added `register_device` action — upserts Expo/FCM/APNs push token into `device_tokens` table (user_id, platform, push_token, device_name)
14. ✅ Added `unregister_device` action — removes a push token so the device stops receiving notifications
15. ✅ Created `backend/includes/push_notify.php` — `push_notify_user()`, `push_notify_admins()`, `push_notify_all()` helpers via Expo Push API (fire-and-forget, never breaks API response)
16. ✅ Wired push dispatch into `lead_create` (admins notified of new lead), `appointment_create` (admins notified), `appointment_update_status` (admins notified on status change), `appointment_update` (admins notified when status field is changed)
17. ✅ `logout` now also removes device tokens (specific token if `push_token` provided, otherwise all tokens for the user)
18. ✅ DB migration auto-creates `device_tokens` table on first request
19. ✅ Added `EXPO_PUSH_URL` and `EXPO_ACCESS_TOKEN` constants to `config.php`

### Phase 5 — Polish & Scale ✅ DONE (2026-05-10)
15. ✅ Split `mobile_api.php` into a thin router + 8 controller files (`AuthController`, `LeadController`, `AppointmentController`, `CourseController`, `UserController`, `StatsController`, `NotificationController`, `InvoiceController`)
16. ✅ API versioning via `?v=1` or `?version=1` query param; returns `ERR_VERSION` for unsupported versions; defaults to v1 (backward compatible)
17. ✅ Standardised error codes — `respond()` now includes `error_code` on failure (`ERR_AUTH`, `ERR_FORBIDDEN`, `ERR_NOT_FOUND`, `ERR_VALIDATION`, `ERR_CONFLICT`, `ERR_METHOD`, `ERR_RATE_LIMIT`, `ERR_DB`, `ERR_SERVER`, `ERR_VERSION`)
18. ✅ OpenAPI 3.0 spec written at `backend/openapi.yaml` — documents all endpoints, schemas, params, and response shapes
19. ✅ `stats` supports `date_from` and `date_to` query params for custom revenue date range; defaults to last 6 months
20. ✅ `invoice_pdf` endpoint (`GET ?action=invoice_pdf&id=<appointment_id>`) — renders a professional PDF invoice via dompdf and returns it as a file download
21. ✅ Shared helpers extracted to `backend/includes/api_helpers.php` (JWT, respond, auth_required, admin_required, body, s, iget, sget)

---

## Database Changes Required

All changes must be **additive only** — no drops, no renames. Use `ALTER TABLE ... ADD COLUMN` with safe defaults, matching the pattern already used in `email_process.php`.

| Table | Change | UI Impact |
|-------|--------|-----------|
| `crm_users` | Add `token_version INT DEFAULT 0` | None — frontend doesn't use this column |
| `crm_users` | Add `refresh_token VARCHAR(255) DEFAULT NULL` | None |
| `device_tokens` | **New table** — `id`, `user_id`, `platform` (ios/android), `token`, `created_at` | None — mobile-only |
| `lead_notes` | **New table** — `id`, `lead_id`, `note`, `created_by`, `created_at` | Frontend's `notes` text column stays untouched. Mobile app writes to both — appends to `notes` column (for UI) AND inserts into `lead_notes` (for structured mobile display) |
| `activity_log` | Add `source ENUM('web','mobile','system') DEFAULT 'web'` | None — frontend doesn't filter by source |

> **Rule:** Before adding any column, check it doesn't already exist — the same `columnExists()` guard pattern used in `email_process.php` should be applied in any migration script.

---

## File Structure (Target)

The `frontend/` directory and all existing backend files stay **exactly as they are**. New files are added under `backend/` only.

```
frontend/                        ← UNTOUCHED — admin UI (session auth)
  leads.php
  lead_view.php
  appointments.php
  ... (all existing pages stay unchanged)

backend/
  config.php                    ← Add MOBILE_JWT_SECRET here (currently hardcoded)
  mobile_api.php                ← Router entry point — thin dispatcher (existing, extended)
  email_process.php             ← UNTOUCHED — used by UI + cron
  sms_process.php               ← UNTOUCHED — used by UI + cron
  api/
    sms_webhook.php             ← UNTOUCHED — Brevo webhook
  controllers/                  ← NEW — split out from mobile_api.php as it grows
    AuthController.php          ← login, refresh, logout, change_password
    LeadController.php          ← leads CRUD
    AppointmentController.php   ← appointments CRUD
    CourseController.php        ← courses read
    UserController.php          ← user management (admin)
    StatsController.php         ← dashboard, stats
    NotificationController.php  ← device token registration
  modules/
    sms/                        ← UNTOUCHED — already done
  includes/
    jwt.php                     ← NEW — JWT helpers extracted from mobile_api.php
    validate.php                ← NEW — shared input validation helpers
    email_trigger.php           ← UNTOUCHED — used by both UI and mobile API
    sms_trigger.php             ← UNTOUCHED — used by both UI and mobile API
    mailer.php                  ← UNTOUCHED
```

---

## Tech Stack Assumption (Mobile)

- **Framework:** React Native (Expo or bare)
- **Auth:** JWT stored in SecureStore
- **HTTP:** Axios or fetch with interceptor for token refresh
- **Push:** Firebase Cloud Messaging (FCM) for Android + APNs for iOS via Expo Notifications

---

## Shared Logic — Don't Duplicate

These backend includes are already used by both the admin UI and `mobile_api.php`. New mobile API actions must `require_once` them rather than reimplementing the logic:

| File | Used by UI? | Used by Mobile API? | What it does |
|------|------------|---------------------|--------------|
| `includes/email_trigger.php` | Yes | Yes | Fires emails on lead/appointment status change |
| `includes/sms_trigger.php` | Yes | Yes | Fires SMS on lead/appointment status change |
| `services/mailer.php` | Yes | Indirectly | Sends email via PHPMailer/SMTP |
| `modules/sms/SmsService.php` | Yes | Yes | Sends SMS via Brevo |
| `config.php` + `getDB()` | Yes | Yes | DB connection — single source of truth |

When a mobile API action changes a lead status or appointment status, it **must** call `triggerEmailsOnLeadStatusChange()` / `triggerSmsOnStatusChange()` — the same way `lead_update_status` and `appointment_update_status` already do. This ensures the UI and mobile app produce the same side effects.

---

## Golden Rules

1. **Never touch `frontend/` files** for mobile work — changes there risk breaking the admin UI.
2. **Never drop or rename a DB column** — the UI has hardcoded SELECT * queries.
3. **Always add DB columns with a DEFAULT** so existing rows and UI inserts are unaffected.
4. **Reuse shared includes** (`email_trigger.php`, `sms_trigger.php`, `getDB()`) — don't duplicate business logic.
5. **Mobile API changes are additive only** — new `case` blocks in `mobile_api.php`, new files in `controllers/`. Existing cases stay untouched.
6. **Test both clients after every DB change** — open an admin UI page AND call a mobile API endpoint to confirm both still work.

---

## Notes

- All new API actions follow the same response format already established: `{ success, message, data }`.
- The `activity_log` table is written by both the UI and mobile API — the mobile API already logs with `created_by = 'Mobile App'` which is visible in the admin UI's lead view. Keep this pattern.
- `email_process.php` and `sms_process.php` are queue processors shared by both clients — they run on cron and must not be modified to be API-only.
