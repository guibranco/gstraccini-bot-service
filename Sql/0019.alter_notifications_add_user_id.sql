-- Mirror of the webhooks migration that changes this table: the live `notifications` table is changed there.

-- Notifications that belong to a user rather than to an installation's repository, starting with integration
-- errors: when GitHub refuses a user's stored token (HTTP 401/403) or the stored value can't be decrypted, the
-- user gets an `integration_error` notification.
--
-- * UserId: the GitHub user the notification is for; NULL for the installation-scoped notifications.
--   GET /v1/notifications returns the user's own notifications next to those of their installations.
-- * RepositoryOwner / RepositoryName: NULL for a notification that is about no repository.

ALTER TABLE notifications
    ADD COLUMN UserId BIGINT UNSIGNED NULL DEFAULT NULL AFTER InstallationId,
    MODIFY COLUMN RepositoryOwner VARCHAR(250) NULL,
    MODIFY COLUMN RepositoryName VARCHAR(250) NULL;

CREATE INDEX idx_notifications_user_id ON notifications (UserId);
