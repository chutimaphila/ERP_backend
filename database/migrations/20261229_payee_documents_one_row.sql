-- Payee documents: one row per vehicle, the ID card copy and the bank book page side by side (user decision 2026-12-29).
-- Run it after 20261229_payment_tax_signature_documents.sql and right before uploading the new code:
-- until then the "documents" menu of ข้อมูลผู้รับเงิน answers with an error; nothing else uses this table.
-- Back up kpattgroup_account first. Run once, with an account that may CREATE and ALTER.
USE kpattgroup_account;

CREATE TABLE payee_documents_new (
  vehicle_id INT UNSIGNED NOT NULL COMMENT 'kpattgroup_admin.vehicles_data.ID',
  id_card_file VARCHAR(40) NULL COMMENT 'ID card copy: Base64 of the name on disk',
  id_card_mime_type VARCHAR(50) NULL,
  id_card_owner_name VARCHAR(100) NULL COMMENT 'vehicles_data.OWNER_NAME when this was uploaded',
  id_card_uploaded_at DATETIME NULL,
  bank_book_file VARCHAR(40) NULL COMMENT 'bank book page: Base64 of the name on disk',
  bank_book_mime_type VARCHAR(50) NULL,
  bank_book_owner_name VARCHAR(100) NULL COMMENT 'vehicles_data.OWNER_NAME when this was uploaded',
  bank_book_uploaded_at DATETIME NULL,
  PRIMARY KEY (vehicle_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The newest document of each kind moves over; the user's own file names and the uploader are not kept.
INSERT INTO payee_documents_new (
  vehicle_id,
  id_card_file, id_card_mime_type, id_card_owner_name, id_card_uploaded_at,
  bank_book_file, bank_book_mime_type, bank_book_owner_name, bank_book_uploaded_at
)
SELECT newest.vehicle_id,
  card.stored_name, card.mime_type, card.owner_name, card.created_at,
  book.stored_name, book.mime_type, book.owner_name, book.created_at
FROM (
  SELECT vehicle_id,
    MAX(CASE WHEN kind = 'id_card' THEN id END) AS card_id,
    MAX(CASE WHEN kind = 'bank_book' THEN id END) AS book_id
  FROM payee_documents GROUP BY vehicle_id
) AS newest
LEFT JOIN payee_documents AS card ON card.id = newest.card_id
LEFT JOIN payee_documents AS book ON book.id = newest.book_id;

RENAME TABLE payee_documents TO payee_documents_old, payee_documents_new TO payee_documents;

-- After checking the page, remove the old table by hand:
-- DROP TABLE kpattgroup_account.payee_documents_old;
