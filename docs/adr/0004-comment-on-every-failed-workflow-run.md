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
- When no dependency problem is recognised, the open pull requests still get
  a comment, "❌ Workflow failed" (`DependencyFailureCommentBuilder::buildFailure`):
  each failed job and step, with a log excerpt (`WorkflowLogExcerpt`) from a
  few lines before the first `##[error]` to the last one, or the end of the
  step's log when it printed none; a job whose log is gone is still listed.
- Both kinds share the workflow's comment and its marker
  (`<!-- gstraccini-bot:dependency-failure:{workflowId} -->`), so a pull
  request has at most one bot comment per workflow, showing its latest
  failure whichever kind it is. The marker keeps its old name so existing
  comments are found again.
- Only a dependency problem logs a "📦 Dependency problem" notification for
  the website/portal; any other failure is the pull request's own business.

Consequences:

- Every failing workflow on an open pull request gets a comment, including
  ones whose action already comments itself (the CSharpier linter does).
- The comment is not updated or removed when the workflow passes again:
  completed runs that didn't fail are still only marked as processed.
