<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * Writes pull request notifications to the `notifications` table, which the
 * website/portal lists through GET /v1/notifications.
 */
class NotificationStore
{
    private const TABLE = 'notifications';


    /**
     * Adds a notification or, when the pull request already has an unread one of the same
     * type and title, updates it instead (new message and link, moved to the top of the list),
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
        $table  = self::TABLE;
        $title  = mb_substr($notification->title, 0, 255);
        $url    = mb_substr($notification->url, 0, 500);
        $mysqli = connectToDatabase();

        try {
            $stmt = $mysqli->prepare(
                "SELECT Sequence FROM {$table} WHERE PullRequestNodeId = ? AND Type = ? AND Title = ? AND IsRead = FALSE LIMIT 1"
            );
            $stmt->bind_param('sss', $notification->pullRequestNodeId, $notification->type, $title);
            $existing = $this->run($stmt)->get_result()->fetch_assoc();
            $stmt->close();

            if ($existing !== null) {
                $sequence = (int) $existing['Sequence'];
                $stmt     = $mysqli->prepare("UPDATE {$table} SET Message = ?, Url = ?, CreatedAt = NOW() WHERE Sequence = ?");
                $stmt->bind_param('ssi', $notification->message, $url, $sequence);
                $this->run($stmt)->close();
                return;
            }

            $stmt = $mysqli->prepare(
                "INSERT INTO {$table}
                    (`RepositoryOwner`, `RepositoryName`, `InstallationId`, `Type`, `Title`, `Message`, `Url`,
                     `PullRequestId`, `PullRequestNumber`, `PullRequestNodeId`)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->bind_param(
                'ssissssiis',
                $notification->owner,
                $notification->repo,
                $notification->installationId,
                $notification->type,
                $title,
                $notification->message,
                $url,
                $notification->pullRequestId,
                $notification->pullRequestNumber,
                $notification->pullRequestNodeId
            );
            $this->run($stmt)->close();
        } finally {
            $mysqli->close();
        }

    }//end upsertUnread()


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
