<?php

namespace GuiBranco\GStracciniBot\Library;

use Throwable;

/**
 * Keeps a "⏸ Workflow run awaiting approval" pending action (and its notification) for
 * the workflow runs that wait on someone before they can run:
 *
 * - a run from a fork, e.g. a first-time contributor's pull request, waiting for a
 *   maintainer to "Approve and run" it (GitHub reports it as `action_required`);
 * - a run with a job deploying to a protected environment, waiting for "Review
 *   deployments" (GitHub reports it as `waiting`).
 *
 * The item is withdrawn once the run stops waiting: approved runs complete, rejected
 * ones are cancelled, and a closed pull request takes its items with it.
 */
class WorkflowRunApprovalTracker
{
    use LogsToStream;

    private const LOG_CHANNEL = 'workflow_runs';

    /**
     * Where the notifications and pending actions are kept.
     *
     * @var NotificationStore
     */
    private NotificationStore $store;


    /**
     * Sets up the tracker.
     *
     * @param NotificationStore|null $store Where the items are kept (default: the database).
     */
    public function __construct(?NotificationStore $store = null)
    {
        $this->store = ($store ?? new NotificationStore());

    }//end __construct()


    /**
     * Why a run waits, from its status and conclusion, or null when it doesn't.
     *
     * @param string|null $status     The run's status.
     * @param string|null $conclusion The run's conclusion.
     *
     * @return string|null One of the WorkflowRunApprovalNotification::REASON_* constants.
     */
    public function waitingReason(?string $status, ?string $conclusion): ?string
    {
        if ($status === "waiting") {
            return WorkflowRunApprovalNotification::REASON_DEPLOYMENT_REVIEW;
        }

        if ($status === "action_required" || $conclusion === "action_required") {
            return WorkflowRunApprovalNotification::REASON_APPROVAL;
        }

        return null;

    }//end waitingReason()


    /**
     * Logs (or refreshes) the pending action of a run the webhook reported as waiting, after checking
     * with GitHub that it still does; one that no longer waits has its item withdrawn instead.
     *
     * @param string $token          The installation token.
     * @param string $owner          Repository owner.
     * @param string $repo           Repository name.
     * @param int    $runId          The workflow run.
     * @param int    $installationId The GitHub App installation.
     *
     * @return string What was done, for the log.
     *
     * @throws \GuiBranco\Pancake\RequestException When GitHub can't be read.
     */
    public function track(string $token, string $owner, string $repo, int $runId, int $installationId): string
    {
        $repoPrefix = "repos/{$owner}/{$repo}";
        $response   = doRequestGitHubExpecting($token, "{$repoPrefix}/actions/runs/{$runId}", "GET", [404]);
        if ($response->getStatusCode() === 404) {
            $this->resolve($owner, $repo, $runId);
            return "the run no longer exists";
        }

        $response->ensureSuccessStatus();
        $run    = json_decode($response->getBody());
        $reason = $this->waitingReason($run->status ?? null, $run->conclusion ?? null);
        if ($reason === null) {
            $this->resolve($owner, $repo, $runId);
            return "the run no longer waits";
        }

        $pullRequest  = $this->pullRequest($token, $repoPrefix, $run);
        $notification = new WorkflowRunApprovalNotification(
            $owner,
            $repo,
            $installationId,
            $this->runUrl($owner, $repo, $runId),
            $this->title($run, $reason),
            $this->message($run, $reason, $pullRequest),
            $pullRequest !== null ? (int) $pullRequest->id : null,
            $pullRequest !== null ? (int) $pullRequest->number : null,
            $pullRequest !== null ? (string) $pullRequest->node_id : null
        );

        try {
            $this->store->upsertUnreadPendingAction($notification);
        } catch (Throwable $e) {
            $context = (new LogContext(repo: "{$owner}/{$repo}", run: $runId))->withError($e);
            $this->logToStream('warning', 'Could not log the approval pending action of run {run} of {repo}: {error}', $context->toArray());

            return "could not log the pending action";
        }

        $target = $pullRequest !== null ? "#{$pullRequest->number}" : "no pull request";

        return "awaits {$reason} ({$target})";

    }//end track()


    /**
     * Withdraws the pending action of a run that no longer waits. A database failure is logged, not
     * thrown: the run's other handling carries on.
     *
     * @param string $owner Repository owner.
     * @param string $repo  Repository name.
     * @param int    $runId The workflow run.
     *
     * @return bool Whether the store was updated (there may have been nothing to withdraw).
     */
    public function resolve(string $owner, string $repo, int $runId): bool
    {
        try {
            $this->store->deleteUnreadPendingAction($this->runUrl($owner, $repo, $runId), WorkflowRunApprovalNotification::TYPE);

            return true;
        } catch (Throwable $e) {
            $context = (new LogContext(repo: "{$owner}/{$repo}", run: $runId))->withError($e);
            $this->logToStream('warning', 'Could not withdraw the approval pending action of run {run} of {repo}: {error}', $context->toArray());

            return false;
        }

    }//end resolve()


