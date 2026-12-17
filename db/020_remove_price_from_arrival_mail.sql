-- 020: Remove {pris} from the seeded "Varor anlända" template.
-- Why: {pris} was the order-time estimate; the final price depends on the
-- wholesale round, so no mail states a price (decision 2026-11-24).
-- Only rewrites the untouched 017 seed. Afterwards, check for edited templates by hand:
--   SELECT id, namn FROM mail_templates WHERE CONCAT(amne, brodtext) LIKE '%{pris}%';

UPDATE mail_templates
SET brodtext   = 'Hej {namn},\n\nDina föranmälda varor har nu anlänt och är redo för avhämtning:\n\n{varor}\n\nMed vänliga hälsningar,\nSträngnäs Biredskap',
    updated_at = NOW()
WHERE namn = 'Varor anlända'
  AND brodtext = 'Hej {namn},\n\nDina föranmälda varor har nu anlänt och är redo för avhämtning.\n\nFör denna beställning landade priset på \n{varor}\n\n på {pris} kr\n\nMed vänliga hälsningar,\nSträngnäs Biredskap';
