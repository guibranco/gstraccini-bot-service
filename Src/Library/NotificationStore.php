<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * Writes notifications to the `notifications` table, which the website/portal
 * lists through GET /v1/notifications: pull request notifications (seen by the
 * users of the installation) and user notifications (seen by that user only).
 * A pull request notification can also carry a `pending_actions` row, listed
 * through GET /v1/pending-actions, until the action it asks for is completed.
 */
class NotificationStore
{
    private const TABLE = 'notifications';

    private const PENDING_TABLE = 'pending_actions';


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
     * Adds a pull request notification together with its `pending_actions` row, or, when the pull
     * request already has an unread one of the same type and title, updates both instead (new
     * message and link, moved to the top of the list), so waiting on the user again doesn't pile
     * up notifications or pending actions. Deleting the unread notification (deleteUnread) removes
     * the pending action with it, through the `pending_actions` foreign key.
     *
     * @param PullRequestNotification $notification The notification.
     *
     * @return void
     *
     * @throws DatabaseException When the database can't be read or written.
     */
    public function upsertUnreadPendingAction(PullRequestNotification $notification): void
    {
        $title  = mb_substr($notification->title, 0, 255);
        $url    = mb_substr($notification->url, 0, 500);
        $table  = self::TABLE;
        $mysqli = connectToDatabase();

        try {
            $mysqli->begin_transaction();

            $stmt = $mysqli->prepare("SELECT Sequence FROM {$table} WHERE PullRequestNodeId = ? AND Type = ? AND Title = ? LIMIT 1 FOR UPDATE");
            $stmt->bind_param('sss', $notification->pullRequestNodeId, $notification->type, $title);
            $existing = $this->run($stmt)->get_result()->fetch_assoc();
            $stmt->close();

            $sequence = null;
            if ($existing !== null) {
                $candidate = (int) $existing['Sequence'];
                $stmt      = $mysqli->prepare(
                    "UPDATE {$table} SET RepositoryOwner = ?, RepositoryName = ?, InstallationId = ?, Message = ?, Url = ?, CreatedAt = NOW() WHERE Sequence = ?"
                );
                $stmt->bind_param(
                    'ssissi',
                    $notification->owner,
                    $notification->repo,
                    $notification->installationId,
                    $notification->message,
                    $url,
                    $candidate
                );
                $updated = $this->run($stmt)->affected_rows;
                $stmt->close();
                if ($updated > 0) {
                    $sequence = $candidate;
                }
            }

            if ($sequence === null) {
                $stmt = $mysqli->prepare(
                    "INSERT INTO {$table} (`RepositoryOwner`, `RepositoryName`, `InstallationId`, `Type`, `Title`, `Message`, `Url`, `PullRequestId`, `PullRequestNumber`, `PullRequestNodeId`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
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
                $this->run($stmt);
                $sequence = (int) $stmt->insert_id;
                $stmt->close();
            }

            $this->upsertPendingAction($mysqli, $sequence, $notification, $title, $url);

            $mysqli->commit();
        } catch (\Throwable $e) {
            $mysqli->rollback();
            throw $e;
        } finally {
            $mysqli->close();
        }

    }//end upsertUnreadPendingAction()


    /**
     * Updates the unread pending action of a notification, or adds one when it has none (never
     * added, or already read).
     *
     * @param \mysqli                 $mysqli       The database connection.
     * @param int                     $sequence     The notification's sequence.
     * @param PullRequestNotification $notification The notification.
     * @param string                  $title        The (truncated) title.
     * @param string                  $url          The (truncated) link.
     *
     * @return void
     *
     * @throws DatabaseException When the database can't be read or written.
     */
    private function upsertPendingAction(\mysqli $mysqli, int $sequence, PullRequestNotification $notification, string $title, string $url): void
    {
        $table = self::PENDING_TABLE;

        $stmt = $mysqli->prepare("SELECT Sequence FROM {$table} WHERE NotificationSequence = ? LIMIT 1 FOR UPDATE");
        $stmt->bind_param('i', $sequence);
        $existing = $this->run($stmt)->get_result()->fetch_assoc();
        $stmt->close();

        if ($existing !== null) {
            $pending = (int) $existing['Sequence'];
            $stmt    = $mysqli->prepare(
                "UPDATE {$table} SET RepositoryOwner = ?, RepositoryName = ?, InstallationId = ?, Description = ?, Url = ?, CreatedAt = NOW() WHERE Sequence = ?"
            );
            $stmt->bind_param(
                'ssissi',
                $notification->owner,
                $notification->repo,
                $notification->installationId,
                $notification->message,
                $url,
                $pending
            );
            $updated = $this->run($stmt)->affected_rows;
            $stmt->close();
            if ($updated > 0) {
                return;
            }
        }

        $stmt = $mysqli->prepare(
            "INSERT INTO {$table} (`NotificationSequence`, `RepositoryOwner`, `RepositoryName`, `InstallationId`, `ActionType`, `Title`, `Description`, `Url`, `PullRequestId`, `PullRequestNumber`, `PullRequestNodeId`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->bind_param(
            'ississssiis',
            $sequence,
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

    }//end upsertPendingAction()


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
    public function deleteUnread(string $pullRequestNodeId, string $type, string $title): int
    {
        $table  = self::TABLE;
        $title  = mb_substr($title, 0, 255);
        $mysqli = connectToDatabase();

        try {
            $sql  = "DELETE FROM {$table} WHERE PullRequestNodeId = ? AND Type = ? AND Title = ?";
            $stmt = $mysqli->prepare($sql);
            $stmt->bind_param('sss', $pullRequestNodeId, $type, $title);
            $deleted = $this->run($stmt)->affected_rows;
            $stmt->close();

            return $deleted;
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
     * Adds a notification with its pending action (e.g. a workflow run awaiting approval, a pull request
     * with merge conflicts) or, when its link already has an unread one of the same type, updates both
     * instead (moved to the top of the list), so an item seen twice while it waits doesn't pile up.
     *
     * @param PendingActionNotification $notification The notification.
     *
     * @return void
     *
     * @throws DatabaseException When the database can't be read or written.
     */
    public function upsertUnreadPendingAction(PendingActionNotification $notification): void
    {
        $table  = self::TABLE;
        $type   = $notification->type();
        $title  = mb_substr($notification->title, 0, PendingActionNotification::TITLE_MAX_LENGTH);
        $url    = mb_substr($notification->url, 0, 500);
        $mysqli = connectToDatabase();

        try {
            $mysqli->begin_transaction();

            $stmt = $mysqli->prepare("SELECT Sequence FROM {$table} WHERE Type = ? AND Url = ? AND IsRead = FALSE LIMIT 1 FOR UPDATE");
            $stmt->bind_param('ss', $type, $url);
            $existing = $this->run($stmt)->get_result()->fetch_assoc();
            $stmt->close();

            if ($existing !== null) {
                $sequence = (int) $existing['Sequence'];
                // The installation is refreshed too: a repository reinstalled since keeps its item listed.
                $stmt     = $mysqli->prepare("UPDATE {$table} SET Title = ?, Message = ?, InstallationId = ?, CreatedAt = NOW() WHERE Sequence = ?");
                $stmt->bind_param('ssii', $title, $notification->message, $notification->installationId, $sequence);
                $this->run($stmt)->close();

                $stmt = $mysqli->prepare("UPDATE pending_actions SET Title = ?, Description = ?, InstallationId = ?, CreatedAt = NOW() WHERE NotificationSequence = ? AND IsRead = FALSE");
                $stmt->bind_param('ssii', $title, $notification->message, $notification->installationId, $sequence);
                $updated = $this->run($stmt)->affected_rows;
                $stmt->close();

                if ($updated === 0) {
                    // Its pending action was read (or never written): the run still waits, so it is listed again.
                    $this->insertPendingAction($mysqli, $sequence, $notification, $title, $url);
                }

                $mysqli->commit();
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
                $type,
                $title,
                $notification->message,
                $url,
                $notification->pullRequestId,
                $notification->pullRequestNumber,
                $notification->pullRequestNodeId
            );
            $sequence = (int) $this->run($stmt)->insert_id;
            $stmt->close();

            $this->insertPendingAction($mysqli, $sequence, $notification, $title, $url);
            $mysqli->commit();
        } catch (\Throwable $e) {
            $mysqli->rollback();
            throw $e;
        } finally {
            $mysqli->close();
        }

    }//end upsertUnreadPendingAction()


    /**
     * Removes the unread notification and pending action of an item that no longer waits on anyone
     * (e.g. a run approved, rejected or done; a pull request whose conflicts are gone). Read
     * notifications are left alone as history.
     *
     * @param string $url  The item's link.
     * @param string $type The notification type (e.g. WorkflowRunApprovalNotification::TYPE).
     *
     * @return void
     *
     * @throws DatabaseException When the database can't be written.
     */
    public function deleteUnreadPendingAction(string $url, string $type): void
    {
        $table  = self::TABLE;
        $url    = mb_substr($url, 0, 500);
        $mysqli = connectToDatabase();

        try {
            // Both rows go together, so the notification and pending action views never disagree.
            $mysqli->begin_transaction();

            // A pending action read on its own (its notification still unread) or left behind by a read
            // notification goes too: nothing waits any more.
            $stmt = $mysqli->prepare("DELETE FROM pending_actions WHERE ActionType = ? AND Url = ? AND IsRead = FALSE");
            $stmt->bind_param('ss', $type, $url);
            $this->run($stmt)->close();

            $stmt = $mysqli->prepare("DELETE FROM {$table} WHERE Type = ? AND Url = ? AND IsRead = FALSE");
            $stmt->bind_param('ss', $type, $url);
            $this->run($stmt)->close();

            $mysqli->commit();
        } catch (\Throwable $e) {
            $mysqli->rollback();
            throw $e;
        } finally {
            $mysqli->close();
        }

    }//end deleteUnreadPendingAction()


    /**
     * Adds the pending action of a notification.
     *
     * @param \mysqli                         $mysqli       The open connection.
     * @param int                             $sequence     The notification's sequence.
     * @param PendingActionNotification $notification The notification.
     * @param string                    $title        Its title, cut to the column's size.
     * @param string                    $url          Its link, cut to the column's size.
     *
     * @return void
     *
     * @throws DatabaseException When the database can't be written.
     */
    private function insertPendingAction(\mysqli $mysqli, int $sequence, PendingActionNotification $notification, string $title, string $url): void
    {
        $type = $notification->type();
        $stmt = $mysqli->prepare(
            "INSERT INTO pending_actions
                (`NotificationSequence`, `RepositoryOwner`, `RepositoryName`, `InstallationId`, `ActionType`, `Title`,
                 `Description`, `Url`, `PullRequestId`, `PullRequestNumber`, `PullRequestNodeId`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->bind_param(
            'ississssiis',
            $sequence,
            $notification->owner,
            $notification->repo,
            $notification->installationId,
            $type,
            $title,
            $notification->message,
            $url,
            $notification->pullRequestId,
            $notification->pullRequestNumber,
            $notification->pullRequestNodeId
        );
        $this->run($stmt)->close();

    }//end insertPendingAction()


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
