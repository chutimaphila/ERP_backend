-- Correction notices of the Vehicle Inspection module (docs/vehicle-inspection-api.md, "Correction notices").
-- One row per message: sent to Driver Support (the vehicle's regular driver) and shown to OP inside ERP.
-- Additive only; not auto-run. Run on kpattgroup_vehicles after 20261215_vehicle_inspection_schema.sql.
-- Rollback: DROP TABLE kpattgroup_vehicles.vi_correction_notices;

USE kpattgroup_vehicles;

CREATE TABLE IF NOT EXISTS vi_correction_notices (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  inspection_id INT UNSIGNED NOT NULL COMMENT 'the entry whose save raised the notice',
  event ENUM('CORRECTION_REQUIRED', 'CORRECTION_DONE') NOT NULL,
  message_id CHAR(36) NOT NULL COMMENT 'UUID sent to Driver Support; a resend reuses it',
  payload MEDIUMTEXT NOT NULL COMMENT 'the JSON message exactly as sent',
  registration_plate VARCHAR(50) NOT NULL,
  customer_code VARCHAR(5) NULL COMMENT 'scopes the notice to OP users of that factory',
  driver_code VARCHAR(20) NULL COMMENT 'vehicles_data.DRIVER_CODE when the notice was raised',
  driver_name VARCHAR(300) NULL,
  delivery_status ENUM('PENDING', 'SENT', 'FAILED', 'NO_DRIVER', 'DISABLED') NOT NULL,
  delivery_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  delivery_error VARCHAR(200) NULL,
  delivered_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  acknowledged_by_user_id INT UNSIGNED NULL,
  acknowledged_by_name VARCHAR(300) NULL,
  acknowledged_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_vi_correction_notices_message (message_id),
  KEY ix_vi_correction_notices_inspection (inspection_id),
  KEY ix_vi_correction_notices_customer (customer_code, acknowledged_at),
  CONSTRAINT fk_vi_correction_notices_inspection FOREIGN KEY (inspection_id) REFERENCES vi_inspections (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
