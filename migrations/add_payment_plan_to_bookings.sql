-- Migration: add payment_plan to bookings
-- Lets a client choose to pay the full package price upfront instead of
-- the standard 30% down payment. Existing rows default to 'down_payment'
-- so today's behavior is unchanged for every booking made before this.
-- Run this once against your production/local database before deploying
-- the updated booking form, e.g.:
--   mysql -u DB_USER -p DB_NAME < migrations/add_payment_plan_to_bookings.sql

ALTER TABLE bookings
    ADD COLUMN payment_plan ENUM('down_payment','full') NOT NULL DEFAULT 'down_payment' AFTER down_payment;
