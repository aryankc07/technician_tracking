USE technician_tracking;

ALTER TABLE technicians
  ADD COLUMN is_restricted TINYINT(1) NOT NULL DEFAULT 0 AFTER is_available,
  DROP INDEX idx_technicians_approval_availability,
  ADD KEY idx_technicians_approval_availability (approval_status, is_available, is_restricted);

CREATE TABLE complaints (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  booking_id INT UNSIGNED NOT NULL,
  customer_id INT UNSIGNED NOT NULL,
  technician_id INT UNSIGNED NOT NULL,
  subject VARCHAR(150) NOT NULL,
  description TEXT NOT NULL,
  status ENUM('open', 'under_review', 'resolved', 'dismissed') NOT NULL DEFAULT 'open',
  admin_notes TEXT DEFAULT NULL,
  reviewed_by_user_id INT UNSIGNED DEFAULT NULL,
  reviewed_at DATETIME DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_complaints_booking (booking_id),
  KEY idx_complaints_status_created (status, created_at),
  KEY idx_complaints_technician_created (technician_id, created_at),
  CONSTRAINT fk_complaints_booking FOREIGN KEY (booking_id) REFERENCES bookings (id) ON DELETE RESTRICT,
  CONSTRAINT fk_complaints_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE RESTRICT,
  CONSTRAINT fk_complaints_technician FOREIGN KEY (technician_id) REFERENCES technicians (id) ON DELETE RESTRICT,
  CONSTRAINT fk_complaints_reviewer FOREIGN KEY (reviewed_by_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE technician_restrictions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  technician_id INT UNSIGNED NOT NULL,
  complaint_id BIGINT UNSIGNED NOT NULL,
  restricted_by_user_id INT UNSIGNED NOT NULL,
  reason VARCHAR(500) NOT NULL,
  restricted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  lifted_by_user_id INT UNSIGNED DEFAULT NULL,
  lifted_at DATETIME DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_technician_restrictions_current (technician_id, lifted_at),
  CONSTRAINT fk_technician_restrictions_technician FOREIGN KEY (technician_id) REFERENCES technicians (id) ON DELETE RESTRICT,
  CONSTRAINT fk_technician_restrictions_complaint FOREIGN KEY (complaint_id) REFERENCES complaints (id) ON DELETE RESTRICT,
  CONSTRAINT fk_technician_restrictions_admin FOREIGN KEY (restricted_by_user_id) REFERENCES users (id) ON DELETE RESTRICT,
  CONSTRAINT fk_technician_restrictions_lifter FOREIGN KEY (lifted_by_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB;
