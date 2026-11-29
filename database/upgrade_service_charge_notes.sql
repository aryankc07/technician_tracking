USE technician_tracking;

ALTER TABLE bookings
  ADD COLUMN completion_note VARCHAR(1000) DEFAULT NULL AFTER status;
