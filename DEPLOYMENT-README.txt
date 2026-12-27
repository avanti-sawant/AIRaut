AIraut V2 — HOSTINGER & LOCAL XAMPP DEPLOYMENT README
=====================================================

1. PROJECT EXTRACTION
- Copy the project files into your web root (e.g., public_html on Hostinger, or C:\xampp\htdocs\airaut-v2 locally).
- Make sure your Hostinger config/production.php (or .env) uses:
  'host' => 'nl-srv-web1017.main-hosting.eu'

2. SINGLE-FILE DATABASE IMPORT (STRUCTURE + DATA)
- Open phpMyAdmin, select your database (u544072317_airaut_v2_test), go to the Import tab, and import the single SQL file:
  database/airaut_v2_test.sql
- This single file creates all 30 tables (including Migrations 007 & 008) and populates all roles, permissions, demo accounts, institution, programme, 6 modules, 12 activities, cohorts, joining codes, and sample records.
- After importing, delete the database folder from the live server. It contains the demo accounts and is not needed to run the site.

3. PRE-POPULATED DEMO ACCOUNTS (Password for all: Test@12345)
- Super Admin:  admin@aishwaryaraut.in
- Institution:  institution@aishwaryaraut.in
- Facilitator:  facilitator@aishwaryaraut.in
- Student (Active):  student.active@aishwaryaraut.in
- Student (Pending): student.pending@aishwaryaraut.in
