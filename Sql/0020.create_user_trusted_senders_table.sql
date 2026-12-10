-- Mirror of webhooks Sql/0052 (see webhooks docs/adr/0002): the live table is created there.

-- Trusted pull request senders of GStraccini-bot.
--
-- GitHub logins (users or GitHub Apps, e.g. `renovate[bot]`) whose pull requests the bot automatically reviews
-- and merges once every check passes, on the repositories of the installations the user is mapped to in
-- user_installations. They come on top of the built-in senders of the bot's config
-- (`pullRequests.autoReviewSubmitters` / `autoMergeSubmitters`), which are trusted for everyone and not stored here.
--
-- * UserId: the GitHub user who added the sender through the website / portal (the same id as user_settings.UserId).
--   The bot only approves as owner with the stored token of a user who trusted the sender.
-- * Login: the sender's GitHub login. The collation is case-insensitive, as GitHub logins are.
--
-- Read and written only by gstraccini-bot-service, like the other bot interface tables
-- (see docs/adr/0002-defer-bot-interface-schema-split.md); no code under Src/ uses it.

CREATE TABLE IF NOT EXISTS
    `user_trusted_senders` (
        `UserId` BIGINT UNSIGNED NOT NULL,
        `Login` VARCHAR(100) NOT NULL,
        `CreatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`UserId`, `Login`),
        KEY `idx_user_trusted_senders_login` (`Login`)
    ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE utf8mb4_unicode_ci;
