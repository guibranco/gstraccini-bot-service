---
title: Track workflow runs awaiting approval as pending actions
---

A workflow run can wait on someone before it runs: a run from a fork (e.g. a
first-time contributor's pull request) waits for a maintainer to "Approve and
run" it, and GitHub reports it as `action_required`; a run whose job deploys
to a protected environment waits for "Review deployments", reported as
`waiting`. Nothing told the user about either, so a contributor's pull request
could sit with no checks until someone opened the Actions tab.

Decision:

- `WorkflowRunsHandler` hands such a run to `WorkflowRunApprovalTracker`,
  which checks with GitHub that it still waits and logs a
  `workflow_run_approval` notification together with its `pending_actions`
  row (same type), for the website/portal to show.
- A run is identified by its link (`Url`,
  `https://github.com/{owner}/{repo}/actions/runs/{id}`): one item per run,
  updated rather than duplicated when the run is seen again. The pull request
  columns are filled when the run belongs to an open pull request, found from
  the run, else its head commit, else the fork's branch (GitHub lists no pull
  request on a fork's run); a deployment on a push has none.
- The item is withdrawn (unread notification and unread pending action) when
  the run completes for any other reason (approved runs complete, rejected
  ones are cancelled) and, through the existing clean-up, when its pull
  request closes. Read notifications stay as history.
- The webhooks repository queues a run for this service when it arrives
  waiting (`action_required` or `waiting`), not only when it completes.

Not done: approving the run from the website/portal (the
`POST .../actions/runs/{id}/approve` and `pending_deployments` endpoints);
the item links to the run on GitHub instead.
