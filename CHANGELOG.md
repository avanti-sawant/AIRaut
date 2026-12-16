# AIraut V2 — Changelog

## Authentication, Image CAPTCHA & Cohort Joining Code Release
- **Dual Student Authentication (`student-login.html`, `student-register.php`, `auth/google-login.php`, `auth/google-callback.php`, `AuthService.php`):**
  - Implemented self-service Student registration & sign-in via **Continue with Google** (OIDC `sub`, `state`, `nonce`, PKCE `S256`, safe email account linking, uniqueness enforcement, zero automatic role/institution escalation) and **Continue with Email** (`password_hash()`, mandatory email verification via `verify-email.php`, rate-limited `resend-verification.php`, and `forgot-password.php` / `reset-password.php`).
- **Self-Contained Distorted Image-Based Text CAPTCHA (`src/Security/ImageCaptcha.php`, `auth/captcha-image.php`):**
  - Replaced external checkbox CAPTCHA with a server-side distorted alphanumeric PNG image generator featuring wave distortion, background interference lines/arcs/dots, refresh button, 5-minute expiry, 3-attempt lockout, HMAC session storage (never exposing plaintext answers to the browser), and single-use invalidation.
- **Institution & Cohort Joining Code Onboarding (`src/Services/CohortCodeService.php`, `institution-cohort.php`, `faculty-cohort.php`, `student-join-cohort.php`, Migration `006`):**
  - Institution Representatives create cohorts and generate cryptographically random `AIR-XXXX-XXXX` joining codes per cohort with configurable expiry dates, usage limits, usage tracking, and revocation.
  - Faculty view active joining codes for their assigned cohorts in read-only mode to distribute to students.
  - Authenticated students redeem a joining code on `student-join-cohort.php` (with CAPTCHA, rate limiting, and privacy/guardian consent recording) to enroll transactionally into the cohort.
- **Reconciled Staff/Faculty Invitations (`accept-invite.php`, `InvitationService.php`):**
  - Retained institution-issued token invitations for Faculty and staff onboarding alongside the new student cohort joining-code flow.


## Archive repair pass — cohort authentication package
- Corrected malformed string quoting in `src/Security/ImageCaptcha.php` so the SVG fallback parses under PHP 8.2.
- Aligned invitation acceptance with the displayed image-based CAPTCHA: both local-password and Google invitation actions now verify the server-side `accept_invite` challenge and share rate limiting.
- Added a refresh control for the invitation CAPTCHA.
- Updated deployment documentation to name the actual archive, include migration 006 in the prescribed order, document required PHP extensions, and prohibit rollback scripts during initial setup.
- Full-project PHP syntax validation is recorded in the accompanying repair report.

## 2026-11-30 — Role-based cohort workflow alignment
- Admin cohort allocation now supports multiple selected institutions with per-institution capacity, start date, expiry date, and extension permission.
- Added Admin-issued institution representative invitation from the Institution Directory.
- Institution cohort creation and cohort edits are disabled; allocated cohorts are read-only and institution representatives can issue facilitator-only links.
- Added facilitator code redemption/assignment and a faculty-only student join-link generator.
- Student join codes now create pending join requests rather than enrolling students directly. Added faculty approval/rejection queue with capacity and cohort-duration checks at approval.
- Added login CAPTCHA, password visibility toggles, and Google OAuth visibility for all selected roles. New Faculty/Institution accounts remain invitation-gated.
- Added migration 008 and workflow deployment notes. Existing six modules and activity functionality were retained; landing page and theme stylesheets were not changed.
