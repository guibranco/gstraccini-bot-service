-- Mirror of the webhooks migration that adds this column: the live `user_integrations` table is changed there.

-- When the last error of a user's integration happened.
--
-- gstraccini-bot-service writes `LastError` (and now `LastErrorAt`) when a stored integration can't be used:
--
-- * the stored value can't be decrypted                              → Status `Error`
-- * GitHub rejects the stored GitHub token (HTTP 401)                → Status `Error`, the token is no longer used
-- * GitHub refuses a request made with it (HTTP 403, not rate limit) → Status unchanged, the token is still used
--
-- The bot's API returns it (GET /v1/integrations/ → `lastErrorAt`) so the portal can show when it happened.
-- Saving the integration again through the API clears both columns.

ALTER TABLE `user_integrations`
    ADD COLUMN `LastErrorAt` TIMESTAMP NULL DEFAULT NULL AFTER `LastError`;
