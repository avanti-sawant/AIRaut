-- ============================================================================
-- AIraut V2 — Complete Single-File Database Schema & Seed Data
-- Compatible with MySQL 8.0+ / MariaDB 10.4+ (Hostinger phpMyAdmin)
-- Merges: airaut_v2_schema.sql + Migrations 007 & 008 + Roles/Permissions + Demo Data
-- Password for ALL pre-populated test accounts: Test@12345
-- ============================================================================

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "+00:00";
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- Drop legacy prototype tables if present
DROP TABLE IF EXISTS `auth_rate_limits`;
DROP TABLE IF EXISTS `privacy_vault_entries`;
DROP TABLE IF EXISTS `student_activity_progress`;
DROP TABLE IF EXISTS `cohort_access`;
DROP TABLE IF EXISTS `invitation_tokens`;
DROP TABLE IF EXISTS `competency_modules`;
DROP TABLE IF EXISTS `cohorts`;

-- Drop AIraut V2 tables if present (clean reset)
DROP TABLE IF EXISTS `cohort_join_requests`;
DROP TABLE IF EXISTS `cohort_code_redemptions`;
DROP TABLE IF EXISTS `cohort_joining_codes`;
DROP TABLE IF EXISTS `ai_companion_logs`;
DROP TABLE IF EXISTS `notifications`;
DROP TABLE IF EXISTS `audit_logs`;
DROP TABLE IF EXISTS `api_tokens`;
DROP TABLE IF EXISTS `login_attempts`;
DROP TABLE IF EXISTS `password_reset_tokens`;
DROP TABLE IF EXISTS `email_verification_tokens`;
DROP TABLE IF EXISTS `invitations`;
DROP TABLE IF EXISTS `consent_records`;
DROP TABLE IF EXISTS `progress_records`;
DROP TABLE IF EXISTS `submission_feedback`;
DROP TABLE IF EXISTS `submissions`;
DROP TABLE IF EXISTS `activity_assignments`;
DROP TABLE IF EXISTS `activities`;
DROP TABLE IF EXISTS `modules`;
DROP TABLE IF EXISTS `faculty_assignments`;
DROP TABLE IF EXISTS `student_enrollments`;
DROP TABLE IF EXISTS `classes`;
DROP TABLE IF EXISTS `institution_programmes`;
DROP TABLE IF EXISTS `programmes`;
DROP TABLE IF EXISTS `institution_members`;
DROP TABLE IF EXISTS `institutions`;
DROP TABLE IF EXISTS `user_roles`;
DROP TABLE IF EXISTS `role_permissions`;
DROP TABLE IF EXISTS `permissions`;
DROP TABLE IF EXISTS `roles`;
DROP TABLE IF EXISTS `users`;

-- ============================================================================
-- 1. CORE IDENTITY & RBAC TABLES
-- ============================================================================

