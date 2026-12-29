<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * A pull request whose merge conflicts won't clear on their own, as kept in the
 * `notifications` table with its `pending_actions` row, for the website/portal
 * to show until the conflicts are gone or the pull request closes.
 *
 * A pull request is identified by its link: one item per pull request.
 */
class MergeConflictNotification extends PendingActionNotification
{
    /** The notification type and pending action type. */
    public const TYPE = "merge_conflict";

    /** A pull request of someone other than Dependabot or Depfu: its author (or a maintainer) has to resolve them. */
    public const REASON_AUTHOR = "author";

    /** Dependabot or Depfu never acknowledged the recreate requests, and the bot stopped asking. */
    public const REASON_RECREATE_UNANSWERED = "recreate_unanswered";

    /** Dependabot or Depfu acknowledged a recreate request, but the pull request still conflicts on the same commit. */
    public const REASON_RECREATE_STALLED = "recreate_stalled";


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
