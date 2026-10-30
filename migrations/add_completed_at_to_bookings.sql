-- Migration: add completed_at to bookings
-- Needed so the Sales Report can recognize the remaining package balance on
-- the date the admin actually clicked "Finish Event", for bookings that get
-- marked Completed without going through formal balance-payment verification.
-- Run this once against your production/local database before deploying, e.g.:
--   mysql -u DB_USER -p DB_NAME < migrations/add_completed_at_to_bookings.sql

ALTER TABLE bookings
    ADD COLUMN completed_at DATETIME NULL AFTER balance_paid_at;
