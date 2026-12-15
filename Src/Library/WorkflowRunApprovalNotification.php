<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * A workflow run that waits on someone before it can run, as kept in the
 * `notifications` table with its `pending_actions` row, for the website/portal
 * to show until the run is approved (or rejected) or its pull request closes.
 *
 * A run is identified by its link: one item per run, whichever pull request
 * it belongs to (a run of a push to a protected branch has none).
 */
class WorkflowRunApprovalNotification
{
    /** The notification type and pending action type. */
    public const TYPE = "workflow_run_approval";

    /** A run from a fork (e.g. a first-time contributor's) waiting for "Approve and run". */
    public const REASON_APPROVAL = "approval";

    /** A run whose job deploys to a protected environment, waiting for "Review deployments". */
    public const REASON_DEPLOYMENT_REVIEW = "deployment_review";


    /**
     * Creates the notification.
     *
     * @param string      $owner             Repository owner.
     * @param string      $repo              Repository name.
     * @param int         $installationId    The GitHub App installation.
     * @param string      $url               The run's link, which identifies it.
     * @param string      $title             The title (at most 255 characters are kept).
     * @param string      $message           The message, in Markdown.
     * @param int|null    $pullRequestId     The pull request's id, when the run belongs to one.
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
        public readonly ?int $pullRequestId = null,
        public readonly ?int $pullRequestNumber = null,
        public readonly ?string $pullRequestNodeId = null
    ) {

    }//end __construct()


    /**
     * The link of a run, the same whether it comes from the API or is built from the stored row.
     *
     * @param string $owner Repository owner.
     * @param string $repo  Repository name.
     * @param int    $runId The run.
     *
     * @return string
     */
    public static function runUrl(string $owner, string $repo, int $runId): string
    {
        return "https://github.com/{$owner}/{$repo}/actions/runs/{$runId}";

    }//end runUrl()


}//end class
