-- Migration: add phone_number to bookings
-- Run this once against your production/local database before deploying
-- the updated booking form, e.g.:
--   mysql -u DB_USER -p DB_NAME < migrations/add_phone_number_to_bookings.sql

ALTER TABLE bookings
    ADD COLUMN phone_number VARCHAR(20) NOT NULL DEFAULT '' AFTER location;
