<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * Writes notifications to the `notifications` table, which the website/portal
 * lists through GET /v1/notifications: pull request notifications (seen by the
 * users of the installation) and user notifications (seen by that user only).
 */
class NotificationStore
{
    private const TABLE = 'notifications';


    /**
     * Adds a pull request notification or, when the pull request already has an unread one of the
     * same type and title, updates it instead (new message and link, moved to the top of the list),
     * so a workflow that keeps failing doesn't pile up notifications.
     *
     * @param PullRequestNotification $notification The notification.
     *
     * @return void
     *
     * @throws DatabaseException When the database can't be read or written.
     */
    public function upsertUnread(PullRequestNotification $notification): void
    {
        $title = mb_substr($notification->title, 0, 255);
        $url   = mb_substr($notification->url, 0, 500);

        $this->upsert(
            ['PullRequestNodeId = ?', 'sss', [$notification->pullRequestNodeId, $notification->type, $title]],
            $notification->message,
            $url,
            [
                'RepositoryOwner'   => ['s', $notification->owner],
                'RepositoryName'    => ['s', $notification->repo],
                'InstallationId'    => ['i', $notification->installationId],
                'Type'              => ['s', $notification->type],
                'Title'             => ['s', $title],
                'Message'           => ['s', $notification->message],
                'Url'               => ['s', $url],
                'PullRequestId'     => ['i', $notification->pullRequestId],
                'PullRequestNumber' => ['i', $notification->pullRequestNumber],
                'PullRequestNodeId' => ['s', $notification->pullRequestNodeId],
            ]
        );

    }//end upsertUnread()


    /**
     * Removes the unread notification of a pull request with a given type and title: the problem it
     * reported no longer holds. A read one is left alone, like a pull request's closing does.
     *
     * @param string $pullRequestNodeId The pull request's node id.
     * @param string $type              The notification type.
     * @param string $title             The notification title.
     *
     * @return void
     *
     * @throws DatabaseException When the database can't be written.
     */
    public function deleteUnread(string $pullRequestNodeId, string $type, string $title): void
    {
        $table  = self::TABLE;
        $title  = mb_substr($title, 0, 255);
        $mysqli = connectToDatabase();

        try {
            $sql  = "DELETE FROM {$table} WHERE PullRequestNodeId = ? AND Type = ? AND Title = ? AND IsRead = FALSE";
            $stmt = $mysqli->prepare($sql);
            $stmt->bind_param('sss', $pullRequestNodeId, $type, $title);
            $this->run($stmt)->close();
        } finally {
            $mysqli->close();
        }

    }//end deleteUnread()


    /**
     * Adds a user notification or, when the user already has an unread one of the same type and
     * title, updates it instead (new message and link, moved to the top of the list), so a token
     * that keeps failing doesn't pile up notifications.
     *
     * @param UserNotification $notification The notification.
     *
     * @return void
     *
     * @throws DatabaseException When the database can't be read or written.
     */
    public function upsertUnreadForUser(UserNotification $notification): void
    {
        $title = mb_substr($notification->title, 0, 255);
        $url   = null;
        if ($notification->url !== null) {
            $url = mb_substr($notification->url, 0, 500);
        }

        $this->upsert(
            ['UserId = ?', 'iss', [$notification->userId, $notification->type, $title]],
            $notification->message,
            $url,
            [
                'UserId'  => ['i', $notification->userId],
                'Type'    => ['s', $notification->type],
                'Title'   => ['s', $title],
                'Message' => ['s', $notification->message],
                'Url'     => ['s', $url],
            ]
        );

    }//end upsertUnreadForUser()


    /**
     * Updates the unread notification matching the owner condition, type and title, or adds one.
     *
     * @param array{0: string, 1: string, 2: array} $match   The owner condition (e.g. `UserId = ?`), the bind
     *                                                       types of its value, the type and the title, and
     *                                                       those three values.
     * @param string                                $message The message to set on an existing notification.
     * @param string|null                           $url     The link to set on an existing notification.
     * @param array<string, array{0: string, 1: mixed}> $columns The columns of a new notification: name => [bind type, value].
     *
     * @return void
     *
     * @throws DatabaseException When the database can't be read or written.
     */
    private function upsert(array $match, string $message, ?string $url, array $columns): void
    {
        $table                    = self::TABLE;
        [$owner, $types, $values] = $match;
        $mysqli                   = connectToDatabase();

        try {
            $stmt = $mysqli->prepare("SELECT Sequence FROM {$table} WHERE {$owner} AND Type = ? AND Title = ? AND IsRead = FALSE LIMIT 1");
            $stmt->bind_param($types, ...$values);
            $existing = $this->run($stmt)->get_result()->fetch_assoc();
            $stmt->close();

            if ($existing !== null) {
                // Still unread when updated: one read in the meantime is left alone, and a new one is added.
                $sequence = (int) $existing['Sequence'];
                $stmt     = $mysqli->prepare("UPDATE {$table} SET Message = ?, Url = ?, CreatedAt = NOW() WHERE Sequence = ? AND IsRead = FALSE");
                $stmt->bind_param('ssi', $message, $url, $sequence);
                $updated = $this->run($stmt)->affected_rows;
                $stmt->close();
                if ($updated > 0) {
                    return;
                }
            }

            $names        = '`'.implode('`, `', array_keys($columns)).'`';
            $placeholders = implode(', ', array_fill(0, count($columns), '?'));
            $bindTypes    = implode('', array_column($columns, 0));
            $bindValues   = array_column($columns, 1);
            $stmt         = $mysqli->prepare("INSERT INTO {$table} ({$names}) VALUES ({$placeholders})");
            $stmt->bind_param($bindTypes, ...$bindValues);
            $this->run($stmt)->close();
        } finally {
            $mysqli->close();
        }

    }//end upsert()


    /**
     * Executes a prepared statement.
     *
     * @param \mysqli_stmt $stmt The statement.
     *
     * @return \mysqli_stmt The same statement.
     *
     * @throws DatabaseException When it fails.
     */
    private function run(\mysqli_stmt $stmt): \mysqli_stmt
    {
        if ($stmt->execute() === false) {
            $failure = statementFailed($stmt);
            $stmt->close();
            throw $failure;
        }

        return $stmt;

    }//end run()


}//end class
