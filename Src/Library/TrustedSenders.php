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
 * installation user's own stored token, never the service-wide fallback secret, so
 * a list someone else controls can't make the bot owner's account approve.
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
    private const LOGIN_PATTERN = '/^(?=.{1,39}(?:\[bot\])?$)[A-Za-z0-9](?:[A-Za-z0-9]|-(?=[A-Za-z0-9]))*(?:\[bot\])?$/';


    /**
     * Whether a value is a valid GitHub login (user or `[bot]` app).
     *
     * @param string $login The login to check.
     *
     * @return boolean
     */
    public static function isValidLogin(string $login): bool
    {
        return preg_match(self::LOGIN_PATTERN, $login) === 1;

    }//end isValidLogin()


    /**
     * The built-in senders, trusted for everyone (the auto review submitters of the config).
     *
     * @param object $config The bot configuration.
     *
     * @return string[]
     */
    public static function builtIn(object $config): array
    {
        return array_values(($config->pullRequests->autoReviewSubmitters ?? []));

    }//end builtIn()


    /**
     * Whether a login is in a list, ignoring case as GitHub does.
     *
     * @param string   $login  The login.
     * @param string[] $logins The list.
     *
     * @return boolean
     */
    public static function contains(string $login, array $logins): bool
    {
        foreach ($logins as $candidate) {
            if (strcasecmp((string) $candidate, $login) === 0) {
                return true;
            }
        }

        return false;

    }//end contains()


    /**
     * Whether a user of the installation added the sender to their trusted senders.
     *
     * @param int    $installationId The installation the pull request belongs to.
     * @param string $sender         The login of the pull request sender.
     *
     * @return boolean False when no user did, or when the list can't be read.
     */
    public function isTrustedOnInstallation(int $installationId, string $sender): bool
    {
        global $logStream;

        if ($installationId <= 0 || self::isValidLogin($sender) === false) {
            return false;
        }

        try {
            return $this->readTrustedOnInstallation($installationId, $sender);
        } catch (Exception $exception) {
            // Trust is never granted when the list can't be read.
            $context = [];
            $context["installationId"] = $installationId;
            $context["sender"] = $sender;
            $context["error"] = $exception->getMessage();
            $logStream?->error("Unable to read the trusted senders of installation #{installationId} for {sender}: {error}", $context, "trusted_senders");
            return false;
        }

    }//end isTrustedOnInstallation()


    /**
     * Looks the sender up in the trusted senders of the installation's active users.
     *
     * @param int    $installationId The installation.
     * @param string $sender         The sender's login.
     *
     * @return boolean
     *
     * @throws DatabaseException When the database can't be read.
     */
    protected function readTrustedOnInstallation(int $installationId, string $sender): bool
    {
        $sql = "SELECT 1
                FROM user_installations uins
                INNER JOIN user_trusted_senders uts ON uts.UserId = uins.UserId
                WHERE uins.InstallationId = ? AND uins.RemovedAt IS NULL AND uts.Login = ?
                LIMIT 1";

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
        $found = ($result->fetch_row() !== null);
        $result->close();
        $stmt->close();
        $mysqli->close();

        return $found;

    }//end readTrustedOnInstallation()


}//end class
