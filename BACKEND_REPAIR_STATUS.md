# AIraut V2 — Release-Readiness & Backend Repair Status

## Summary of V2 Consolidation
- **Stylesheet & Asset Restoration:** Restored `style.css` and aligned all portal pages to `assets/css/airaut-experience-v11.css` (removing dead references to a non-existent `v12` stylesheet while preserving the public homepage `index.php` and `assets/css/homepage.css`).
- **Authentication, Google OIDC & Invitations:**
  - Enforced institution-issued invitations (`InvitationService`) with SHA-256 hashed, single-use, expiring tokens.
  - Hardened Google OAuth 2.0 / OpenID Connect (`auth/google-login.php`, `auth/google-callback.php`) with PKCE (`S256`), `state`, cryptographic OIDC `nonce` validation, audience/issuer/expiry/verified-email checks, and strict invite/existing-account gating.
  - Enforced safe account-reactivation policy: disabled or locked accounts are never auto-activated by an invitation or Google OAuth.
- **Minor Student Privacy & Guardian Authorization (`ConsentService`):**
  - Separated `student_privacy_acknowledgement` from `guardian_institution_authorization` in `consent_records` (`policy_version = 'v2.0-2026'`).
  - Enforced both records across **both** email/password and Google OAuth invitation onboarding (`accept-invite.php`, `AuthService`), student reflection/file submissions (`student-submit.php`, `submit-work.php`), and AI companion access (`GeminiCompanionService`).
  - Added school-verified guardian authorization attestation in `institution-cohort.php` without fabricating consent.
- **API CSRF & Private File Storage:**
  - Enforced `X-CSRF-Token` validation (`api/v1/_bootstrap.php`) on browser-session authenticated `POST`/`PUT`/`PATCH`/`DELETE` API calls while preserving stateless `Authorization: Bearer` mobile authentication.
  - Enforced private upload storage outside `DOCUMENT_ROOT` / `public_html` (`src/Security/StorageManager.php`) with symlink/traversal rejection and faculty-authorized downloads (`faculty-review.php`).
- **Production SMTP & Fail-Closed CAPTCHA:**
  - Updated `MailerService` to require explicit authenticated SMTP in `APP_ENV=production` (no silent `mail()` fallback in production) and never log tokens, passwords, or email contents.
  - Updated `CaptchaVerifier` to fail closed in `APP_ENV=production` if Turnstile keys are missing.

## Verification Status
- **Static & Structural Checks Executed:** PHP delimiter/include-path verification across all 66 PHP files, asset/link resolution audit, secret hygiene scan, SQLite DDL/DML compatibility checks, and ZIP CRC verification.
- **Not Executed in Build Environment:** Live PHP 8.2 / MariaDB 10.4 runtime execution on XAMPP, browser UI testing, live Google OAuth callback, live Turnstile verification, and live SMTP/Gemini network calls.
