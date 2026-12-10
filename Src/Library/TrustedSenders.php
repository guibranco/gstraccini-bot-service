<?php

namespace GuiBranco\GStracciniBot\Library;

use Exception;

/**
 * Trusted pull request senders: GitHub logins whose pull requests the bot
 * automatically reviews and merges once every check passes.
 *
 * Two sources are combined:
 *
 * * The built-in senders, trusted for everyone: `pullRequests.autoReviewSubmitters`
 *   (auto review) and `pullRequests.autoMergeSubmitters` (auto merge) in the config.
 * * The senders a user added from the portal / website settings
 *   (`user_trusted_senders`), trusted on the repositories of every installation the
 *   user is mapped to in `user_installations`.
 *
 * A user-added sender gets the owner's approval only when the owner token is the
 * stored token of a user who trusted that sender, never another user's token nor the
 * service-wide fallback secret, so nobody's account approves for a list it doesn't own.
 */
class TrustedSenders
{
    /**
     * The most senders a user can add.
     */
    public const MAX_PER_USER = 50;

    /**
     * A GitHub login: up to 39 letters, digits or single hyphens, not starting or
     * ending with a hyphen, optionally followed by `[bot]` for a GitHub App.
     */
    private const LOGIN_PATTERN =
        '/^(?=.{1,39}(?:\[bot\])?$)[A-Za-z0-9](?:[A-Za-z0-9]|-(?=[A-Za-z0-9]))*(?:\[bot\])?$/';


    /**
     * Whether a value is a valid GitHub login (user or `[bot]` app).
     *
     * @param string $login The login to check.
     *
     * @return boolean
     */
    public function isValidLogin(string $login): bool
    {
        return preg_match(self::LOGIN_PATTERN, $login) === 1;

    }//end isValidLogin()


    /**
     * The built-in senders, trusted for everyone: the auto review and auto merge submitters of the config.
     *
     * @param object $config The bot configuration.
     *
     * @return string[]
     */
    public function builtIn(object $config): array
    {
        $review = ($config->pullRequests->autoReviewSubmitters ?? []);
        $merge = ($config->pullRequests->autoMergeSubmitters ?? []);

        return array_values(array_unique(array_merge($review, $merge)));

    }//end builtIn()


    /**
     * Whether a login is in a list, ignoring case as GitHub does.
     *
     * @param string   $login  The login.
     * @param string[] $logins The list.
     *
     * @return boolean
     */
    public function contains(string $login, array $logins): bool
    {
        foreach ($logins as $candidate) {
            if (strcasecmp((string) $candidate, $login) === 0) {
                return true;
            }
        }

        return false;

    }//end contains()


    /**
     * Finds the users of the installation who added the sender to their trusted senders.
     *
     * @param int    $installationId The installation the pull request belongs to.
     * @param string $sender         The login of the pull request sender.
     *
     * @return TrustedSenderMatch Not trusted when no user did, or when the list can't be read.
     */
    public function findOnInstallation(int $installationId, string $sender): TrustedSenderMatch
    {
        global $logStream;

        if ($installationId <= 0 || $this->isValidLogin($sender) === false) {
            return new TrustedSenderMatch(false, []);
        }

        try {
            $trustedBy = $this->readTrustedBy($installationId, $sender);
        } catch (Exception $exception) {
            // Trust is never granted when the list can't be read.
            $context = [];
            $context["installationId"] = $installationId;
            $context["sender"] = $sender;
            $context["error"] = $exception->getMessage();
            $logStream?->error(
                "Unable to read the trusted senders of installation #{installationId} for {sender}: {error}",
                $context,
                "trusted_senders"
            );
            return new TrustedSenderMatch(false, []);
        }

        if ($trustedBy === null) {
            return new TrustedSenderMatch(false, []);
        }

        return new TrustedSenderMatch(true, $trustedBy);

    }//end findOnInstallation()


    /**
     * Reads the logins of the installation's active users who trusted the sender.
     *
     * @param int    $installationId The installation.
     * @param string $sender         The sender's login.
     *
     * @return string[]|null The logins (a user without a known login is left out), or null when no user did.
     *
     * @throws DatabaseException When the database can't be read.
     */
    protected function readTrustedBy(int $installationId, string $sender): ?array
    {
        $sql = "SELECT gu.Login AS login
                FROM user_installations uins
                INNER JOIN user_trusted_senders uts ON uts.UserId = uins.UserId
                LEFT JOIN github_users gu
                    ON gu.Sequence = (SELECT MAX(Sequence) FROM github_users WHERE UserId = uins.UserId)
                WHERE uins.InstallationId = ? AND uins.RemovedAt IS NULL AND uts.Login = ?";

        $mysqli = connectToDatabase();
        $stmt = $mysqli->prepare($sql);
        $stmt->bind_param("is", $installationId, $sender);
        if ($stmt->execute() === false) {
            $failure = statementFailed($stmt);
            $stmt->close();
            $mysqli->close();
            throw $failure;
        }

        $result = $stmt->get_result();
        $rows = $result->fetch_all(MYSQLI_ASSOC);
        $result->close();
        $stmt->close();
        $mysqli->close();

        if (count($rows) === 0) {
            return null;
        }

        return array_values(array_filter(array_column($rows, "login")));

    }//end readTrustedBy()


}//end class
