CREATE DATABASE IF NOT EXISTS technician_tracking
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
USE technician_tracking;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS identity_documents;
DROP TABLE IF EXISTS notifications;
DROP TABLE IF EXISTS technician_restrictions;
DROP TABLE IF EXISTS complaints;
DROP TABLE IF EXISTS reviews;
DROP TABLE IF EXISTS location_history;
DROP TABLE IF EXISTS technician_locations;
DROP TABLE IF EXISTS bookings;
DROP TABLE IF EXISTS technician_services;
DROP TABLE IF EXISTS service_categories;
DROP TABLE IF EXISTS technicians;
DROP TABLE IF EXISTS customers;
DROP TABLE IF EXISTS users;
SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE users (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  full_name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL,
  phone VARCHAR(30) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('admin', 'customer', 'technician') NOT NULL,
  status ENUM('active', 'pending', 'blocked') NOT NULL DEFAULT 'active',
  profile_image VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_email (email),
  KEY idx_users_role_status (role, status)
) ENGINE=InnoDB;

CREATE TABLE identity_documents (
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

CREATE TABLE customers (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  address VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_customers_user (user_id),
  CONSTRAINT fk_customers_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE technicians (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  bio TEXT DEFAULT NULL,
  experience_years TINYINT UNSIGNED NOT NULL DEFAULT 0,
  base_location VARCHAR(180) NOT NULL,
  is_available TINYINT(1) NOT NULL DEFAULT 1,
  is_restricted TINYINT(1) NOT NULL DEFAULT 0,
  approval_status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
  avg_rating DECIMAL(3,2) NOT NULL DEFAULT 0.00,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_technicians_user (user_id),
  KEY idx_technicians_approval_availability (approval_status, is_available, is_restricted),
  CONSTRAINT fk_technicians_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE service_categories (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(100) NOT NULL,
  description VARCHAR(500) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_service_categories_name (name),
  KEY idx_service_categories_active (is_active)
) ENGINE=InnoDB;

CREATE TABLE technician_services (
  technician_id INT UNSIGNED NOT NULL,
  category_id INT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (technician_id, category_id),
  KEY idx_technician_services_category (category_id),
  CONSTRAINT fk_technician_services_technician FOREIGN KEY (technician_id)
    REFERENCES technicians (id) ON DELETE CASCADE,
  CONSTRAINT fk_technician_services_category FOREIGN KEY (category_id)
    REFERENCES service_categories (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE bookings (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  customer_id INT UNSIGNED NOT NULL,
  technician_id INT UNSIGNED NOT NULL,
  category_id INT UNSIGNED NOT NULL,
  problem_description TEXT NOT NULL,
  service_address VARCHAR(255) NOT NULL,
  customer_lat DECIMAL(10,7) DEFAULT NULL,
  customer_lng DECIMAL(11,7) DEFAULT NULL,
  preferred_datetime DATETIME NOT NULL,
  status ENUM(
    'pending', 'accepted', 'rejected', 'on_the_way',
    'in_progress', 'completed', 'cancelled'
  ) NOT NULL DEFAULT 'pending',
  completion_note VARCHAR(1000) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_bookings_customer_created (customer_id, created_at),
  KEY idx_bookings_technician_status (technician_id, status),
  KEY idx_bookings_category_status (category_id, status),
  KEY idx_bookings_status_created (status, created_at),
  CONSTRAINT fk_bookings_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE RESTRICT,
  CONSTRAINT fk_bookings_technician FOREIGN KEY (technician_id) REFERENCES technicians (id) ON DELETE RESTRICT,
  CONSTRAINT fk_bookings_category FOREIGN KEY (category_id) REFERENCES service_categories (id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE technician_locations (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  technician_id INT UNSIGNED NOT NULL,
  latitude DECIMAL(10,7) NOT NULL,
  longitude DECIMAL(11,7) NOT NULL,
  accuracy DECIMAL(8,2) DEFAULT NULL,
  speed DECIMAL(8,2) DEFAULT NULL,
  updated_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY uq_technician_locations_technician (technician_id),
  CONSTRAINT fk_technician_locations_technician FOREIGN KEY (technician_id)
    REFERENCES technicians (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE location_history (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  booking_id INT UNSIGNED NOT NULL,
  technician_id INT UNSIGNED NOT NULL,
  latitude DECIMAL(10,7) NOT NULL,
  longitude DECIMAL(11,7) NOT NULL,
  recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_location_history_booking_time (booking_id, recorded_at),
  KEY idx_location_history_technician_time (technician_id, recorded_at),
  CONSTRAINT fk_location_history_booking FOREIGN KEY (booking_id) REFERENCES bookings (id) ON DELETE CASCADE,
  CONSTRAINT fk_location_history_technician FOREIGN KEY (technician_id)
    REFERENCES technicians (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE reviews (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  booking_id INT UNSIGNED NOT NULL,
  customer_id INT UNSIGNED NOT NULL,
  technician_id INT UNSIGNED NOT NULL,
  rating TINYINT UNSIGNED NOT NULL,
  comment TEXT DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_reviews_booking (booking_id),
  KEY idx_reviews_technician_created (technician_id, created_at),
  CONSTRAINT chk_reviews_rating CHECK (rating BETWEEN 1 AND 5),
  CONSTRAINT fk_reviews_booking FOREIGN KEY (booking_id) REFERENCES bookings (id) ON DELETE CASCADE,
  CONSTRAINT fk_reviews_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE RESTRICT,
  CONSTRAINT fk_reviews_technician FOREIGN KEY (technician_id) REFERENCES technicians (id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE notifications (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  title VARCHAR(160) NOT NULL,
  message VARCHAR(500) NOT NULL,
  link VARCHAR(255) DEFAULT NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_notifications_user_unread (user_id, is_read, created_at),
  CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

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

-- This PHP password_hash() value is used as a one-time seed marker. index.php
-- replaces it with password_hash() output for the documented demo passwords.
INSERT INTO users (id, full_name, email, phone, password_hash, role, status) VALUES
(1, 'System Administrator', 'admin@demo.com', '9800000001', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'admin', 'active'),
(2, 'Aarav Sharma', 'customer@demo.com', '9800000002', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'customer', 'active'),
(3, 'Sita Karki', 'sita.customer@example.com', '9800000003', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'customer', 'active'),
(4, 'Nabin Shrestha', 'nabin.customer@example.com', '9800000004', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'customer', 'active'),
(5, 'Mina Gurung', 'mina.customer@example.com', '9800000005', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'customer', 'active'),
(6, 'Rajan Tamang', 'rajan.customer@example.com', '9800000006', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'customer', 'active'),
(7, 'Bikash Adhikari', 'tech@demo.com', '9810000001', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'technician', 'active'),
(8, 'Prakash Rai', 'prakash.rai@example.com', '9810000002', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'technician', 'active'),
(9, 'Anil Maharjan', 'anil.maharjan@example.com', '9810000003', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'technician', 'active'),
(10, 'Suman Poudel', 'suman.poudel@example.com', '9810000004', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'technician', 'active'),
(11, 'Deepak Lama', 'deepak.lama@example.com', '9810000005', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'technician', 'active'),
(12, 'Ramesh Shakya', 'ramesh.shakya@example.com', '9810000006', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'technician', 'active'),
(13, 'Kiran Thapa', 'kiran.thapa@example.com', '9810000007', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'technician', 'active'),
(14, 'Manoj KC', 'manoj.kc@example.com', '9810000008', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'technician', 'active'),
(15, 'Bishnu Shrestha', 'bishnu.shrestha@example.com', '9810000009', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'technician', 'active'),
(16, 'Sanjay Karki', 'sanjay.karki@example.com', '9810000010', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'technician', 'active'),
(17, 'Dipesh Joshi', 'dipesh.joshi@example.com', '9810000011', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'technician', 'active'),
(18, 'Hari Bhandari', 'hari.bhandari@example.com', '9810000012', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'technician', 'active');

INSERT INTO customers (id, user_id, address) VALUES
(1, 2, 'Thamel, Kathmandu'),
(2, 3, 'Baneshwor, Kathmandu'),
(3, 4, 'Jawalakhel, Lalitpur'),
(4, 5, 'Suryabinayak, Bhaktapur'),
(5, 6, 'Boudha, Kathmandu');

INSERT INTO technicians
  (id, user_id, bio, experience_years, base_location, is_available, approval_status, avg_rating)
VALUES
(1, 7, 'Computer and network repair specialist serving central Kathmandu.', 8, 'Thamel, Kathmandu', 1, 'approved', 4.80),
(2, 8, 'Mobile phone diagnostics and repair with careful component replacement.', 6, 'New Road, Kathmandu', 1, 'approved', 4.50),
(3, 9, 'Licensed electrician for household wiring, lighting, and safety checks.', 10, 'Patan Dhoka, Lalitpur', 1, 'approved', 4.75),
(4, 10, 'Residential plumbing, leak repairs, and bathroom fittings.', 7, 'Lagankhel, Lalitpur', 1, 'approved', 4.60),
(5, 11, 'Air-conditioning installation, maintenance, and repair.', 9, 'Koteshwor, Kathmandu', 1, 'approved', 4.70),
(6, 12, 'TV repair and home entertainment installation technician.', 5, 'Bhaktapur Durbar Square', 1, 'approved', 5.00),
(7, 13, 'Washing machine and home appliance repair technician.', 6, 'Boudha, Kathmandu', 1, 'approved', 4.00),
(8, 14, 'Structured cabling, Wi-Fi coverage, and small office network setup.', 8, 'Baneshwor, Kathmandu', 1, 'approved', 5.00),
(9, 15, 'CCTV camera installation, configuration, and maintenance.', 7, 'Jawalakhel, Lalitpur', 1, 'approved', 4.55),
(10, 16, 'Computer hardware troubleshooting and operating system support.', 4, 'Suryabinayak, Bhaktapur', 1, 'approved', 4.20),
(11, 17, 'Electrical repairs and appliance wiring across the valley.', 11, 'Maitidevi, Kathmandu', 1, 'approved', 4.85),
(12, 18, 'Plumbing and water-pump maintenance for homes and small businesses.', 5, 'Thimi, Bhaktapur', 1, 'approved', 4.40);

INSERT INTO service_categories (id, name, description) VALUES
(1, 'Computer Repair', 'Desktop, laptop, software, and hardware troubleshooting.'),
(2, 'Mobile Repair', 'Smartphone diagnostics, screen, battery, and component repairs.'),
(3, 'Electrical', 'Residential electrical repairs, installation, and safety checks.'),
(4, 'Plumbing', 'Leaks, pipes, taps, drains, and bathroom fixture service.'),
(5, 'AC Repair', 'Air-conditioner installation, servicing, and repair.'),
(6, 'TV Repair', 'Television diagnostics, repair, and installation.'),
(7, 'Washing Machine Repair', 'Washing machine inspection, repair, and maintenance.'),
(8, 'Network Installation', 'Home and office Wi-Fi, routers, and structured network cabling.'),
(9, 'CCTV Installation', 'Security camera installation, configuration, and maintenance.');

INSERT INTO technician_services (technician_id, category_id) VALUES
(1, 1), (1, 8),
(2, 2),
(3, 3),
(4, 4),
(5, 5),
(6, 6),
(7, 7),
(8, 1), (8, 8),
(9, 3), (9, 9),
(10, 1), (10, 6),
(11, 3), (11, 5),
(12, 4), (12, 7);

INSERT INTO bookings
  (id, customer_id, technician_id, category_id, problem_description, service_address,
   customer_lat, customer_lng, preferred_datetime, status, created_at)
VALUES
(1, 1, 1, 1, 'Laptop runs slowly and needs a hardware check.', 'Thamel, Kathmandu', 27.7152, 85.3123, DATE_ADD(NOW(), INTERVAL 1 DAY), 'pending', NOW()),
(2, 2, 3, 3, 'Please inspect a light circuit that trips intermittently.', 'Baneshwor, Kathmandu', 27.6915, 85.3420, DATE_ADD(NOW(), INTERVAL 2 DAY), 'accepted', NOW()),
(3, 3, 4, 4, 'Kitchen sink drain is blocked.', 'Jawalakhel, Lalitpur', 27.6738, 85.3150, DATE_ADD(NOW(), INTERVAL 1 DAY), 'on_the_way', NOW()),
(4, 4, 6, 6, 'Television has no picture but still has sound.', 'Suryabinayak, Bhaktapur', 27.6630, 85.4270, DATE_SUB(NOW(), INTERVAL 2 DAY), 'completed', DATE_SUB(NOW(), INTERVAL 3 DAY)),
(5, 5, 8, 8, 'Need stronger Wi-Fi coverage in two rooms.', 'Boudha, Kathmandu', 27.7215, 85.3620, DATE_SUB(NOW(), INTERVAL 1 DAY), 'completed', DATE_SUB(NOW(), INTERVAL 2 DAY)),
(6, 1, 9, 9, 'Install two outdoor CCTV cameras at the entrance.', 'Thamel, Kathmandu', 27.7152, 85.3123, DATE_ADD(NOW(), INTERVAL 3 DAY), 'pending', NOW()),
(7, 3, 7, 7, 'Washing machine does not complete the spin cycle.', 'Jawalakhel, Lalitpur', 27.6738, 85.3150, DATE_SUB(NOW(), INTERVAL 4 DAY), 'completed', DATE_SUB(NOW(), INTERVAL 5 DAY));

INSERT INTO technician_locations (technician_id, latitude, longitude, accuracy, speed, updated_at) VALUES
(1, 27.7152000, 85.3123000, 12.50, 0.00, NOW()),
(2, 27.7048000, 85.3076000, 18.00, 0.00, NOW()),
(3, 27.6766000, 85.3247000, 10.00, 0.00, NOW()),
(4, 27.6668000, 85.3244000, 15.00, 0.00, NOW()),
(5, 27.6785000, 85.3476000, 20.00, 0.00, NOW()),
(6, 27.6721000, 85.4280000, 16.00, 0.00, NOW()),
(7, 27.7251000, 85.3610000, 11.00, 0.00, NOW()),
(8, 27.6908000, 85.3426000, 9.00, 0.00, NOW()),
(9, 27.6748000, 85.3112000, 14.00, 0.00, NOW()),
(10, 27.6638000, 85.4260000, 22.00, 0.00, NOW()),
(11, 27.7068000, 85.3330000, 12.00, 0.00, NOW()),
(12, 27.6760000, 85.3870000, 17.00, 0.00, NOW());

INSERT INTO location_history (booking_id, technician_id, latitude, longitude, recorded_at) VALUES
(3, 4, 27.6670000, 85.3246000, DATE_SUB(NOW(), INTERVAL 10 MINUTE)),
(3, 4, 27.6668000, 85.3244000, DATE_SUB(NOW(), INTERVAL 5 MINUTE)),
(4, 6, 27.6723000, 85.4278000, DATE_SUB(NOW(), INTERVAL 2 DAY)),
(5, 8, 27.6912000, 85.3430000, DATE_SUB(NOW(), INTERVAL 1 DAY)),
(7, 7, 27.7245000, 85.3615000, DATE_SUB(NOW(), INTERVAL 4 DAY));

INSERT INTO reviews (id, booking_id, customer_id, technician_id, rating, comment, created_at) VALUES
(1, 4, 4, 6, 5, 'The technician explained the repair clearly and arrived on time.', DATE_SUB(NOW(), INTERVAL 1 DAY)),
(2, 5, 5, 8, 5, 'Wi-Fi coverage is much better throughout the house.', DATE_SUB(NOW(), INTERVAL 1 DAY)),
(3, 7, 3, 7, 4, 'Good service and helpful maintenance advice.', DATE_SUB(NOW(), INTERVAL 3 DAY));

INSERT INTO notifications (user_id, title, message, link, is_read) VALUES
(2, 'Welcome', 'Your customer account is ready. You can book a local service technician.', '/customer/dashboard.php', 0),
(7, 'New service request', 'A new computer repair request is available for review.', '/technician/jobs.php', 0),
(9, 'New service request', 'A new CCTV installation request is available for review.', '/technician/jobs.php', 0),
(4, 'Service completed', 'Your TV repair booking has been completed. You can leave a review.', '/customer/my_bookings.php', 1);
