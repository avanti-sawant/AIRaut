# AIraut V2 — Updated Cohort Governance & Single-File MySQL Setup

## Single-File Database Import (`database/airaut_v2_complete.sql`)

This package includes **one unified SQL file** (`database/airaut_v2_complete.sql`) containing both the complete 30-table schema (including Migrations `007` and `008`) and pre-populated seed data:

1. Open **phpMyAdmin** and select your database (`u544072317_airaut_v2_test`).
2. Click **Import**, choose `database/airaut_v2_complete.sql`, and click **Go**.
3. Log in on `student-login.html` with any of the pre-populated accounts (password `Test@12345` for all):
   - **Admin:** `admin@aishwaryaraut.in`
   - **Institution:** `institution@aishwaryaraut.in`
   - **Faculty Facilitator:** `facilitator@aishwaryaraut.in`
   - **Approved Student:** `student.active@aishwaryaraut.in`
   - **Pending Student:** `student.pending@aishwaryaraut.in`
