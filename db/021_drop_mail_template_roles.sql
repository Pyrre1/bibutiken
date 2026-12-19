-- 021: Drop mail_template_roles (created in 018).
-- Why: the app never read or wrote it; every query uses mail_templates.roll.
-- A template has exactly one role (mail is sent and unsubscribed per role),
-- so the many-to-many table only went stale. mail_templates.roll stays.
-- 018 is kept unchanged because applied migrations are never edited.

DROP TABLE IF EXISTS mail_template_roles;
