-- Migration 028: write-offs ("Svinn", finding 161).
-- The owner takes units out of stock without a sale (broken, lost, own use). A write-off is a
-- local_sales row with kind 'write_off': FIFO consumes it like a shop sale, season close deletes
-- it, and a product with one is hidden instead of deleted, all without extra code.
-- The price FIFO stores for it is not shown. reason is optional.

ALTER TABLE local_sales
    ADD COLUMN kind ENUM('sale', 'write_off') NOT NULL DEFAULT 'sale',
    ADD COLUMN reason VARCHAR(200) NULL;
