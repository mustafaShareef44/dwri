-- Dawri local development schema
-- Installed in the local dawri database on MySQL 8.4.7 / InnoDB / utf8mb4.
-- The schema still reflects project rules that require confirmation by a service center.

CREATE DATABASE IF NOT EXISTS dawri
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE dawri;

CREATE TABLE roles (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  code VARCHAR(24) NOT NULL,
  label_ar VARCHAR(60) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_roles_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  role_id BIGINT UNSIGNED NOT NULL,
  username VARCHAR(50) NOT NULL,
  display_name VARCHAR(100) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at_utc TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at_utc TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_username (username),
  KEY ix_users_role_active (role_id, is_active),
  CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES roles (id)
    ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE services (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(100) NOT NULL,
  description VARCHAR(500) NULL,
  estimated_duration_minutes SMALLINT UNSIGNED NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at_utc TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at_utc TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_services_active_name (is_active, name),
  CONSTRAINT chk_services_duration CHECK (
    estimated_duration_minutes IS NULL OR estimated_duration_minutes > 0
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE service_slots (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  service_id BIGINT UNSIGNED NOT NULL,
  starts_at_utc DATETIME NOT NULL,
  ends_at_utc DATETIME NOT NULL,
  capacity SMALLINT UNSIGNED NOT NULL,
  is_open TINYINT(1) NOT NULL DEFAULT 1,
  created_at_utc TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at_utc TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_slots_service_start (service_id, starts_at_utc),
  KEY ix_slots_open_start (is_open, starts_at_utc),
  CONSTRAINT fk_slots_service FOREIGN KEY (service_id) REFERENCES services (id)
    ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT chk_slots_time CHECK (ends_at_utc > starts_at_utc),
  CONSTRAINT chk_slots_capacity CHECK (capacity > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE staff_services (
  user_id BIGINT UNSIGNED NOT NULL,
  service_id BIGINT UNSIGNED NOT NULL,
  assigned_at_utc TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, service_id),
  KEY ix_staff_services_service (service_id, user_id),
  CONSTRAINT fk_staff_services_user FOREIGN KEY (user_id) REFERENCES users (id)
    ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT fk_staff_services_service FOREIGN KEY (service_id) REFERENCES services (id)
    ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE bookings (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  service_slot_id BIGINT UNSIGNED NOT NULL,
  public_code CHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  request_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  status ENUM(
    'booked', 'arrived', 'called', 'in_service',
    'completed', 'cancelled', 'no_show'
  ) NOT NULL DEFAULT 'booked',
  arrived_at_utc DATETIME NULL,
  called_at_utc DATETIME NULL,
  started_at_utc DATETIME NULL,
  completed_at_utc DATETIME NULL,
  -- Active states occupy a unique (user, slot) tuple; terminal states yield NULL,
  -- which allows a later new booking for the same user and slot.
  active_marker TINYINT GENERATED ALWAYS AS (
    CASE
      WHEN status IN ('booked', 'arrived', 'called', 'in_service') THEN 1
      ELSE NULL
    END
  ) STORED,
  -- One service counter is active at a time in the first single-center release.
  current_marker TINYINT GENERATED ALWAYS AS (
    CASE WHEN status IN ('called', 'in_service') THEN 1 ELSE NULL END
  ) STORED,
  created_at_utc TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at_utc TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_bookings_public_code (public_code),
  UNIQUE KEY uq_bookings_request (user_id, request_key),
  UNIQUE KEY uq_bookings_active_user_slot (user_id, service_slot_id, active_marker),
  UNIQUE KEY uq_bookings_single_current (current_marker),
  KEY ix_bookings_slot_status_created (service_slot_id, status, created_at_utc),
  KEY ix_bookings_user_created (user_id, created_at_utc),
  CONSTRAINT fk_bookings_user FOREIGN KEY (user_id) REFERENCES users (id)
    ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT fk_bookings_slot FOREIGN KEY (service_slot_id) REFERENCES service_slots (id)
    ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE booking_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  booking_id BIGINT UNSIGNED NOT NULL,
  actor_user_id BIGINT UNSIGNED NULL,
  from_status ENUM(
    'booked', 'arrived', 'called', 'in_service',
    'completed', 'cancelled', 'no_show'
  ) NULL,
  to_status ENUM(
    'booked', 'arrived', 'called', 'in_service',
    'completed', 'cancelled', 'no_show'
  ) NOT NULL,
  note_code VARCHAR(40) NULL,
  created_at_utc TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_booking_events_booking_time (booking_id, created_at_utc),
  KEY ix_booking_events_actor_time (actor_user_id, created_at_utc),
  CONSTRAINT fk_booking_events_booking FOREIGN KEY (booking_id) REFERENCES bookings (id)
    ON UPDATE RESTRICT ON DELETE RESTRICT,
  CONSTRAINT fk_booking_events_actor FOREIGN KEY (actor_user_id) REFERENCES users (id)
    ON UPDATE RESTRICT ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE audit_logs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  actor_user_id BIGINT UNSIGNED NULL,
  action_code VARCHAR(60) NOT NULL,
  entity_type VARCHAR(40) NOT NULL,
  entity_id BIGINT UNSIGNED NULL,
  details JSON NULL,
  created_at_utc TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_audit_actor_time (actor_user_id, created_at_utc),
  KEY ix_audit_entity_time (entity_type, entity_id, created_at_utc),
  CONSTRAINT fk_audit_logs_actor FOREIGN KEY (actor_user_id) REFERENCES users (id)
    ON UPDATE RESTRICT ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO roles (code, label_ar) VALUES
  ('reviewer', 'مراجع'),
  ('staff', 'موظف'),
  ('admin', 'مدير');
