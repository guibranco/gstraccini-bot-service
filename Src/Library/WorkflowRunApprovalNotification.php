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
class WorkflowRunApprovalNotification extends PendingActionNotification
{
    /** The notification type and pending action type. */
    public const TYPE = "workflow_run_approval";

    /** A run from a fork (e.g. a first-time contributor's) waiting for "Approve and run". */
    public const REASON_APPROVAL = "approval";

    /** A run whose job deploys to a protected environment, waiting for "Review deployments". */
    public const REASON_DEPLOYMENT_REVIEW = "deployment_review";


    /**
     * The notification type and pending action type.
     *
     * @return string
     */
    public function type(): string
    {
        return self::TYPE;

    }//end type()


}//end class
