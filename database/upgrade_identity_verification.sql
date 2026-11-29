USE technician_tracking;

CREATE TABLE IF NOT EXISTS identity_documents (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  document_type ENUM('national_id', 'driving_license', 'education_certificate', 'other') NOT NULL,
  stored_filename VARCHAR(40) NOT NULL,
  mime_type VARCHAR(100) NOT NULL,
  status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
  rejection_reason VARCHAR(500) DEFAULT NULL,
  reviewed_by_user_id INT UNSIGNED DEFAULT NULL,
  reviewed_at DATETIME DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_identity_documents_user (user_id),
  UNIQUE KEY uq_identity_documents_filename (stored_filename),
  KEY idx_identity_documents_status_created (status, created_at),
  CONSTRAINT fk_identity_documents_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_identity_documents_reviewer FOREIGN KEY (reviewed_by_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB;
