<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * A notification for one user, about no repository (e.g. an integration error),
 * as kept in the `notifications` table with its `UserId` and shown by the website/portal.
 */
class UserNotification
{
    /** A stored integration (token, API key) was refused or can't be used. */
    public const TYPE_INTEGRATION_ERROR = "integration_error";


    /**
     * Creates the notification.
     *
     * @param int         $userId  The GitHub user the notification is for.
     * @param string      $type    One of the TYPE_* constants.
     * @param string      $title   The title (at most 255 characters are kept).
     * @param string      $message The message, in Markdown.
     * @param string|null $url     Where the notification leads; null to let the website/portal choose.
     */
    public function __construct(
        public readonly int $userId,
        public readonly string $type,
        public readonly string $title,
        public readonly string $message,
        public readonly ?string $url = null
    ) {

    }//end __construct()


}//end class
