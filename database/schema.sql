CREATE DATABASE IF NOT EXISTS blood_donor_registry
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE blood_donor_registry;

-- 1. Core user accounts (requesters, donors, admins)
CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(120) NOT NULL,
    email VARCHAR(190) NOT NULL,
    phone VARCHAR(25) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('donor', 'requester', 'admin') NOT NULL DEFAULT 'requester',
    account_status ENUM('active', 'suspended') NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL DEFAULT NULL,

    UNIQUE KEY uq_users_email (email),
    INDEX idx_users_role_status (role, account_status, deleted_at)
) ENGINE=InnoDB;

-- 2. Donor-specific profile & state (1:1 with donor users)
CREATE TABLE IF NOT EXISTS donor_profiles (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    blood_group ENUM('A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-') NOT NULL,
    city VARCHAR(100) NOT NULL,
    state VARCHAR(100) NOT NULL,
    pincode VARCHAR(20) NULL,
    verification_status ENUM('unverified', 'verified', 'rejected') NOT NULL DEFAULT 'unverified',
    verification_notes VARCHAR(255) NULL,
    verified_by BIGINT UNSIGNED NULL,
    verified_at DATETIME NULL,
    availability_status ENUM('available', 'unavailable') NOT NULL DEFAULT 'available',
    last_donation_date DATE NULL,
    next_eligible_date DATE NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT fk_donor_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_donor_verifier FOREIGN KEY (verified_by) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_donor_match (verification_status, availability_status, blood_group, city, next_eligible_date)
) ENGINE=InnoDB;

-- 3. Urgent blood requests
CREATE TABLE IF NOT EXISTS blood_requests (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    request_token CHAR(36) NOT NULL,
    requester_id BIGINT UNSIGNED NOT NULL,
    patient_name VARCHAR(120) NOT NULL,
    blood_group ENUM('A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-') NOT NULL,
    units_needed TINYINT UNSIGNED NOT NULL DEFAULT 1,
    urgency ENUM('critical', 'urgent', 'normal') NOT NULL DEFAULT 'urgent',
    hospital_name VARCHAR(160) NOT NULL,
    city VARCHAR(100) NOT NULL,
    state VARCHAR(100) NOT NULL,
    search_scope ENUM('city', 'state') NOT NULL DEFAULT 'city',
    notes TEXT NULL,
    status ENUM('pending', 'notified', 'accepted', 'completed', 'cancelled', 'expired') NOT NULL DEFAULT 'pending',
    accepted_donor_id BIGINT UNSIGNED NULL,
    accepted_at DATETIME NULL,
    completed_at DATETIME NULL,
    cancelled_at DATETIME NULL,
    cancel_reason VARCHAR(255) NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uq_request_token (request_token),
    CONSTRAINT fk_req_requester FOREIGN KEY (requester_id) REFERENCES users(id),
    CONSTRAINT fk_req_accepted_donor FOREIGN KEY (accepted_donor_id) REFERENCES users(id),
    INDEX idx_req_status_expires (status, expires_at),
    INDEX idx_req_requester (requester_id, status),
    INDEX idx_req_city_group (city, blood_group, status)
) ENGINE=InnoDB;

-- 4. Notifications sent to matched donors per request
CREATE TABLE IF NOT EXISTS request_notifications (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    request_id BIGINT UNSIGNED NOT NULL,
    donor_id BIGINT UNSIGNED NOT NULL,
    match_rank INT UNSIGNED NOT NULL DEFAULT 1,
    status ENUM('pending', 'accepted', 'declined', 'superseded', 'expired') NOT NULL DEFAULT 'pending',
    notified_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    responded_at DATETIME NULL,

    UNIQUE KEY uq_req_donor (request_id, donor_id),
    CONSTRAINT fk_notif_request FOREIGN KEY (request_id) REFERENCES blood_requests(id) ON DELETE CASCADE,
    CONSTRAINT fk_notif_donor FOREIGN KEY (donor_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_notif_donor_status (donor_id, status, notified_at)
) ENGINE=InnoDB;

-- 5. Completed donation history (drives cooldown & audit trail)
CREATE TABLE IF NOT EXISTS donations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    request_id BIGINT UNSIGNED NOT NULL,
    donor_id BIGINT UNSIGNED NOT NULL,
    units_donated TINYINT UNSIGNED NOT NULL DEFAULT 1,
    donated_at DATE NOT NULL,
    confirmed_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    UNIQUE KEY uq_donation_request (request_id),
    CONSTRAINT fk_don_request FOREIGN KEY (request_id) REFERENCES blood_requests(id),
    CONSTRAINT fk_don_donor FOREIGN KEY (donor_id) REFERENCES users(id),
    CONSTRAINT fk_don_confirmer FOREIGN KEY (confirmed_by) REFERENCES users(id),
    INDEX idx_don_donor_date (donor_id, donated_at)
) ENGINE=InnoDB;

-- 6. Audit logs for admin verifications, state transitions, and cancellations
CREATE TABLE IF NOT EXISTS audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_id BIGINT UNSIGNED NULL,
    entity_type VARCHAR(50) NOT NULL,
    entity_id BIGINT UNSIGNED NOT NULL,
    action VARCHAR(60) NOT NULL,
    details JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_audit_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_audit_entity (entity_type, entity_id, created_at)
) ENGINE=InnoDB;
