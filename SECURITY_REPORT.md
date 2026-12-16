# AIraut V2 — Security Report

## Fixed Vulnerabilities
1. **Google OAuth Student Consent Bypass (Critical):** Closed the gap where Google OAuth invitation acceptance activated a student account without recording consent. Both email/password and Google OAuth student onboarding now require explicit session-bound student privacy acknowledgement and parent/guardian (or school-verified) authorization before account creation/activation.
2. **Minor Students & Guardian Authorization Separation (High):** `ConsentService` tracks `student_privacy_acknowledgement` and `guardian_institution_authorization` separately in `consent_records` (`policy_version = 'v2.0-2026'`), preventing a student checkbox alone from fabricating guardian authorization while allowing Institution Representatives to record verified school-held guardian consent.
3. **Google OIDC Nonce Replay Protection (High):** `auth/google-login.php` and `auth/google-callback.php` now generate, persist in session, and validate via `hash_equals()` a cryptographic OIDC `nonce` alongside `state`, PKCE `S256`, `aud`, `iss`, `exp`, and `email_verified`.
4. **API Session CSRF Protection (High):** `api/v1/_bootstrap.php` enforces `X-CSRF-Token` validation on all session-authenticated state-changing HTTP methods (`POST`, `PUT`, `PATCH`, `DELETE`) while keeping `Bearer` token authentication stateless.
5. **Private File Storage Outside Web Document Root (High):** `src/Security/StorageManager.php` resolves storage outside `DOCUMENT_ROOT` / `public_html`, rejects symlinked paths inside the web root, validates extensions + MIME types, and restricts downloads to assigned faculty (`faculty-review.php`).
6. **Production SMTP & CAPTCHA Fail-Closed Guarantees (High):** `MailerService` refuses native `mail()` fallback when `APP_ENV=production` and avoids logging sensitive tokens/URLs; `CaptchaVerifier` fails closed in production when Turnstile keys are missing.
7. **Safe Account Reactivation & Role Integrity (High):** `AuthService` refuses automatic reactivation of `disabled`/`locked` accounts via invitations or Google OAuth and blocks silent role reassignment.
8. **Hardcoded Credentials Removed & CSV Injection Escaped (Critical/Medium):** Removed plaintext DB credential files (`config/production.php`, `database/config.local.php`) and escaped leading `=`, `+`, `-`, `@` formula characters in `admin-reports.php`.

## Remaining Legal, Institutional & Operational Considerations
- **Legal / Regulatory Review:** Implementing technical consent and guardian-authorization recording (`consent_records`) does **not** by itself certify compliance with India's Digital Personal Data Protection (DPDP) Act, COPPA, or GDPR. AIraut's legal counsel and partner schools must review the policy text (`v2.0-2026`) and offline guardian verification procedures prior to school rollout.
- **Credential Rotation:** Rotate any database password previously used in older archives before production cutover.
