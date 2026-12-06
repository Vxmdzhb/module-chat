-- ---------- the chat's API, audiences, PM and sound settings ----------
-- ============================================================
-- chat_message.audience  who a room message is for: 0 everyone, 1 members
--                        only ([M]), 2 staff only ([S]). Readers outside it
--                        never get the row.
-- chat_settings.pm_from  who may send this participant private messages:
--                        0 everyone, 1 members, 2 staff, 3 nobody (staff
--                        always may).
-- chat_settings.sound    a sound for what arrives: 0 off, 1 private
--                        messages, 2 those and mentions, 3 every message.
-- chat_attachment.encrypted  1 when the file on disk is sealed with the
--                        chat's upload key (Chat → upload_key).
-- The chat-api page: bots and apps read and post with a token (an OAuth
-- token with the chat scope, or an API key).
-- Idempotent.
-- ============================================================

ALTER TABLE `chat_message`
    ADD COLUMN IF NOT EXISTS `audience` TINYINT NOT NULL DEFAULT 0 AFTER `type`;

ALTER TABLE `chat_settings`
    ADD COLUMN IF NOT EXISTS `pm_from` TINYINT NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS `sound`   TINYINT NOT NULL DEFAULT 0;

ALTER TABLE `chat_attachment`
    ADD COLUMN IF NOT EXISTS `encrypted` TINYINT NOT NULL DEFAULT 0;

INSERT IGNORE INTO `page` (url_id, i18n, file_name, template, controller, hidden, comments)
VALUES ('WORDING_CHAT_API', 1, 'chat_api', 0, 1, 0, 0);

INSERT IGNORE INTO `page_closure` (ancestor, descendant)
SELECT id, id FROM `page` WHERE url_id = 'WORDING_CHAT_API';

INSERT IGNORE INTO `page_meta` (page_id, title, description)
SELECT id, '', '' FROM `page` WHERE url_id = 'WORDING_CHAT_API';

INSERT IGNORE INTO `page_robots` (page_id, `index`, follow)
SELECT id, 0, 0 FROM `page` WHERE url_id = 'WORDING_CHAT_API';

-- The refusal of a private message the recipient does not take is shown to
-- whoever sent it, as the chat's other messages are.
INSERT INTO `diagnostic_visibility` (`code`, `group_name`)
SELECT 'astrx.chat/pm_refused', g.group_name
  FROM (SELECT 'GUEST' AS group_name UNION ALL SELECT 'USER' UNION ALL SELECT 'MOD') g
 WHERE NOT EXISTS (SELECT 1 FROM `diagnostic_visibility` v WHERE v.`code` = 'astrx.chat/pm_refused');
