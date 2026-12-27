# AIraut — Learning for Life

AIraut is a multi-role web platform that delivers a **Future Readiness Development Programme** to students through partner institutions (schools and colleges). Institutions are onboarded by an AIraut administrator, receive allocated **cohorts**, faculty facilitators release **activities** to those cohorts, students submit reflections and work, and faculty review it with feedback and approval decisions. An optional **AI Learning Companion** (Google Gemini) supports students with Socratic, non-answer-giving prompts.

The product is built as a classic server-rendered **PHP + MySQL/MariaDB** application targeted at shared hosting (Hostinger) and local XAMPP. There is no framework, no Composer dependency and no JavaScript build step.

> **Status:** Pre-release / test build (`AIraut V2`). The repo's own notes record that static and syntax checks were done, but live runtime, browser, OAuth, Turnstile, SMTP and Gemini testing were **not** executed. See [Known gaps](#known-gaps--caveats).

---

## Table of contents

1. [Tech stack](#tech-stack)
2. [User roles](#user-roles)
3. [Functionality](#functionality)
4. [Architecture](#architecture)
5. [Project structure](#project-structure)
6. [Database](#database)
7. [REST API (v1)](#rest-api-v1)
8. [Security design](#security-design)
9. [Configuration](#configuration)
10. [Setup — local (XAMPP)](#setup--local-xampp)
11. [Deployment — Hostinger](#deployment--hostinger)
12. [Demo accounts](#demo-accounts)
13. [Known gaps & caveats](#known-gaps--caveats)
14. [Other documentation in the repo](#other-documentation-in-the-repo)

---

## Tech stack

| Layer | Technology |
|---|---|
| Language | **PHP 8.2** (`declare(strict_types=1)`, `match`, `never` return type, typed properties) |
| Database | **MySQL 8.0+ / MariaDB 10.4+**, InnoDB, `utf8mb4_unicode_ci`, accessed via **`mysqli`** prepared statements |
| Web server | **Apache** (`.htaccess` for index, header hardening, file denial) — XAMPP locally, Hostinger in production |
| Frontend | Server-rendered PHP/HTML, hand-written **CSS** (layered "experience" stylesheets v7–v11 + homepage CSS), small vanilla **JS** (menu toggle, skill-card accordion, login form `fetch`, CSV/print export in reports) |
| Fonts | Google Fonts (`fonts.googleapis.com` / `fonts.gstatic.com`) |
| Auth | Local email + password (`password_hash`), **Google OAuth 2.0 / OpenID Connect** (PKCE S256, `state`, `nonce`), Bearer API tokens |
| Bot protection | Self-contained **image CAPTCHA** (PHP GD + TTF, with SVG fallback); optional **Cloudflare Turnstile** verifier |
| Email | Custom `MailerService` — authenticated **SMTP** (required in production), `mail()` fallback in dev only |
| AI | **Google Gemini** (`generativelanguage.googleapis.com`, default model `gemini-2.5-flash`) via cURL |
| Config | `.env` file and/or `config/production.php`, environment variables take precedence |
| Dependencies | None (no Composer / npm). |

**Required PHP extensions:** `mysqli`, `curl`, `gd` (with FreeType for TTF captcha text), `mbstring`, `fileinfo`, `openssl`.

**External services touched:** Google OAuth (`accounts.google.com`, `oauth2.googleapis.com`), Gemini API, Cloudflare Turnstile (`challenges.cloudflare.com`), an SMTP server.

---

## User roles

| Role (`roles.code`) | Display name | Entry point | Purpose |
|---|---|---|---|
| `student` | Student Learner | `student-dashboard.php` | Join a cohort, do activities, submit work, read feedback |
| `faculty` | Faculty Facilitator | `faculty-dashboard.php` | Release activities, review submissions, approve student join requests |
| `institution` | Institution Representative | `institution-dashboard.php` | Manage faculty, invitations, joining codes and guardian authorisation for their institution |
| `admin` | AIraut Super Administrator | `admin-dashboard.php` | Platform-wide management, allocation and reporting |

Role-based permissions are stored in `permissions` / `role_permissions` (e.g. `faculty.submissions.review`, `institution.invitations.manage`, `admin.platform.manage`), and page access is enforced by `require_role()` in `auth/session.php`.

---

## Functionality

### Public site
- **Homepage** (`index.php`): hero, five core-skill cards (expandable), vision & mission, platform access band with the four role pathways, impact section. `index.html` is only a redirect to it.
- **Platform gateway** (`platform.html`): choose Student / Faculty / Institution / Admin.
- **Programme content pages** (`modules.html`, `module-detail.html`, `student-modules.html`): public marketing view of the programme's twelve-module curriculum (e.g. *Self & Strengths*, *Communication in Action*, *Leadership Through Action*, *AI & Responsible Future Readiness*, *Real-World Challenge Project*). The marketing list differs from the six seeded database modules — see caveats.

### Authentication & onboarding
- Unified sign-in page (`student-login.html`) with role selection, password visibility toggle and image CAPTCHA; `auth/login-config.php` tells the page whether Google sign-in is enabled and supplies the CSRF token.
- **Student self-registration** (`register.php` / `student-register.php`): email + password with mandatory **email verification** (`verify-email.php`, `resend-verification.php`), or **Continue with Google**.
- **Password reset** (`forgot-password.php`, `reset-password.php`) with hashed, expiring tokens.
- **Invitation-gated Faculty and Institution accounts** (`accept-invite.php`, `InvitationService`): institution/admin-issued, SHA-256 hashed, single-use, expiring tokens; works with both local password and Google.
- **Cohort joining codes** (`AIR-XXXX-XXXX`) with expiry, usage limits, usage tracking and revocation:
  - Students redeem a code (`student-join-cohort.php`) → creates a **pending join request** (not instant enrolment).
  - Faculty approve/reject requests (`faculty-join-requests.php`); capacity and cohort-duration are checked at approval.
  - Facilitators redeem a facilitator code (`faculty-join-cohort.php`) to be assigned to a cohort, and can generate student join links (`faculty-distribute-cohort.php`).
- Safe account policy: disabled/locked accounts are never auto-reactivated by an invitation or Google login; no silent role changes.

### Student
- **Dashboard** (`student-dashboard.php`): welcome, quick links, progress snapshot.
- **My Modules** (`student-modules.php`, `student-module.php`): modules for the active cohort's programme; only activities that faculty have *released* (assignment status `open`) are shown.
- **My Activities** (`student-activities.php`) and **Submit work** (`student-submit.php`, `submit-work.php`): written reflection plus optional file upload; a new attempt is allowed only after the latest one is marked `needs_revision`.
- **Feedback** (`student-feedback.php`) and **Progress** (`student-progress.php`): faculty comments, decisions and per-module progress.
- **AI Learning Companion**: Gemini-backed chat (via `api/v1/companion-chat.php`) — Socratic, age-appropriate, never writes assignment answers; prompts limited to 1,500 chars, e-mails/phone numbers are redacted before being sent, and a per-user daily quota (default 25) is reserved transactionally.
- Students without an active cohort enrolment are redirected to `student-join-cohort.php` (`require_student_cohort()`).

### Faculty facilitator
- **Dashboard** (`faculty-dashboard.php`) and **cohort view** (`faculty-cohort.php`, read-only joining codes for assigned cohorts).
- **Activities & Release** (`faculty-activities.php`): customise instructions/supplementary guidance and save as *assigned* or release as *open* (released instructions are then locked; only *published* activities can be released).
- **Submissions & Review** (`faculty-submissions.php`, `faculty-review-queue.php`, `faculty-review.php`): score, comment, **approve** or **request revision**; downloads of uploaded files are restricted to the assigned faculty.
- **Learner views** (`faculty-student.php`, `faculty-progress.php`, `faculty-completion.php`): per-student detail, participation/progress, and module completion recognition.

### Institution representative
- **Dashboard / overview / progress** (`institution-dashboard.php`, `institution-overview.php`, `institution-progress.php`): cohorts, participation and progress for the representative's own institution.
- **Cohort management** (`institution-cohort.php`): allocated cohorts are **read-only** (creation/editing is admin-only in the current workflow). The representative can assign/unassign faculty, update student enrolment status, issue/revoke invitations, generate/revoke joining codes (including facilitator-only links), and **record school-verified guardian authorisation** for minors.

### Administrator
- **Control centre** (`admin-dashboard.php`).
- **Institutions** (`admin-institutions.php`, `admin-institution-details.php`): directory, plus issuing representative invitations.
- **Programmes** (`admin-programmes.php`, `admin-programme-details.php`).
- **Cohorts** (`admin-cohorts.php`, `admin-cohort-details.php`): allocate a cohort to one or many institutions with per-institution capacity, start date, expiry date and extension permission.
- **Faculty & Students** (`admin-faculty.php`, `admin-students.php`, `admin-student-details.php`).
- **Monitoring** (`admin-monitoring.php`) — system-wide participation and activity.
- **Reports** (`admin-reports.php`): report generator across institutions/cohorts/programmes with **CSV export** (formula-injection escaped) and print-to-PDF.

### Privacy & consent
- `ConsentService` records **student privacy acknowledgement** and **guardian / institution authorisation** as *separate* rows in `consent_records` (policy version `v2.0-2026`). A student's checkbox alone cannot fabricate guardian consent.
- Both consents are enforced during onboarding (password and Google paths), before submitting work, and before AI companion use.
- `audit_logs` captures security-relevant actions via `AuditLogger`.

---

## Architecture

- **Page-controller style:** each root-level `*.php` file is a page that `require_once`s `auth/session.php` (session, CSRF, role guards, URL helpers) and `config/database.php` (a global `$conn` `mysqli` connection), enforces role access, handles its own `POST` actions, then renders HTML.
- **Service layer** (`src/Services`) holds business logic; **security primitives** (`src/Security`) hold CAPTCHA, rate limiting, storage and audit logging. `src/bootstrap.php` loads them all and provides `airaut_client_ip()`.
- **Config** (`config/app.php`): `airaut_config($key, $default)` resolves *environment variable → `config/production.php` → default*, and loads a `.env` file from up to three parent directories.
- **Sessions:** HttpOnly, SameSite=Lax, `Secure` on HTTPS, strict mode, 2-hour idle timeout, ID regeneration on login.
- **JSON API** under `api/v1/` for a mobile/other client — shares the same services; Bearer-token or session auth.

```
Browser ──► page.php ──► auth/session.php ──► src/bootstrap.php ──► Services / Security
                    └──► config/database.php (mysqli $conn) ──► MySQL / MariaDB
Mobile ───► api/v1/*.php ──► _bootstrap.php (Bearer or session+CSRF) ──► Services
```

### Services & security classes

| Class | Responsibility |
|---|---|
| `AuthService` | Local auth, student/faculty/institution registration, invitation acceptance, Google sign-in/linking, email verification, password reset, API tokens |
| `InvitationService` | Create / validate / revoke / list invitations (hashed single-use tokens) |
| `CohortCodeService` | Generate, revoke, list and redeem cohort codes; student join requests; facilitator codes |
| `ConsentService` | Record and query student privacy + guardian/institution consent |
| `InstitutionService` | Representative lookup, cohort listing, faculty assignment, enrolment status |
| `FacultyService` | Assign/release activities to cohorts |
| `StudentService` | Progress summary |
| `GeminiCompanionService` | Gemini calls, consent gate, daily quota, prompt redaction, logging |
| `MailerService` | SMTP/`mail()` sending; refuses insecure fallback in production |
| `ImageCaptcha` | Distorted PNG CAPTCHA, HMAC-protected session answer, 5-min expiry, 3-attempt lockout, single use |
| `CaptchaVerifier` | Cloudflare Turnstile verification (fails closed in production if unconfigured) |
| `RateLimiter` | DB-backed attempt tracking via `login_attempts` (default 5 failures / 15 min) |
| `StorageManager` | Private upload storage, extension + MIME allow-list, 10 MB limit, traversal/symlink rejection |
| `AuditLogger` | Writes to `audit_logs` |

---

## Project structure

```
AIRaut-main/
├── index.php / index.html          Public homepage (+ redirect)
├── platform.html, modules.html,    Public gateway & programme pages
│   module-detail.html, student-login.html, student-modules.html
├── register.php, student-register.php, accept-invite.php,
│   verify-email.php, resend-verification.php,
│   forgot-password.php, reset-password.php, logout.php          Account flows
├── student-*.php, submit-work.php  Student portal
├── faculty-*.php                   Faculty portal
├── institution-*.php               Institution portal
├── admin-*.php                     Admin portal
├── auth/                           login.php, session.php (helpers/guards), login-config.php,
│                                   csrf-token.php, captcha-image.php, google-login.php, google-callback.php
├── api/v1/                         _bootstrap.php, auth-token.php, companion-chat.php,
│                                   institution-cohorts.php, student-progress.php
├── src/
│   ├── bootstrap.php               Loads all classes
│   ├── Security/                   AuditLogger, CaptchaVerifier, ImageCaptcha, RateLimiter, StorageManager
│   └── Services/                   Auth, CohortCode, Consent, Faculty, GeminiCompanion,
│                                   Institution, Invitation, Mailer, Student
├── config/                         app.php (config loader), database.php, production.example.php,
│                                   .htaccess (deny all), .gitignore
├── database/airaut_v2_test.sql     Full schema + seed/demo data
├── assets/                         logo & images, css/ (design system + v7–v11 + homepage), js/homepage.js
├── uploads/submissions/            Legacy upload folder (web access denied)
├── style.css                       Base stylesheet
└── *.md / *.txt                    Release, security, deployment and version notes
```

~66 PHP files in total.

---

## Database

Defined in `database/airaut_v2_test.sql` (MySQL 8 / MariaDB 10.4, destructive: it **drops and recreates** tables). 30 tables:

| Area | Tables |
|---|---|
| Identity & access | `users`, `roles`, `permissions`, `role_permissions`, `user_roles`, `api_tokens`, `email_verification_tokens`, `password_reset_tokens`, `login_attempts` |
| Organisations | `institutions`, `institution_members`, `programmes`, `institution_programmes` |
| Cohorts | `classes` (a *cohort*), `student_enrollments`, `faculty_assignments`, `cohort_joining_codes`, `cohort_code_redemptions`, `cohort_join_requests`, `invitations` |
| Curriculum | `modules`, `activities`, `activity_assignments` |
| Learning data | `submissions`, `submission_feedback`, `progress_records` |
| Compliance & ops | `consent_records`, `audit_logs`, `notifications`, `ai_companion_logs` |

**Seed data:** 4 roles, 8 permissions, 5 demo users, 1 institution (*St. Xavier's Institute of Technology*), 1 programme (*Future Readiness Development Programme*), **6 modules** and **12 activities**, plus demo cohorts, joining codes and sample records.

**Domain model in brief:** *Programme* → has *Modules* → have *Activities*. An *Institution* is authorised for a programme and receives *Cohorts* (`classes`). Faculty are assigned to cohorts; students enrol (via approved join requests). Faculty create an *Activity Assignment* per cohort (assigned → open), students create *Submissions*, faculty attach *Feedback* and a decision (`approved` / `needs_revision`), which rolls up into *Progress*.

---

## REST API (v1)

Base path: `/api/v1/`. JSON in/out. Auth is either `Authorization: Bearer <token>` (stateless; token from `auth-token.php`, 30-day TTL) or the browser session — in which case state-changing methods need an `X-CSRF-Token` header.

| Endpoint | Method(s) | Roles | Description |
|---|---|---|---|
| `auth-token.php` | POST | any | Exchange `email`, `password`, `role`, `device_label` for a Bearer token (rate limited: 5 failures / 15 min) |
| `student-progress.php` | GET | student | Progress summary (requires active cohort enrolment) |
| `companion-chat.php` | POST | student, faculty | Ask the AI Learning Companion (`prompt`, optional `module_id`); needs consent + quota |
| `institution-cohorts.php` | GET | institution | List the institution's cohorts\* |

Response envelope: `{"status":"ok","data":{…}}` or `{"status":"error","code":"…","message":"…"}`.
Error codes include `unauthenticated`, `invalid_token`, `forbidden`, `csrf_failed`, `rate_limited`, `cohort_required`, `consent_required`, `quota_exceeded`, `not_configured`, `validation_error`.

\* Read-only: `POST`, `PUT` and `PATCH` return 403, because cohorts are created and edited by admins only.

---

## Security design

- **CSRF** tokens on all forms (`require_csrf_token()`) and on session-authenticated API writes (`X-CSRF-Token`).
- **Passwords** hashed with `password_hash()`; all tokens (invitation, email verification, reset, API) stored hashed, single-use / expiring.
- **Google OIDC hardening:** PKCE `S256`, `state`, `nonce`, `aud` / `iss` / `exp` / `email_verified` checks, no automatic role or institution escalation.
- **Rate limiting** on login, API login, resend-verification and CAPTCHA-protected flows; CAPTCHA lockout after 3 wrong guesses.
- **Prepared statements** (`mysqli`) throughout; output escaping in pages.
- **Uploads:** private storage outside the web root, 10 MB cap, allow-list (`pdf, doc, docx, ppt, pptx, xls, xlsx, jpg, jpeg, png, zip`) with MIME sniffing, traversal/symlink rejection, faculty-authorised download.
- **Headers/Apache:** `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`; directory listing off; `.sql`, `.md`, `.log`, `.env*` etc. denied; `config/`, `src/`, `database/` and `uploads/submissions/` denied.
- **Production fail-closed:** no `mail()` fallback without SMTP; Turnstile misconfiguration blocks; mail logging never records tokens or bodies.
- **Minor-privacy controls:** separate student/guardian consent, school-verified guardian attestation, PII redaction before AI calls.
- **CSV export** escapes leading `= + - @`.

The full list is in [SECURITY_REPORT.md](SECURITY_REPORT.md), which also states that technical consent recording does **not** by itself certify DPDP / COPPA / GDPR compliance.

---

## Configuration

Values are read from environment variables / a `.env` file first, then from `config/production.php` (copy `config/production.example.php`). Never commit real secrets.

| Key | Env var | Purpose |
|---|---|---|
| `app_env` | `APP_ENV` | `production` enables fail-closed behaviour |
| `app_url` | `APP_URL` | Absolute base URL used in emails/OAuth |
| `app_key` | `APP_KEY` | 64-char random hex (CAPTCHA HMAC etc.) |
| `host`, `dbname`, `username`, `password` | `AIRAUT_DB_HOST/NAME/USER/PASSWORD` | Database connection (on `localhost` with nothing set, falls back to `root`@`127.0.0.1`, DB `airaut_dev`) |
| `upload_dir` | `AIRAUT_UPLOAD_DIR` | Private upload directory outside web root |
| `google_client_id/secret/redirect_uri` | `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI` | Google sign-in (hidden if blank) |
| `captcha_provider`, `turnstile_site_key/secret_key` | `CAPTCHA_PROVIDER`, `TURNSTILE_*` | Optional Cloudflare Turnstile |
| `mail_from_address/name`, `smtp_host/port/user/password/encryption` | `MAIL_FROM_*`, `SMTP_*` | Outgoing email |
| `gemini_api_key`, `gemini_model`, `gemini_daily_user_limit` | `GEMINI_API_KEY`, `GEMINI_MODEL`, `GEMINI_DAILY_USER_LIMIT` | AI companion (default model `gemini-2.5-flash`, 25 msgs/user/day) |

Example `.env`:

```ini
APP_ENV=development
APP_URL=http://localhost/airaut
AIRAUT_DB_HOST=127.0.0.1
AIRAUT_DB_NAME=airaut_dev
AIRAUT_DB_USER=root
AIRAUT_DB_PASSWORD=
```

---

## Setup — local (XAMPP)

1. Install XAMPP with **PHP 8.2** and enable `curl`, `gd`, `mbstring`, `fileinfo`, `openssl`, `mysqli`.
2. Copy the project into `C:\xampp\htdocs\airaut` and start **Apache** and **MySQL**.
3. Create a database (e.g. `airaut_dev`) in phpMyAdmin and import `database/airaut_v2_test.sql`.
4. Add a `.env` (see above) or `config/production.php`. On `localhost` with no DB values set, the app defaults to `root` / no password / `airaut_dev`.
5. Open `http://localhost/airaut/` and sign in at `student-login.html` with a [demo account](#demo-accounts).
6. Optional: set `GOOGLE_*`, `GEMINI_API_KEY`, SMTP values to exercise Google login, the AI companion and email flows.

## Deployment — Hostinger

1. Upload the project into `public_html`.
2. Create `config/production.php` from `config/production.example.php` with **new** credentials, `app_env => production`, a random `app_key`, SMTP settings and, if used, Google/Turnstile/Gemini keys.
3. Set `upload_dir` to a directory **outside** `public_html` (e.g. `/home/<account>/airaut_private_storage/submissions`) and make it writable.
4. Import the SQL into the production database via phpMyAdmin → Import. **Remove or change the demo accounts before going live.**
5. Smoke-test each role end-to-end before opening it to users.

---

## Demo accounts

Created by the seed SQL; all share the password documented in `database/airaut_v2_test.sql` and `DEPLOYMENT-README.txt`. **Change or delete these before any public deployment.**

| Role | Email |
|---|---|
| Super Admin | `admin@aishwaryaraut.in` |
| Institution Representative | `institution@aishwaryaraut.in` |
| Faculty Facilitator | `facilitator@aishwaryaraut.in` |
| Student (enrolled) | `student.active@aishwaryaraut.in` |
| Student (pending) | `student.pending@aishwaryaraut.in` |

---

## Known gaps & caveats

Observed while studying the code and documentation:

1. **Change the database password before going live.** Use new credentials in production, and keep them in `.env` or `config/production.php`, never in git.
2. **`config/production.php` is empty (0 bytes)** and `.env` is absent — the app will not connect to a DB on a non-localhost host until configured.
3. **Curriculum mismatch.** The public `modules.html` describes twelve modules; the database seeds six modules (twelve activities), and per `V6-IMPLEMENTATION-NOTES.txt` activity content is placeholder until finalised.
4. **Duplicate/legacy assets.** The unused duplicate `style-admin-topbar-fixed.css` was removed; several versioned CSS layers (v7–v11) are stacked on top of each other; `uploads/submissions/` is a legacy path since uploads now go to private storage.
5. **Only partly verified.** The main workflows were tested locally on PHP 8.2 and MariaDB 10.4. Real Google sign-in, real SMTP delivery, Turnstile, Gemini replies and the Hostinger setup have not been tested.
6. **Content/legal items before launch:** replace the generated hero image with an authentic photo, verify impact figures, obtain consent for student imagery, and have counsel review the privacy/guardian policy (`v2.0-2026`) against applicable law (India DPDP Act, COPPA, GDPR).

---

## Other documentation in the repo

| File | Contents |
|---|---|
| [CHANGELOG.md](CHANGELOG.md) | Release history (dual student auth, image CAPTCHA, joining codes, cohort workflow alignment) |
| [SECURITY_REPORT.md](SECURITY_REPORT.md) | Fixed vulnerabilities and remaining legal/operational considerations |
| [BACKEND_REPAIR_STATUS.md](BACKEND_REPAIR_STATUS.md) | V2 consolidation and verification status |
| [UPDATED_ARCHITECTURE_AND_MYSQL_SETUP.md](UPDATED_ARCHITECTURE_AND_MYSQL_SETUP.md) | Single-file database import notes |
| [DEPLOYMENT-README.txt](DEPLOYMENT-README.txt) | Hostinger / XAMPP deployment steps |
| `HOMEPAGE-TEST-NOTES.txt`, `V6`–`V10-*.txt` | Per-iteration notes on the homepage, student/faculty release flow and the CSS design layers |
