<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\DatabaseException;
use GuiBranco\GStracciniBot\Library\NotificationStore;
use GuiBranco\GStracciniBot\Library\PendingActionNotification;
use GuiBranco\GStracciniBot\Library\PullRequestNotification;
use GuiBranco\GStracciniBot\Library\UserNotification;

/**
 * Notification store whose table is an in-memory list.
 */
class InMemoryNotificationStore extends NotificationStore
{
    /**
     * The unread notifications, keyed by pull request node id, type and title.
     *
     * @var PullRequestNotification[]
     */
    public array $unread = [];

    /**
     * The unread pending actions, keyed by pull request node id, type and title.
     *
     * @var PullRequestNotification[]
     */
    public array $pendingActions = [];

    /**
     * The unread user notifications, keyed by user id, type and title.
     *
     * @var UserNotification[]
     */
    public array $unreadForUsers = [];

    /**
     * How many times an unread notification was updated instead of added.
     *
     * @var int
     */
    public int $updates = 0;

    /**
     * The unread items with a pending action (notification and pending action), keyed by link.
     *
     * @var PendingActionNotification[]
     */
    public array $pendingActions = [];

    /**
     * Whether every call fails as an unreachable database would.
     *
     * @var bool
     */
    public bool $databaseDown = false;


    /**
     * Keeps the notification, replacing the unread one of the same pull request, type and title.
     *
     * @param PullRequestNotification $notification The notification.
     *
     * @return void
     *
     * @throws DatabaseException When the database is down.
     */
    public function upsertUnread(PullRequestNotification $notification): void
    {
        if ($this->databaseDown === true) {
            throw new DatabaseException("Connection refused");
        }

        $key = "{$notification->pullRequestNodeId}|{$notification->type}|{$notification->title}";
        if (isset($this->unread[$key]) === true) {
            $this->updates++;
        }

        $this->unread[$key] = $notification;

    }//end upsertUnread()


    /**
     * Keeps the notification and its pending action, replacing those of the same pull request, type and title.
     *
     * @param PullRequestNotification $notification The notification.
     *
     * @return void
     *
     * @throws DatabaseException When the database is down.
     */
    public function upsertUnreadPendingAction(PullRequestNotification $notification): void
    {
        if ($this->databaseDown === true) {
            throw new DatabaseException("Connection refused");
        }

        $key = "{$notification->pullRequestNodeId}|{$notification->type}|{$notification->title}";
        if (isset($this->pendingActions[$key]) === true) {
            $this->updates++;
        }

        $this->unread[$key]         = $notification;
        $this->pendingActions[$key] = $notification;

    }//end upsertUnreadPendingAction()


    /**
     * Drops the unread notification of the pull request with that type and title, and its pending action.
     *
     * @param string $pullRequestNodeId The pull request's node id.
     * @param string $type              The notification type.
     * @param string $title             The notification title.
     *
     * @return void
     *
     * @throws DatabaseException When the database is down.
     */
    public function deleteUnread(string $pullRequestNodeId, string $type, string $title): int
    {
        if ($this->databaseDown === true) {
            throw new DatabaseException("Connection refused");
        }

        $key  = "{$pullRequestNodeId}|{$type}|{$title}";
        $done = isset($this->unread[$key]) === true;
        if ($done === true) {
            unset($this->unread[$key]);
            unset($this->pendingActions[$key]);
        }

        return $done === true ? 1 : 0;

    }//end deleteUnread()


    /**
     * Keeps the user notification, replacing the unread one of the same user, type and title.
     *
     * @param UserNotification $notification The notification.
     *
     * @return void
     *
     * @throws DatabaseException When the database is down.
     */
    public function upsertUnreadForUser(UserNotification $notification): void
    {
        if ($this->databaseDown === true) {
            throw new DatabaseException("Connection refused");
        }

        $key = "{$notification->userId}|{$notification->type}|{$notification->title}";
        if (isset($this->unreadForUsers[$key]) === true) {
            $this->updates++;
        }

        $this->unreadForUsers[$key] = $notification;

    }//end upsertUnreadForUser()


    /**
     * Keeps the item, replacing the unread one of its link.
     *
     * @param PendingActionNotification $notification The notification.
     *
     * @return void
     *
     * @throws DatabaseException When the database is down.
     */
    public function upsertUnreadPendingAction(PendingActionNotification $notification): void
    {
        if ($this->databaseDown === true) {
            throw new DatabaseException("Connection refused");
        }

        if (isset($this->pendingActions[$notification->url]) === true) {
            $this->updates++;
        }

        $this->pendingActions[$notification->url] = $notification;

    }//end upsertUnreadPendingAction()


    /**
     * Drops the unread item of that link and type.
     *
     * @param string $url  The item's link.
     * @param string $type The notification type.
     *
     * @return void
     *
     * @throws DatabaseException When the database is down.
     */
    public function deleteUnreadPendingAction(string $url, string $type): void
    {
        if ($this->databaseDown === true) {
            throw new DatabaseException("Connection refused");
        }

        if (isset($this->pendingActions[$url]) === true && $this->pendingActions[$url]->type() === $type) {
            unset($this->pendingActions[$url]);
        }

    }//end deleteUnreadPendingAction()


}//end class
