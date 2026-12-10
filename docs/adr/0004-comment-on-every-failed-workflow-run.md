---
title: Comment on every failed workflow run of a pull request
---

`WorkflowRunsHandler` only commented on a failed run when its job logs
showed a dependency problem (`DependencyFailureDetector`). Any other failure
was logged to LogStream as "no job failed because of a dependency" and left
silently, so a pull request could sit red with nothing from the bot, as
GuilhermeStracini/POC-dotnet-source-generator#184 did when the CSharpier
linter action failed it on an out-of-support target framework.

Decision:

- An out-of-support or too-new .NET target framework is a dependency
  problem (`DependencyFailure::KIND_FRAMEWORK`): the CSharpier linter
  action's error-mode report, `NETSDK1138` treated as an error, and
  `NETSDK1045`. The comment advises retargeting instead of updating packages.
  From the linter's lines only the project path, the framework and the
  end-of-support date are kept: the rest is the job's own output.
- When no dependency problem is recognised, the open pull requests still get
  a comment, "❌ Workflow failed" (`DependencyFailureCommentBuilder::buildFailure`):
  every failed or timed out job and step is named and linked. The first five
  get a log excerpt (`WorkflowLogExcerpt`) from a few lines before the first
  `##[error]` to the last one, or the end of the step's log when it printed
  none, at most 40 lines (the start and the end, so the last error stays)
  of at most 500 characters; the others are linked after them. A job whose
  log is gone, or whose step printed nothing, says so. The whole comment
  stays under 60,000 characters (GitHub refuses one over 65,536): names are
  cut at 200 characters, the links get up to 20,000, and the excerpts share
  what is left, an excerpt that doesn't fit being left out with its job
  still named. Links that don't fit are counted and pointed to the run's
  page, which lists every job.
- Posting log excerpts is deliberate: they reach the same people who can read
  the job log (repository read access), and GitHub masks registered secrets
  before serving it. The comment does outlive the log's retention.
- Both kinds share the workflow's comment and its marker
  (`<!-- gstraccini-bot:dependency-failure:{workflowId} -->`), so a pull
  request has at most one bot comment per workflow, showing its latest
  failure whichever kind it is. The marker keeps its old name so existing
  comments are found again.
- Only a dependency problem logs a "📦 Dependency problem" notification for
  the website/portal; any other failure is the pull request's own business.
  When a later failure of the same workflow is not a dependency problem, the
  workflow's unread notification is withdrawn (`NotificationStore::deleteUnread`),
  so the portal doesn't keep a problem the comment no longer shows.

Consequences:

- Every failing workflow on an open pull request gets a comment, including
  ones whose action already comments itself (the CSharpier linter does).
- The comment is not updated or removed when the workflow passes again:
  completed runs that didn't fail are still only marked as processed.
