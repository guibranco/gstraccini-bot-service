<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * Something that waits on someone, as kept in the `notifications` table with
 * its `pending_actions` row (same type), for the website/portal to show until
 * it no longer waits.
 *
 * An item is identified by its type and link: one item per link and type,
 * updated rather than duplicated when it is seen again.
 */
abstract class PendingActionNotification
{
    /** The most characters of a title kept (the `Title` columns' size). */
    public const TITLE_MAX_LENGTH = 255;


    /**
     * Creates the notification.
     *
     * @param string      $owner             Repository owner.
     * @param string      $repo              Repository name.
     * @param int         $installationId    The GitHub App installation.
     * @param string      $url               The link, which identifies the item within its type.
     * @param string      $title             The title (at most 255 characters are kept).
     * @param string      $message           The message, in Markdown.
     * @param int|null    $pullRequestId     The pull request's id, when it belongs to one.
     * @param int|null    $pullRequestNumber The pull request's number.
     * @param string|null $pullRequestNodeId The pull request's GraphQL node id.
     */
    public function __construct(
        public readonly string $owner,
        public readonly string $repo,
        public readonly int $installationId,
        public readonly string $url,
        public readonly string $title,
        public readonly string $message,
        public readonly ?int $pullRequestId=null,
        public readonly ?int $pullRequestNumber=null,
        public readonly ?string $pullRequestNodeId=null
    ) {

    }//end __construct()


    /**
     * The notification type and pending action type.
     *
     * @return string
     */
    abstract public function type(): string;


}//end class
