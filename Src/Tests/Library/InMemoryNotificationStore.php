<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\DatabaseException;
use GuiBranco\GStracciniBot\Library\NotificationStore;
use GuiBranco\GStracciniBot\Library\PullRequestNotification;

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
     * How many times an unread notification was updated instead of added.
     *
     * @var int
     */
    public int $updates = 0;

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


}//end class
