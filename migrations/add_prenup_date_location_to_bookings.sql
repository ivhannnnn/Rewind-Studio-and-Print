-- Migration: add prenup_date and prenup_location to bookings
-- Run this once against your production/local database before deploying
-- the updated booking form, e.g.:
--   mysql -u DB_USER -p DB_NAME < migrations/add_prenup_date_location_to_bookings.sql

ALTER TABLE bookings
    ADD COLUMN prenup_date DATE NULL AFTER prenup_info,
    ADD COLUMN prenup_location VARCHAR(200) NULL AFTER prenup_date;
