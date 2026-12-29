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

    /** The pull request is waiting on the user (see ActionRequiredNotifier). */
    public const TYPE_ACTION_REQUIRED = "action_required";


    /**
     * Where the notification leads: the pull request.
     *
     * @var string
     */
    public readonly string $url;

    /**
     * The pull request's id.
     *
     * @var int
     */
    public readonly int $pullRequestId;

    /**
     * The pull request's number.
     *
     * @var int
     */
    public readonly int $pullRequestNumber;

    /**
     * The pull request's GraphQL node id.
     *
     * @var string
     */
    public readonly string $pullRequestNodeId;


    /**
     * Creates the notification.
     *
     * @param string $owner          Repository owner.
     * @param string $repo           Repository name.
     * @param int    $installationId The GitHub App installation.
     * @param string $type           One of the TYPE_* constants.
     * @param string $title          The title (at most 255 characters are kept).
     * @param string $message        The message, in Markdown.
     * @param object $pullRequest    The pull request as GitHub returns it (id, number, node_id, html_url).
     */
    public function __construct(
        public readonly string $owner,
        public readonly string $repo,
        public readonly int $installationId,
        public readonly string $type,
        public readonly string $title,
        public readonly string $message,
        object $pullRequest
    ) {
        $this->pullRequestNumber = (int) ($pullRequest->number ?? 0);
        $this->pullRequestId     = (int) ($pullRequest->id ?? 0);
        $this->pullRequestNodeId = (string) ($pullRequest->node_id ?? "");
        $this->url = (string) ($pullRequest->html_url ?? "https://github.com/{$owner}/{$repo}/pull/{$this->pullRequestNumber}");

    }//end __construct()


}//end class
