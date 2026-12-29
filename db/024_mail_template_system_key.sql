-- 024: Fixed key for the three templates the app sends itself (finding 40).
-- They were looked up by their editable name: renaming or deleting one stopped order
-- confirmations or emptied the arrival/reminder modals. system_key is set here only, never
-- by the admin form; NULL for the owner's own templates (NULLs never collide in a UNIQUE key).
-- namn is not unique, so each UPDATE takes the oldest match: a duplicate must not break the key.
-- After running on live: SELECT system_key, namn FROM mail_templates WHERE system_key IS NOT NULL
-- must return 3 rows. A template the owner renamed on the old site needs its key set by hand.

ALTER TABLE mail_templates
    ADD COLUMN system_key VARCHAR(50) NULL DEFAULT NULL AFTER id,
    ADD UNIQUE KEY uniq_system_key (system_key);

UPDATE mail_templates SET system_key = 'order_confirmation'
    WHERE namn = 'Orderbekräftelse' AND roll = 'vinterfoder' ORDER BY id LIMIT 1;

UPDATE mail_templates SET system_key = 'arrival'
    WHERE namn = 'Varor anlända' AND roll = 'vinterfoder' ORDER BY id LIMIT 1;

UPDATE mail_templates SET system_key = 'reminder'
    WHERE namn = 'Påminnelse' AND roll = 'vinterfoder' ORDER BY id LIMIT 1;
