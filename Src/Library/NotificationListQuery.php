<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * Builds the SQL behind GET /v1/notifications and POST /v1/notifications/{sequence}/read/,
 * and parses their query parameters, so the endpoint only binds and runs it.
 *
 * Every query is scoped to one user: a notification belongs to them when it is about one of
 * their installations' repositories, or is their own (e.g. an integration error).
 */
class NotificationListQuery
{
    /** The statuses the list accepts; unread is the default. */
    public const STATUSES = ['unread', 'read', 'all'];

    /** Read notifications are history: only the most recently read are listed. */
    public const READ_LIMIT = 100;

    private const USER_SCOPE = "(InstallationId IN (SELECT InstallationId FROM user_installations"
        . " WHERE UserId = ? AND RemovedAt IS NULL) OR UserId = ?)";

    private const COLUMNS = "SELECT Sequence, RepositoryOwner, RepositoryName, InstallationId, Type, Title,"
        . " Message, Url, PullRequestId, PullRequestNumber, PullRequestNodeId, IsRead, ReadAt, CreatedAt"
        . " FROM notifications";


    /**
     * Parses a userId query parameter.
     *
     * @param mixed $userId The raw value.
     *
     * @return int|null The GitHub user id, or null when missing or not a whole number.
     */
    public function parseUserId(mixed $userId): ?int
    {
        if (is_int($userId) === true) {
            if ($userId < 0) {
                return null;
            }

            return $userId;
        }

        if (is_string($userId) === false || ctype_digit($userId) === false) {
            return null;
        }

        return (int) $userId;

    }//end parseUserId()


    /**
     * Parses a status query parameter.
     *
     * @param mixed $status The raw value; null when absent.
     *
     * @return string|null The status (unread when absent), or null when it isn't one of STATUSES.
     */
    public function parseStatus(mixed $status): ?string
    {
        if ($status === null) {
            return 'unread';
        }

        if (in_array($status, self::STATUSES, true) === false) {
            return null;
        }

        return $status;

    }//end parseStatus()


    /**
     * The list query for a status, and the types of its parameters: the user id, once per scope.
     *
     * @param string $status unread, read or all.
     *
     * @return array{0: string, 1: string} The SQL and its bind types.
     */
    public function listQuery(string $status): array
    {
        $unread = self::COLUMNS . " WHERE IsRead = FALSE AND " . self::USER_SCOPE;
        $read   = self::COLUMNS . " WHERE IsRead = TRUE AND " . self::USER_SCOPE
            . " ORDER BY ReadAt DESC LIMIT " . self::READ_LIMIT;

        return match ($status) {
            'unread' => [$unread . " ORDER BY CreatedAt DESC", 'ii'],
            'read'   => [$read, 'ii'],
            'all'    => ["SELECT * FROM (($unread) UNION ALL ($read)) AS listed ORDER BY CreatedAt DESC", 'iiii'],
        };

    }//end listQuery()


    /**
     * The update that marks one unread notification as read for a user who can see it.
     * Its parameters are the sequence, then the user id twice: bind them as "iii".
     *
     * @return string The SQL.
     */
    public function markReadQuery(): string
    {
        return "UPDATE notifications SET IsRead = TRUE, ReadAt = NOW()"
            . " WHERE Sequence = ? AND IsRead = FALSE AND " . self::USER_SCOPE;

    }//end markReadQuery()


}//end class