CREATE TABLE `users` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `full_name` varchar(160) NOT NULL,
  `email` varchar(254) DEFAULT NULL,
  `username` varchar(80) DEFAULT NULL,
  `password_hash` varchar(255) DEFAULT NULL,
  `status` enum('pending','active','disabled','locked') NOT NULL DEFAULT 'pending',
  `email_verified_at` datetime DEFAULT NULL,
  `google_sub` varchar(128) DEFAULT NULL,
  `auth_provider` enum('local','google','both') NOT NULL DEFAULT 'local',
  `last_login_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_email` (`email`),
  UNIQUE KEY `uq_users_username` (`username`),
  UNIQUE KEY `uq_users_google_sub` (`google_sub`),
  KEY `idx_users_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `roles` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` varchar(40) NOT NULL,
  `name` varchar(100) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_roles_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `permissions` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` varchar(100) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_permissions_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `role_permissions` (
  `role_id` bigint(20) UNSIGNED NOT NULL,
  `permission_id` bigint(20) UNSIGNED NOT NULL,
  PRIMARY KEY (`role_id`, `permission_id`),
  KEY `fk_rp_permission` (`permission_id`),
  CONSTRAINT `fk_rp_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_rp_permission` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `user_roles` (
  `user_id` bigint(20) UNSIGNED NOT NULL,
  `role_id` bigint(20) UNSIGNED NOT NULL,
  `assigned_by` bigint(20) UNSIGNED DEFAULT NULL,
  `assigned_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`user_id`, `role_id`),
  KEY `idx_user_roles_role` (`role_id`),
  KEY `fk_ur_assigner` (`assigned_by`),
  CONSTRAINT `fk_ur_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_ur_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_ur_assigner` FOREIGN KEY (`assigned_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 2. INSTITUTIONS, PROGRAMMES & COHORTS (WITH MIGRATION 007 CONTROLS)
-- ============================================================================

CREATE TABLE `institutions` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` varchar(200) NOT NULL,
  `institution_type` enum('school','college','other') NOT NULL DEFAULT 'school',
  `code` varchar(60) DEFAULT NULL,
  `contact_name` varchar(160) DEFAULT NULL,
  `contact_email` varchar(254) DEFAULT NULL,
  `status` enum('pending','active','inactive') NOT NULL DEFAULT 'pending',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_institutions_code` (`code`),
  KEY `idx_institutions_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `institution_members` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `institution_id` bigint(20) UNSIGNED NOT NULL,
  `user_id` bigint(20) UNSIGNED NOT NULL,
  `membership_role` enum('representative','faculty','student','other') NOT NULL,
  `status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_institution_member` (`institution_id`, `user_id`, `membership_role`),
  KEY `idx_members_user_status` (`user_id`, `status`),
  CONSTRAINT `fk_im_institution` FOREIGN KEY (`institution_id`) REFERENCES `institutions` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_im_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `programmes` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` varchar(180) NOT NULL,
  `description` text DEFAULT NULL,
  `status` enum('draft','active','archived') NOT NULL DEFAULT 'draft',
  `created_by` bigint(20) UNSIGNED DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_programmes_status` (`status`),
  KEY `fk_programmes_creator` (`created_by`),
  CONSTRAINT `fk_programmes_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `institution_programmes` (
  `institution_id` bigint(20) UNSIGNED NOT NULL,
  `programme_id` bigint(20) UNSIGNED NOT NULL,
  `start_date` date DEFAULT NULL,
  `end_date` date DEFAULT NULL,
  `status` enum('planned','active','completed','paused') NOT NULL DEFAULT 'planned',
  PRIMARY KEY (`institution_id`, `programme_id`),
  KEY `fk_ip_programme` (`programme_id`),
  CONSTRAINT `fk_ip_institution` FOREIGN KEY (`institution_id`) REFERENCES `institutions` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_ip_programme` FOREIGN KEY (`programme_id`) REFERENCES `programmes` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `classes` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `institution_id` bigint(20) UNSIGNED NOT NULL,
  `programme_id` bigint(20) UNSIGNED DEFAULT NULL,
  `name` varchar(120) NOT NULL,
  `academic_year` varchar(20) DEFAULT NULL,
  `cohort_label` varchar(100) DEFAULT NULL,
  `max_students` int(10) UNSIGNED DEFAULT NULL,
  `start_date` date DEFAULT NULL,
  `end_date` date DEFAULT NULL,
  `can_extend` tinyint(1) NOT NULL DEFAULT 0,
  `extended_until` date DEFAULT NULL,
  `extension_notes` varchar(255) DEFAULT NULL,
  `created_by_admin_id` bigint(20) UNSIGNED DEFAULT NULL,
  `status` enum('active','inactive','completed') NOT NULL DEFAULT 'active',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_classes_institution_status` (`institution_id`, `status`),
  KEY `idx_classes_programme` (`programme_id`),
  KEY `idx_classes_admin_creator` (`created_by_admin_id`),
  CONSTRAINT `fk_classes_institution` FOREIGN KEY (`institution_id`) REFERENCES `institutions` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_classes_programme` FOREIGN KEY (`programme_id`) REFERENCES `programmes` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `student_enrollments` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` bigint(20) UNSIGNED NOT NULL,
  `student_user_id` bigint(20) UNSIGNED NOT NULL,
  `enrolled_at` datetime NOT NULL DEFAULT current_timestamp(),
  `status` enum('active','completed','withdrawn') NOT NULL DEFAULT 'active',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_student_class_enrollment` (`class_id`, `student_user_id`),
  KEY `idx_enrollments_student_status` (`student_user_id`, `status`),
  CONSTRAINT `fk_enrollments_class` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_enrollments_student` FOREIGN KEY (`student_user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `faculty_assignments` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` bigint(20) UNSIGNED NOT NULL,
  `faculty_user_id` bigint(20) UNSIGNED NOT NULL,
  `assigned_at` datetime NOT NULL DEFAULT current_timestamp(),
  `status` enum('active','inactive') NOT NULL DEFAULT 'active',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_faculty_class_assignment` (`class_id`, `faculty_user_id`),
  KEY `idx_faculty_assignments_user_status` (`faculty_user_id`, `status`),
  CONSTRAINT `fk_fa_class` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_fa_user` FOREIGN KEY (`faculty_user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 3. MODULES, ACTIVITIES, SUBMISSIONS & PROGRESS
-- ============================================================================

CREATE TABLE `modules` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `programme_id` bigint(20) UNSIGNED NOT NULL,
  `module_number` tinyint(4) NOT NULL,
  `title` varchar(150) NOT NULL,
  `description` text DEFAULT NULL,
  `status` enum('draft','published','archived') NOT NULL DEFAULT 'draft',
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_modules_programme_number` (`programme_id`, `module_number`),
  CONSTRAINT `fk_modules_programme` FOREIGN KEY (`programme_id`) REFERENCES `programmes` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `activities` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `module_id` int(11) DEFAULT NULL,
  `activity_number` tinyint(4) DEFAULT NULL,
  `title` varchar(200) NOT NULL,
  `objective` text DEFAULT NULL,
  `instructions` text NOT NULL,
  `materials` text DEFAULT NULL,
  `suggested_duration_minutes` smallint(5) UNSIGNED DEFAULT NULL,
  `reflection_prompts` text DEFAULT NULL,
  `activity_type` enum('reflection','teamwork','communication','leadership','problem_solving','other') NOT NULL DEFAULT 'other',
  `max_score` decimal(7,2) DEFAULT NULL,
  `created_by` bigint(20) UNSIGNED NOT NULL,
  `status` enum('draft','published','archived') NOT NULL DEFAULT 'draft',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_activities_module_number` (`module_id`, `activity_number`),
  KEY `idx_activities_status` (`status`),
  KEY `idx_activities_creator` (`created_by`),
  CONSTRAINT `fk_activities_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_activities_module` FOREIGN KEY (`module_id`) REFERENCES `modules` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `activity_assignments` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `activity_id` bigint(20) UNSIGNED NOT NULL,
  `class_id` bigint(20) UNSIGNED NOT NULL,
  `assigned_by` bigint(20) UNSIGNED NOT NULL,
  `assigned_at` datetime NOT NULL DEFAULT current_timestamp(),
  `due_at` datetime DEFAULT NULL,
  `custom_instructions` longtext DEFAULT NULL,
  `supplementary_guidance` longtext DEFAULT NULL,
  `released_at` datetime DEFAULT NULL,
  `status` enum('assigned','open','closed','cancelled') NOT NULL DEFAULT 'assigned',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_activity_class` (`activity_id`, `class_id`),
  KEY `idx_assignments_class_status_due` (`class_id`, `status`, `due_at`),
  KEY `idx_assignments_activity` (`activity_id`),
  KEY `fk_aa_assigner` (`assigned_by`),
  CONSTRAINT `fk_aa_activity` FOREIGN KEY (`activity_id`) REFERENCES `activities` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_aa_assigner` FOREIGN KEY (`assigned_by`) REFERENCES `users` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_aa_class` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `submissions` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `assignment_id` bigint(20) UNSIGNED NOT NULL,
  `student_user_id` bigint(20) UNSIGNED NOT NULL,
  `reflection_text` text NOT NULL,
  `file_reference` varchar(500) DEFAULT NULL,
  `status` enum('draft','submitted','needs_revision','resubmitted','reviewed') NOT NULL DEFAULT 'submitted',
  `faculty_decision` enum('pending','approved','needs_revision') NOT NULL DEFAULT 'pending',
  `submitted_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_submissions_assignment_status` (`assignment_id`, `status`),
  KEY `idx_submissions_student_date` (`student_user_id`, `submitted_at`),
  KEY `idx_submissions_faculty_decision` (`faculty_decision`),
  KEY `idx_submissions_assignment_student_id` (`assignment_id`, `student_user_id`, `id`),
  CONSTRAINT `fk_submissions_assignment` FOREIGN KEY (`assignment_id`) REFERENCES `activity_assignments` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_submissions_student` FOREIGN KEY (`student_user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `submission_feedback` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `submission_id` bigint(20) UNSIGNED NOT NULL,
  `reviewer_user_id` bigint(20) UNSIGNED NOT NULL,
  `grade_label` varchar(80) DEFAULT NULL,
  `score` decimal(7,2) DEFAULT NULL,
  `observation` text NOT NULL,
  `feedback_text` text DEFAULT NULL,
  `status` enum('draft','published','superseded') NOT NULL DEFAULT 'draft',
  `reviewed_at` datetime DEFAULT NULL,
  `published_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_feedback_submission` (`submission_id`),
  KEY `idx_feedback_submission_status` (`submission_id`, `status`),
  KEY `idx_feedback_reviewer_date` (`reviewer_user_id`, `created_at`),
  CONSTRAINT `fk_feedback_reviewer` FOREIGN KEY (`reviewer_user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_feedback_submission` FOREIGN KEY (`submission_id`) REFERENCES `submissions` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `progress_records` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `student_user_id` bigint(20) UNSIGNED NOT NULL,
  `assignment_id` bigint(20) UNSIGNED NOT NULL,
  `completion_status` enum('not_started','in_progress','submitted','completed','needs_revision') NOT NULL DEFAULT 'not_started',
  `completed_at` datetime DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_progress_student_assignment` (`student_user_id`, `assignment_id`),
  KEY `idx_progress_assignment_status` (`assignment_id`, `completion_status`),
  KEY `idx_progress_student_updated` (`student_user_id`, `updated_at`),
  CONSTRAINT `fk_progress_assignment` FOREIGN KEY (`assignment_id`) REFERENCES `activity_assignments` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_progress_student` FOREIGN KEY (`student_user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 4. CONSENT, INVITATIONS, SECURITY, AUDIT & COHORT JOINING WORKFLOW
-- ============================================================================

CREATE TABLE `consent_records` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) UNSIGNED NOT NULL,
  `institution_id` bigint(20) UNSIGNED DEFAULT NULL,
  `consent_type` varchar(100) NOT NULL,
  `policy_version` varchar(60) NOT NULL,
  `status` enum('granted','withdrawn','not_required') NOT NULL,
  `recorded_at` datetime NOT NULL DEFAULT current_timestamp(),
  `withdrawn_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_consent_user_type` (`user_id`, `consent_type`),
  KEY `idx_consent_institution` (`institution_id`),
  CONSTRAINT `fk_consent_institution` FOREIGN KEY (`institution_id`) REFERENCES `institutions` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_consent_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `invitations` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `institution_id` bigint(20) UNSIGNED NOT NULL,
  `class_id` bigint(20) UNSIGNED DEFAULT NULL,
  `email` varchar(254) NOT NULL,
  `full_name` varchar(160) DEFAULT NULL,
  `target_role` enum('student','faculty','institution') NOT NULL,
  `guardian_auth_attested` tinyint(1) NOT NULL DEFAULT 0,
  `token_hash` char(64) NOT NULL,
  `invited_by_user_id` bigint(20) UNSIGNED NOT NULL,
  `status` enum('pending','accepted','expired','revoked') NOT NULL DEFAULT 'pending',
  `expires_at` datetime NOT NULL,
  `accepted_at` datetime DEFAULT NULL,
  `accepted_user_id` bigint(20) UNSIGNED DEFAULT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_invitations_token_hash` (`token_hash`),
  KEY `idx_invitations_inst_status` (`institution_id`, `status`, `created_at`),
  KEY `idx_invitations_email_status` (`email`, `status`),
  KEY `idx_invitations_class` (`class_id`),
  KEY `fk_invitations_inviter` (`invited_by_user_id`),
  KEY `fk_invitations_accepted_user` (`accepted_user_id`),
  CONSTRAINT `fk_invitations_institution` FOREIGN KEY (`institution_id`) REFERENCES `institutions` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_invitations_class` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_invitations_inviter` FOREIGN KEY (`invited_by_user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_invitations_accepted_user` FOREIGN KEY (`accepted_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `email_verification_tokens` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) UNSIGNED NOT NULL,
  `token_hash` char(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_email_verify_token_hash` (`token_hash`),
  KEY `idx_email_verify_user_expiry` (`user_id`, `expires_at`),
  CONSTRAINT `fk_email_verify_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `password_reset_tokens` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) UNSIGNED NOT NULL,
  `token_hash` char(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_reset_token_hash` (`token_hash`),
  KEY `idx_reset_user_expiry` (`user_id`, `expires_at`),
  CONSTRAINT `fk_reset_tokens_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `login_attempts` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `identifier_hash` char(64) NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `endpoint` varchar(60) NOT NULL DEFAULT 'login',
  `attempted_at` datetime NOT NULL DEFAULT current_timestamp(),
  `succeeded` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_attempts_ip_endpoint_time` (`ip_address`, `endpoint`, `attempted_at`),
  KEY `idx_attempts_id_endpoint_time` (`identifier_hash`, `endpoint`, `attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `api_tokens` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) UNSIGNED NOT NULL,
  `token_hash` char(64) NOT NULL,
  `device_label` varchar(120) DEFAULT NULL,
  `scopes` varchar(255) NOT NULL DEFAULT 'read,write',
  `last_used_at` datetime DEFAULT NULL,
  `expires_at` datetime NOT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_api_tokens_hash` (`token_hash`),
  KEY `idx_api_tokens_user_expiry` (`user_id`, `expires_at`),
  CONSTRAINT `fk_api_tokens_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `audit_logs` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `actor_user_id` bigint(20) UNSIGNED DEFAULT NULL,
  `institution_id` bigint(20) UNSIGNED DEFAULT NULL,
  `action` varchar(100) NOT NULL,
  `entity_type` varchar(80) DEFAULT NULL,
  `entity_id` bigint(20) UNSIGNED DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `metadata` longtext DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_audit_actor_date` (`actor_user_id`, `created_at`),
  KEY `idx_audit_action_date` (`action`, `created_at`),
  KEY `idx_audit_institution_date` (`institution_id`, `created_at`),
  CONSTRAINT `fk_audit_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_audit_institution` FOREIGN KEY (`institution_id`) REFERENCES `institutions` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `notifications` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) UNSIGNED NOT NULL,
  `type` varchar(80) NOT NULL,
  `title` varchar(180) NOT NULL,
  `message` varchar(500) NOT NULL,
  `action_url` varchar(500) DEFAULT NULL,
  `related_entity_type` varchar(80) DEFAULT NULL,
  `related_entity_id` bigint(20) UNSIGNED DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `read_at` datetime DEFAULT NULL,
  `dismissed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_notifications_user_unread` (`user_id`, `read_at`, `created_at`),
  KEY `idx_notifications_type_date` (`type`, `created_at`),
  CONSTRAINT `fk_notifications_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `ai_companion_logs` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) UNSIGNED NOT NULL,
  `institution_id` bigint(20) UNSIGNED DEFAULT NULL,
  `module_id` int(11) DEFAULT NULL,
  `prompt_tokens` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `response_tokens` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `model_name` varchar(80) NOT NULL,
  `safety_flagged` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_ai_logs_user_date` (`user_id`, `created_at`),
  KEY `idx_ai_logs_inst_date` (`institution_id`, `created_at`),
  KEY `fk_ai_logs_module` (`module_id`),
  CONSTRAINT `fk_ai_logs_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_ai_logs_institution` FOREIGN KEY (`institution_id`) REFERENCES `institutions` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_ai_logs_module` FOREIGN KEY (`module_id`) REFERENCES `modules` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cohort_joining_codes` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `institution_id` bigint(20) UNSIGNED NOT NULL,
  `class_id` bigint(20) UNSIGNED NOT NULL,
  `code_type` enum('student','faculty') NOT NULL DEFAULT 'student',
  `code` varchar(24) NOT NULL,
  `label` varchar(100) DEFAULT NULL,
  `max_uses` int(10) UNSIGNED DEFAULT NULL,
  `used_count` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `expires_at` datetime NOT NULL,
  `status` enum('active','revoked','expired') NOT NULL DEFAULT 'active',
  `created_by_user_id` bigint(20) UNSIGNED NOT NULL,
  `revoked_by_user_id` bigint(20) UNSIGNED DEFAULT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_joining_code` (`code`),
  KEY `idx_joining_codes_inst_status` (`institution_id`, `status`, `created_at`),
  KEY `idx_joining_codes_class_status` (`class_id`, `status`),
  KEY `idx_joining_codes_type_status` (`code_type`, `status`),
  KEY `fk_jc_creator` (`created_by_user_id`),
  KEY `fk_jc_revoker` (`revoked_by_user_id`),
  CONSTRAINT `fk_jc_institution` FOREIGN KEY (`institution_id`) REFERENCES `institutions` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_jc_class` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_jc_creator` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_jc_revoker` FOREIGN KEY (`revoked_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cohort_code_redemptions` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `joining_code_id` bigint(20) UNSIGNED NOT NULL,
  `student_user_id` bigint(20) UNSIGNED NOT NULL,
  `class_id` bigint(20) UNSIGNED NOT NULL,
  `redeemed_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_code_student_redemption` (`joining_code_id`, `student_user_id`),
  KEY `idx_redemptions_student` (`student_user_id`, `redeemed_at`),
  KEY `fk_ccr_class` (`class_id`),
  CONSTRAINT `fk_ccr_code` FOREIGN KEY (`joining_code_id`) REFERENCES `cohort_joining_codes` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_ccr_student` FOREIGN KEY (`student_user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_ccr_class` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cohort_join_requests` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `institution_id` bigint(20) UNSIGNED NOT NULL,
  `class_id` bigint(20) UNSIGNED NOT NULL,
  `joining_code_id` bigint(20) UNSIGNED DEFAULT NULL,
  `student_user_id` bigint(20) UNSIGNED NOT NULL,
  `student_full_name` varchar(160) NOT NULL,
  `student_email` varchar(254) NOT NULL,
  `student_phone` varchar(40) DEFAULT NULL,
  `roll_number` varchar(60) NOT NULL,
  `grade_class` varchar(60) NOT NULL,
  `division` varchar(40) NOT NULL,
  `guardian_name` varchar(160) NOT NULL,
  `guardian_contact` varchar(120) NOT NULL,
  `student_acknowledged` tinyint(1) NOT NULL DEFAULT 1,
  `guardian_cosigned` tinyint(1) NOT NULL DEFAULT 1,
  `status` enum('pending','accepted','rejected') NOT NULL DEFAULT 'pending',
  `faculty_remark` varchar(255) DEFAULT NULL,
  `reviewed_by_faculty_id` bigint(20) UNSIGNED DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `approved_enrollment_id` bigint(20) UNSIGNED DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cohort_student_request` (`class_id`, `student_user_id`),
  KEY `idx_cjr_class_status` (`class_id`, `status`, `created_at`),
  KEY `idx_cjr_faculty_queue` (`class_id`, `status`, `created_at`),
  KEY `idx_cjr_student_status` (`student_user_id`, `status`),
  KEY `fk_cjr_institution` (`institution_id`),
  KEY `fk_cjr_code` (`joining_code_id`),
  KEY `fk_cjr_reviewer` (`reviewed_by_faculty_id`),
  CONSTRAINT `fk_cjr_institution` FOREIGN KEY (`institution_id`) REFERENCES `institutions` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_cjr_class` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_cjr_code` FOREIGN KEY (`joining_code_id`) REFERENCES `cohort_joining_codes` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_cjr_student` FOREIGN KEY (`student_user_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_cjr_reviewer` FOREIGN KEY (`reviewed_by_faculty_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- ============================================================================
-- 5. SEED DATA — ROLES, PERMISSIONS, USERS, INSTITUTION, PROGRAMME, MODULES,
--    ACTIVITIES, COHORTS, JOINING CODES & SAMPLE ENROLLMENTS
--    Password for ALL accounts below: Test@12345
-- ============================================================================

START TRANSACTION;

INSERT INTO `roles` (`id`, `code`, `name`) VALUES
  (1, 'student', 'Student Learner'),
  (2, 'faculty', 'Faculty Facilitator'),
  (3, 'institution', 'Institution Representative'),
  (4, 'admin', 'AIraut Super Administrator');

INSERT INTO `permissions` (`id`, `code`, `description`) VALUES
  (1, 'institution.cohorts.view', 'Select and view Admin-provisioned cohorts and share facilitator join links within own institution'),
  (2, 'institution.invitations.manage', 'Issue and revoke student and faculty invitations within own institution'),
  (3, 'institution.faculty.assign', 'Assign and unassign faculty within own institution'),
  (4, 'institution.reports.view', 'View cohort and learner performance reports for own institution'),
  (5, 'faculty.activities.release', 'Assign and release activities to assigned cohorts'),
  (6, 'faculty.submissions.review', 'Review, score, approve, or request revisions on student submissions'),
  (7, 'student.work.submit', 'Submit and revise work for open assignments'),
  (8, 'admin.platform.manage', 'Full platform administration across all institutions');

INSERT INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r CROSS JOIN `permissions` p WHERE r.code = 'admin';

INSERT INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p WHERE r.code = 'institution' AND p.code LIKE 'institution.%';

INSERT INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p WHERE r.code = 'faculty' AND p.code LIKE 'faculty.%';

INSERT INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p WHERE r.code = 'student' AND p.code LIKE 'student.%';

-- Demo Users across all 4 pathways (Password: Test@12345)
INSERT INTO `users` (`id`, `full_name`, `email`, `password_hash`, `status`, `email_verified_at`, `auth_provider`) VALUES
  (1, 'Aishwarya Raut (Super Admin)', 'admin@aishwaryaraut.in', '$2y$12$p8qPlISdWSbPcFYI/2qDcew49WropU.dI4uL7VC3.3hx78oxQoI.W', 'active', NOW(), 'local'),
  (2, 'Prof. Rajesh Deshmukh', 'institution@aishwaryaraut.in', '$2y$12$p8qPlISdWSbPcFYI/2qDcew49WropU.dI4uL7VC3.3hx78oxQoI.W', 'active', NOW(), 'local'),
  (3, 'Dr. Meera Kulkarni', 'facilitator@aishwaryaraut.in', '$2y$12$p8qPlISdWSbPcFYI/2qDcew49WropU.dI4uL7VC3.3hx78oxQoI.W', 'active', NOW(), 'local'),
  (4, 'Aarav Sharma (Approved Student)', 'student.active@aishwaryaraut.in', '$2y$12$p8qPlISdWSbPcFYI/2qDcew49WropU.dI4uL7VC3.3hx78oxQoI.W', 'active', NOW(), 'local'),
  (5, 'Ananya Verma (Pending Student)', 'student.pending@aishwaryaraut.in', '$2y$12$p8qPlISdWSbPcFYI/2qDcew49WropU.dI4uL7VC3.3hx78oxQoI.W', 'active', NOW(), 'local');

INSERT INTO `user_roles` (`user_id`, `role_id`, `assigned_by`) VALUES
  (1, 4, 1),
  (2, 3, 1),
  (3, 2, 2),
  (4, 1, 3),
  (5, 1, 1);

-- Partner Institution & Representative Membership
INSERT INTO `institutions` (`id`, `name`, `institution_type`, `code`, `contact_name`, `contact_email`, `status`) VALUES
  (1, 'St. Xavier''s Institute of Technology', 'college', 'SXIT-2026', 'Prof. Rajesh Deshmukh', 'institution@aishwaryaraut.in', 'active');

INSERT INTO `institution_members` (`id`, `institution_id`, `user_id`, `membership_role`, `status`) VALUES
  (1, 1, 2, 'representative', 'active'),
  (2, 1, 3, 'faculty', 'active'),
  (3, 1, 4, 'student', 'active');

-- Core Programme & Institution Authorization
INSERT INTO `programmes` (`id`, `name`, `description`, `status`, `created_by`) VALUES
  (1, 'Future Readiness Development Programme', 'Six-module personal and professional readiness journey covering self-awareness, self-efficacy, communication, grooming, networking, and mindset.', 'active', 1);

INSERT INTO `institution_programmes` (`institution_id`, `programme_id`, `start_date`, `end_date`, `status`) VALUES
  (1, 1, '2026-09-01', '2027-06-30', 'active');

-- Six Core Modules
INSERT INTO `modules` (`id`, `programme_id`, `module_number`, `title`, `description`, `status`) VALUES
  (1, 1, 1, 'Self-Awareness & Reflection', 'Identify core values, emotional triggers, strengths, and blind spots through structured reflection.', 'published'),
  (2, 1, 2, 'Self-Efficacy & Agency', 'Build confidence in executing complex goals through incremental mastery milestones.', 'published'),
  (3, 1, 3, 'Interpersonal Communication', 'Practice active listening, persuasive articulation, and constructive feedback delivery.', 'published'),
  (4, 1, 4, 'Professional Grooming & Presence', 'Cultivate workplace etiquette, digital professionalism, and confident body language.', 'published'),
  (5, 1, 5, 'Strategic Networking', 'Develop authentic mentorship connections, informational interviews, and peer communities.', 'published'),
  (6, 1, 6, 'Resilient Growth Mindset', 'Reframe setbacks as actionable feedback loops for continuous personal evolution.', 'published');

-- Twelve Interactive Activities
INSERT INTO `activities` (`id`, `module_id`, `activity_number`, `title`, `objective`, `instructions`, `suggested_duration_minutes`, `reflection_prompts`, `activity_type`, `created_by`, `status`) VALUES
  (1, 1, 1, 'Core Values & Strengths Audit', 'Clarify personal decision-making principles.', 'List your top 5 non-negotiable personal values and describe one recent decision where you honored them.', 15, 'Which value was hardest to uphold recently and why?', 'reflection', 1, 'published'),
  (2, 1, 2, 'Energy & Focus Reflection Map', 'Recognize high-energy vs draining activities.', 'Reflect on three tasks this week that energized you versus three that drained your focus.', 10, 'How can you redesign your weekly schedule around your peak energy?', 'reflection', 1, 'published'),
  (3, 2, 1, '30-Day Micro-Mastery Sprint', 'Convert a large goal into weekly wins.', 'Define one intimidating skill you want to build and break it into four weekly achievable actions.', 20, 'What is your smallest non-negotiable step for Week 1?', 'problem_solving', 1, 'published'),
  (4, 2, 2, 'Past Resilience Evidence Log', 'Build self-efficacy from past proof.', 'Document two past challenges you successfully overcame and the exact habits that helped you succeed.', 15, 'Which habit from those wins applies to your current goal?', 'reflection', 1, 'published'),
  (5, 3, 1, 'STAR Story Pitch Builder', 'Communicate achievements clearly and concisely.', 'Draft a 90-second Situation-Task-Action-Result narrative highlighting a collaborative achievement.', 15, 'What measurable outcome makes your story memorable?', 'communication', 1, 'published'),
  (6, 3, 2, 'Active Listening & Empathy Drill', 'Practice non-defensive perspective taking.', 'Summarize a recent disagreement from the other person''s perspective without judgment.', 10, 'What underlying need was the other person trying to express?', 'communication', 1, 'published'),
  (7, 4, 1, 'Digital Footprint & LinkedIn Audit', 'Align online presence with career goals.', 'Review your public profiles and write a sharp, authentic 3-sentence professional headline and bio.', 15, 'Does your profile clearly show the problems you enjoy solving?', 'other', 1, 'published'),
  (8, 4, 2, 'Executive Presence Checklist', 'Strengthen verbal and non-verbal composure.', 'Identify two non-verbal communication habits you will practice in your next presentation or interview.', 10, 'How do posture and pacing change how others receive your ideas?', 'leadership', 1, 'published'),
  (9, 5, 1, 'Warm Outreach Message Craft', 'Initiate authentic mentor conversations.', 'Write a concise, value-first outreach note requesting a 15-minute informational chat with an alumnus or mentor.', 15, 'Why would this specific mentor enjoy answering your question?', 'communication', 1, 'published'),
  (10, 5, 2, 'Peer Accountability Circle Plan', 'Build supportive peer growth loops.', 'Identify three peers in your cohort with complementary strengths and propose a monthly check-in.', 10, 'What specific support can you offer each peer in return?', 'teamwork', 1, 'published'),
  (11, 6, 1, 'Setback Reframe Matrix', 'Extract actionable lessons from setbacks.', 'Take one recent disappointment and list three concrete lessons and next experiments.', 15, 'What would you test differently if you ran the same situation tomorrow?', 'problem_solving', 1, 'published'),
  (12, 6, 2, 'Feedback Integration Action Plan', 'Turn critique into measurable growth.', 'Recall the toughest constructive feedback you received recently and outline how you applied it.', 15, 'How will you verify that your adjustment worked?', 'leadership', 1, 'published');

-- Admin-Provisioned Cohorts (classes)
INSERT INTO `classes` (`id`, `institution_id`, `programme_id`, `name`, `academic_year`, `cohort_label`, `max_students`, `start_date`, `end_date`, `can_extend`, `created_by_admin_id`, `status`) VALUES
  (1, 1, 1, 'Cohort 1 - Foundation & Self-Discovery', '2026-27', 'COH-2026-01', 60, '2026-09-01', '2027-03-31', 1, 1, 'active'),
  (2, 1, 1, 'Cohort 2 - Professional Readiness & Communication', '2026-27', 'COH-2026-02', 45, '2026-10-01', '2027-04-30', 1, 1, 'active'),
  (3, 1, 1, 'Cohort 3 - Leadership & Growth Mindset Lab', '2026-27', 'COH-2026-03', 40, '2026-11-15', '2027-05-31', 0, 1, 'active');

-- Faculty & Student Assignments
INSERT INTO `faculty_assignments` (`id`, `class_id`, `faculty_user_id`, `status`) VALUES
  (1, 1, 3, 'active'),
  (2, 2, 3, 'active');

INSERT INTO `student_enrollments` (`id`, `class_id`, `student_user_id`, `status`) VALUES
  (1, 1, 4, 'active');

-- Joining Codes (Faculty & Student Links)
INSERT INTO `cohort_joining_codes` (`id`, `institution_id`, `class_id`, `code_type`, `code`, `label`, `max_uses`, `used_count`, `expires_at`, `status`, `created_by_user_id`) VALUES
  (1, 1, 1, 'student', 'AIR-COH1-STUD', 'Cohort 1 Student Join Link', 60, 1, '2027-12-31 23:59:59', 'active', 1),
  (2, 1, 1, 'faculty', 'AIR-COH1-FAC1', 'Cohort 1 Faculty Facilitator Link', 5, 1, '2027-12-31 23:59:59', 'active', 1),
  (3, 1, 2, 'student', 'AIR-COH2-STUD', 'Cohort 2 Student Join Link', 45, 0, '2027-12-31 23:59:59', 'active', 1);

-- Pending Student Join Request (for Faculty Approval Queue testing)
INSERT INTO `cohort_join_requests` (`id`, `institution_id`, `class_id`, `joining_code_id`, `student_user_id`, `student_full_name`, `student_email`, `student_phone`, `roll_number`, `grade_class`, `division`, `guardian_name`, `guardian_contact`, `student_acknowledged`, `guardian_cosigned`, `status`) VALUES
  (1, 1, 1, 1, 5, 'Ananya Verma', 'student.pending@aishwaryaraut.in', '+91-9820012345', 'SXIT-2026-108', 'First Year B.Tech', 'A', 'Vikram Verma', '+91-9820054321', 1, 1, 'pending');

-- Released Cohort Activities & Sample Submission for Aarav Sharma (user_id = 4)
INSERT INTO `activity_assignments` (`id`, `activity_id`, `class_id`, `assigned_by`, `released_at`, `status`) VALUES
  (1, 1, 1, 3, NOW(), 'open'),
  (2, 2, 1, 3, NOW(), 'open'),
  (3, 3, 1, 3, NOW(), 'open'),
  (4, 5, 1, 3, NOW(), 'open');

INSERT INTO `submissions` (`id`, `assignment_id`, `student_user_id`, `reflection_text`, `status`, `faculty_decision`) VALUES
  (1, 1, 4, 'My top 5 values are Integrity, Curiosity, Accountability, Empathy, and Consistency. Last week I declined taking shortcuts on a group sprint and documented our blockers transparently.', 'submitted', 'pending');

INSERT INTO `progress_records` (`id`, `student_user_id`, `assignment_id`, `completion_status`) VALUES
  (1, 4, 1, 'submitted'),
  (2, 4, 2, 'in_progress');

-- Faculty and student codes shown in the admin directories
UPDATE `users` SET `username` = 'FAC-001' WHERE `id` = 3;
UPDATE `users` SET `username` = 'STU-001' WHERE `id` = 4;
UPDATE `users` SET `username` = 'STU-002' WHERE `id` = 5;

-- Aarav (4): student and school-verified guardian consent. Ananya (5): own statement only, school not yet verified.
INSERT INTO `consent_records` (`user_id`, `institution_id`, `consent_type`, `policy_version`, `status`) VALUES
  (4, 1, 'student_privacy_acknowledgement', 'v2.0-2026', 'granted'),
  (4, 1, 'guardian_institution_authorization', 'v2.0-2026', 'granted'),
  (5, 1, 'student_privacy_acknowledgement', 'v2.0-2026', 'granted'),
  (5, 1, 'guardian_consent_student_reported', 'v2.0-2026', 'granted');

COMMIT;
