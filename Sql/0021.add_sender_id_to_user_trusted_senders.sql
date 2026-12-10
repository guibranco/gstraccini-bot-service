-- Mirror of webhooks Sql/0053 (see webhooks docs/adr/0002): the live table is changed there.

-- Trusted pull request senders are matched by GitHub account id, not by login.
--
-- A login can be renamed and then claimed by another account, which would inherit the trust; the account id never
-- changes. gstraccini-bot-service looks the login up on GitHub when a sender is added and stores its id here, then
-- matches the id of the pull request's author.
--
-- * SenderId: the sender's GitHub account id (users and `[bot]` accounts alike). NULL only for the rows added before
--   this migration: the bot's API fills it in the next time the user's list is read, and a row without it is never
--   trusted.
-- * Login stays as the sender's display name, refreshed from GitHub when the id is filled in.

ALTER TABLE `user_trusted_senders`
    ADD COLUMN `SenderId` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `UserId`,
    ADD UNIQUE KEY `uq_user_trusted_senders_user_sender` (`UserId`, `SenderId`),
    ADD KEY `idx_user_trusted_senders_sender_id` (`SenderId`);
