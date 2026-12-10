-- The live table is created by the webhooks repository's migrations (the shared database, see webhooks
-- docs/adr/0002): this file must be mirrored there before the trusted senders feature is deployed.

-- Trusted pull request senders: GitHub logins (users or bots) whose pull requests the bot automatically
-- reviews and merges, once every check passes, on the repositories of the user's installations.
--
-- * UserId: the GitHub user who added the sender (from the portal / website settings).
-- * Login: the sender's GitHub login, e.g. `renovate[bot]`. The column collation is case-insensitive, as GitHub
--   logins are.
--
-- The built-in senders (`pullRequests.autoReviewSubmitters` in the config) are trusted for everyone and are not
-- stored here.

CREATE TABLE
    `user_trusted_senders` (
        `UserId` BIGINT UNSIGNED NOT NULL,
        `Login` VARCHAR(100) NOT NULL,
        `CreatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`UserId`, `Login`)
    ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

CREATE INDEX idx_user_trusted_senders_login ON user_trusted_senders (`Login`);
