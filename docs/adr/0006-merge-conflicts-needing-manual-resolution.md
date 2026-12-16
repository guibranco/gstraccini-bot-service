---
title: Track merge conflicts that need manual resolution as pending actions
---

When a Dependabot or Depfu pull request conflicts, the bot asks it to
`recreate`, and posts the request again (up to three times) when the
dependency bot never acknowledges it. Some conflicts still never clear: the
dependency bot ignores every request (ApiBR/sports-agenda-matches-worker#302
sat with three unanswered requests for days), or acknowledges one and never
recreates. A conflicting pull request from anyone else is never touched.
Nothing told the user about either, so they only found these by opening the
pull request.

Decision:

- `PullRequestsHandler::resolveConflicts` hands a conflicting pull request to
  `MergeConflictTracker`, which logs a `merge_conflict` notification together
  with its `pending_actions` row (same type), for the website/portal to show,
  when someone has to resolve it:
  - `author`: a pull request of anyone other than Dependabot or Depfu;
  - `recreate_unanswered`: the recreate requests were never acknowledged and
    the bot gave up (`RecreateRequestStatus::GAVE_UP`);
  - `recreate_stalled`: a request was acknowledged over a day ago
    (`MergeConflictTracker::STALLED_AFTER_SECONDS`) but the pull request still
    conflicts on the same head commit (a recreate replaces the head commit, so
    the request is tied to it).
- While a recreate request is in flight (not requested yet, waiting for its
  acknowledgement, or being posted again) there is no item, and an earlier one
  is withdrawn: e.g. a recreated pull request that conflicts again starts over.
- A pull request is identified by its link (`Url`, the pull request's
  `html_url`) and the type: one item per pull request, updated rather than
  duplicated when seen again. `NotificationStore`'s pending action methods take
  any `PendingActionNotification` (shared with `workflow_run_approval`, ADR
  0005) and delete by link and type.
- The item is withdrawn when GitHub reports the pull request as mergeable
  (`mergeable === true`; an `unknown` state doesn't count) and, through the
  existing clean-up, when it closes. Read notifications stay as history.

Not done: pull requests are only checked where `resolveConflicts` already
runs, i.e. when the owner's token is a collaborator; resolving the conflicts
from the website/portal.
