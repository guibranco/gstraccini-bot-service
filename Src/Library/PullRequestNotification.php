<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * A notification about a pull request, as kept in the `notifications` table
 * and shown by the website/portal.
 */
class PullRequestNotification
{
    /** A workflow run failed because of a dependency (see DependencyFailureReporter). */
    public const TYPE_DEPENDENCY_PROBLEM = "dependency_problem";


    /**
     * Creates the notification.
     *
     * @param string $owner             Repository owner.
     * @param string $repo              Repository name.
     * @param int    $installationId    The GitHub App installation.
     * @param string $type              One of the TYPE_* constants.
     * @param string $title             The title (at most 255 characters are kept).
     * @param string $message           The message, in Markdown.
     * @param string $url               Where the notification leads, e.g. the pull request.
     * @param int    $pullRequestId     The pull request's id.
     * @param int    $pullRequestNumber The pull request's number.
     * @param string $pullRequestNodeId The pull request's GraphQL node id.
     */
    public function __construct(
        public readonly string $owner,
        public readonly string $repo,
        public readonly int $installationId,
        public readonly string $type,
        public readonly string $title,
        public readonly string $message,
        public readonly string $url,
        public readonly int $pullRequestId,
        public readonly int $pullRequestNumber,
        public readonly string $pullRequestNodeId
    ) {

    }//end __construct()


}//end class