    /**
     * The link of a run, which identifies its item: the same whether it comes from the API or is built
     * from the stored row.
     *
     * @param string $owner Repository owner.
     * @param string $repo  Repository name.
     * @param int    $runId The run.
     *
     * @return string
     */
    private function runUrl(string $owner, string $repo, int $runId): string
    {
        return "https://github.com/{$owner}/{$repo}/actions/runs/{$runId}";

    }//end runUrl()


    /**
     * The open pull request the run belongs to, if any. GitHub leaves `pull_requests` empty for a run
     * from a fork, the usual case of a run awaiting approval, so the head commit's pull requests and
     * then the fork's branch are looked up.
     *
     * @param string $token      The installation token.
     * @param string $repoPrefix The repository's API path.
     * @param object $run        The workflow run.
     *
     * @return object|null The pull request as GitHub lists it (id, number, node_id, title, html_url).
     */
    private function pullRequest(string $token, string $repoPrefix, object $run): ?object
    {
        $numbers = [];
        foreach (($run->pull_requests ?? []) as $pullRequest) {
            if (($pullRequest->base->repo->id ?? null) === ($run->repository->id ?? null)) {
                $numbers[] = (int) $pullRequest->number;
            }
        }

        if (empty($numbers) === false) {
            return $this->fetchPullRequest($token, $repoPrefix, $numbers[0]);
        }

        if (empty($run->head_sha) === false) {
            $open = $this->openPullRequests($token, "{$repoPrefix}/commits/{$run->head_sha}/pulls");
            if (empty($open) === false) {
                return $open[0];
            }
        }

        $headOwner = ($run->head_repository->owner->login ?? null);
        if (empty($headOwner) === false && empty($run->head_branch) === false) {
            $head = rawurlencode("{$headOwner}:{$run->head_branch}");
            $open = $this->openPullRequests($token, "{$repoPrefix}/pulls?state=open&head={$head}");
            if (empty($open) === false) {
                return $open[0];
            }
        }

        return null;

    }//end pullRequest()


    /**
     * A pull request, as GitHub returns it.
     *
     * @param string $token      The installation token.
     * @param string $repoPrefix The repository's API path.
     * @param int    $number     The pull request.
     *
     * @return object|null Null when it can't be read.
     */
    private function fetchPullRequest(string $token, string $repoPrefix, int $number): ?object
    {
        $response = doRequestGitHub($token, "{$repoPrefix}/pulls/{$number}", null, "GET");
        if ($response->getStatusCode() !== 200) {
            return null;
        }

        return json_decode($response->getBody());

    }//end fetchPullRequest()


    /**
     * The open pull requests a listing returns.
     *
     * @param string $token The installation token.
     * @param string $url   The listing.
     *
     * @return object[]
     */
    private function openPullRequests(string $token, string $url): array
    {
        $response = doRequestGitHub($token, $url, null, "GET");
        if ($response->getStatusCode() !== 200) {
            return [];
        }

        $open = [];
        foreach ((json_decode($response->getBody()) ?? []) as $pullRequest) {
            if (($pullRequest->state ?? null) === "open") {
                $open[] = $pullRequest;
            }
        }

        return $open;

    }//end openPullRequests()


    /**
     * The item's title.
     *
     * @param object $run    The workflow run.
     * @param string $reason Why it waits.
     *
     * @return string
     */
    private function title(object $run, string $reason): string
    {
        $name = trim((string) ($run->name ?? "Workflow"));
        $runNumber = (int) ($run->run_number ?? 0);
        $what = $reason === WorkflowRunApprovalNotification::REASON_DEPLOYMENT_REVIEW
            ? "awaits a deployment review"
            : "awaits approval";

        return $runNumber > 0 ? "{$name} #{$runNumber} {$what}" : "{$name} {$what}";

    }//end title()


    /**
     * The item's message, in Markdown.
     *
     * @param object      $run         The workflow run.
     * @param string      $reason      Why it waits.
     * @param object|null $pullRequest The pull request it belongs to.
     *
     * @return string
     */
    private function message(object $run, string $reason, ?object $pullRequest): string
    {
        $name   = trim((string) ($run->name ?? "Workflow"));
        $actor  = (string) ($run->triggering_actor->login ?? ($run->actor->login ?? ""));
        $branch = (string) ($run->head_branch ?? "");

        $about = "The **{$name}** workflow run";
        if ($pullRequest !== null) {
            $about .= " of pull request #{$pullRequest->number}";
            if (empty($pullRequest->title) === false) {
                $about .= " ({$pullRequest->title})";
            }
        } elseif ($branch !== "") {
            $about .= " on `{$branch}`";
        }

        if ($actor !== "") {
            $about .= ", triggered by @{$actor},";
        }

        if ($reason === WorkflowRunApprovalNotification::REASON_DEPLOYMENT_REVIEW) {
            return "{$about} is waiting for a review of its deployment to a protected environment. "
                ."Open the run and choose **Review deployments** to approve or reject it.";
        }

        return "{$about} needs a maintainer's approval before it can run, as it comes from a fork "
            ."(e.g. a first-time contributor). Check the changes, then open the run and choose **Approve and run**.";

    }//end message()


}//end class
