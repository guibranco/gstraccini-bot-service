<?php

namespace GuiBranco\GStracciniBot\Handlers;

use GuiBranco\GStracciniBot\Library\BotCommentUpserter;
use GuiBranco\GStracciniBot\Library\DependencyFailureReporter;
use GuiBranco\GStracciniBot\Library\LogContext;
use GuiBranco\GStracciniBot\Library\WorkflowRunApprovalTracker;

/**
 * Handles the workflow runs the webhooks receiver stores in
 * `github_workflow_runs`, shared by the HTTP entry point
 * (Src/workflowRuns.php) and the queue worker (Src/Workers/workflowRuns.php).
 *
 * A run that completed with a failure has its job logs read, and its open
 * pull requests get a comment. When the logs show a dependency problem (an
 * npm peer conflict, a lockfile out of sync, a NuGet downgrade, an
 * out-of-support .NET target framework, …) the comment explains it, with a
 * "📦 Dependency problem" notification for the website/portal; otherwise it
 * lists the failed jobs and the lines of their logs that show why.
 *
 * A run that waits on someone before it can run (a fork's run awaiting
 * "Approve and run", or a deployment awaiting "Review deployments") gets a
 * "Workflow run awaiting approval" pending action and notification for the
 * website/portal, withdrawn once the run completes.
 * Every other run is only marked as processed.
 */
class WorkflowRunsHandler implements IHandler
{
    /**
     * Comments on the pull requests.
     *
     * @var DependencyFailureReporter
     */
    private DependencyFailureReporter $reporter;

    /**
     * Keeps the pending actions of the runs awaiting approval.
     *
     * @var WorkflowRunApprovalTracker
     */
    private WorkflowRunApprovalTracker $approvals;


    /**
     * Sets up the handler.
     *
     * @param DependencyFailureReporter|null $reporter Comments on the pull requests; by default as the
     *                                                 configured bot, whose own comment is the one kept.
     * @param WorkflowRunApprovalTracker|null $approvals Keeps the pending actions of the runs awaiting approval.
     */
    public function __construct(?DependencyFailureReporter $reporter = null, ?WorkflowRunApprovalTracker $approvals = null)
    {
        if ($reporter === null) {
            $botLogin = loadConfig()->botName."[bot]";
            $reporter = new DependencyFailureReporter(null, null, new BotCommentUpserter($botLogin));
        }

        $this->reporter  = $reporter;
        $this->approvals = ($approvals ?? new WorkflowRunApprovalTracker());

    }//end __construct()


    /**
     * Handles a row of `github_workflow_runs`.
     *
     * @param object $workflowRun The row.
     *
     * @return void
     */
    public function handleItem($workflowRun)
    {
        global $logStream;

        $repo    = "{$workflowRun->RepositoryOwner}/{$workflowRun->RepositoryName}";
        $context = new LogContext(repo: $repo, run: $workflowRun->Id, workflow: $workflowRun->Name, conclusion: ($workflowRun->Conclusion ?? "none"));

        $waiting = WorkflowRunApprovalTracker::waitingReason($workflowRun->Status ?? null, $workflowRun->Conclusion ?? null);
        if ($waiting !== null && empty($workflowRun->InstallationId) === false) {
            $token   = generateInstallationAccessToken((string) $workflowRun->InstallationId);
            $outcome = $this->approvals->track(
                $token,
                $workflowRun->RepositoryOwner,
                $workflowRun->RepositoryName,
                (int) $workflowRun->Id,
                (int) $workflowRun->InstallationId
            );
            $values            = $context->toArray();
            $values["outcome"] = $outcome;
            $logStream?->info('Workflow run {run} of {repo} ({workflow}) is waiting: {outcome}', $values, "workflow_runs");
            return;
        }

        if ($workflowRun->Action === "completed") {
            // Approved runs complete and rejected ones are cancelled: either way the run no longer waits.
            $this->approvals->resolve($workflowRun->RepositoryOwner, $workflowRun->RepositoryName, (int) $workflowRun->Id);
        }

        if ($workflowRun->Action !== "completed" || ($workflowRun->Conclusion ?? null) !== "failure" || empty($workflowRun->InstallationId) === true) {
            $logStream?->debug('Workflow run {run} of {repo} ({workflow}) is not a failure to inspect ({conclusion})', $context->toArray(), "workflow_runs");
            return;
        }

        $token             = generateInstallationAccessToken((string) $workflowRun->InstallationId);
        $repoPrefix        = "repos/{$repo}";
        $pullRequestNumber = null;
        if (empty($workflowRun->PullRequestNumber) === false) {
            $pullRequestNumber = (int) $workflowRun->PullRequestNumber;
        }

        $result = $this->reporter->report($token, $repoPrefix, (int) $workflowRun->Id, $pullRequestNumber, (int) $workflowRun->InstallationId);

        $outcomes = [];
        foreach ($result["pullRequests"] as $number => $outcome) {
            $outcomes[] = "#{$number}: {$outcome}";
        }

        $values             = $context->toArray();
        $values["findings"] = $result["findings"];
        $values["kind"]     = ($result["kind"] ?? "none");
        $values["outcome"]  = ($result["reason"] ?? implode(", ", $outcomes));
        $values["notified"] = count($result["notified"]);
        $message = 'Workflow run {run} of {repo} ({workflow}) failed ({kind}): {outcome}';
        $logStream?->info($message, $values, "workflow_runs");

    }//end handleItem()


}//end class
