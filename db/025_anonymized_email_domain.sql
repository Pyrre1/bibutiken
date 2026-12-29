-- Migration 025: anonymized addresses move from begaran.se (a real, registrable domain)
-- to the reserved anonymiserad.invalid (finding 75). Same local part, so they stay unique.

UPDATE customers
SET email = CONCAT(SUBSTRING_INDEX(email, '@', 1), '@anonymiserad.invalid')
WHERE email LIKE 'raderad+%@begaran.se';

UPDATE mail_log
SET recipient = CONCAT(SUBSTRING_INDEX(recipient, '@', 1), '@anonymiserad.invalid')
WHERE recipient LIKE 'raderad+%@begaran.se';
