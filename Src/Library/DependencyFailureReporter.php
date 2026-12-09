<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * Comments on the open pull requests of a failed workflow run when its job
 * logs show it failed because of a dependency (see DependencyFailureDetector),
 * and logs a "📦 Dependency problem" notification for each of them, which the
 * website/portal shows.
 *
 * A run on a commit that is no longer the pull request's head is still
 * reported when the workflow hasn't run on the new head: a merge of the base
 * branch the bot pushed, for one, may not have triggered it, and the failure
 * is then still the pull request's latest result.
 */
class DependencyFailureReporter
{
    /**
     * Finds the failed jobs and reads their logs.
     *
     * @var WorkflowRunFailureInspector
     */
    private WorkflowRunFailureInspector $inspector;

    /**
     * Builds the comment.
     *
     * @var DependencyFailureCommentBuilder
     */
    private DependencyFailureCommentBuilder $builder;

    /**
     * Posts or updates the comment.
     *
     * @var BotCommentUpserter
     */
    private BotCommentUpserter $upserter;

    /**
     * Logs the website/portal notification.
     *
     * @var DependencyProblemNotifier
     */
    private DependencyProblemNotifier $notifier;


    /**
     * Sets up the reporter.
     *
     * @param WorkflowRunFailureInspector|null     $inspector Finds the failed jobs and reads their logs.
     * @param DependencyFailureCommentBuilder|null $builder   Builds the comment.
     * @param BotCommentUpserter|null              $upserter  Posts or updates the comment.
     * @param DependencyProblemNotifier|null       $notifier  Logs the website/portal notification.
     */
    public function __construct(
        ?WorkflowRunFailureInspector $inspector = null,
        ?DependencyFailureCommentBuilder $builder = null,
        ?BotCommentUpserter $upserter = null,
        ?DependencyProblemNotifier $notifier = null
    ) {
        $this->inspector = ($inspector ?? new WorkflowRunFailureInspector());
        $this->builder   = ($builder ?? new DependencyFailureCommentBuilder());
        $this->upserter  = ($upserter ?? new BotCommentUpserter());
        $this->notifier  = ($notifier ?? new DependencyProblemNotifier());

    }//end __construct()


    /**
     * Reports a failed workflow run on its open pull requests.
     *
     * @param string   $token             The installation token.
     * @param string   $repoPrefix        The repository's API path, `repos/{owner}/{repo}`.
     * @param int      $runId             The workflow run.
     * @param int|null $pullRequestNumber The pull request the webhook named, if any.
     * @param int|null $installationId    The GitHub App installation; without it, no notification is logged.
     *
     * @return array{findings: int, pullRequests: array<int, string>, notified: int[], reason: ?string} How many
     *               jobs failed because of a dependency, what was done on each pull request (a BotCommentUpserter
     *               outcome, or why it was skipped), the pull requests a notification was logged for and, when
     *               nothing was looked at, why.
     *
     * @throws \GuiBranco\Pancake\RequestException When GitHub can't be read.
     * @throws GitHubRequestException When GitHub refuses the comment.
     */
    public function report(string $token, string $repoPrefix, int $runId, ?int $pullRequestNumber, ?int $installationId = null): array
    {
        $result = [
            "findings"     => 0,
            "pullRequests" => [],
            "notified"     => [],
            "reason"       => null,
        ];

        $response = doRequestGitHubExpecting($token, "{$repoPrefix}/actions/runs/{$runId}", "GET", [404]);
        if ($response->getStatusCode() === 404) {
            $result["reason"] = "the run no longer exists";
            return $result;
        }

        $response->ensureSuccessStatus();
        $run = json_decode($response->getBody());
        if (($run->conclusion ?? null) !== "failure") {
            $result["reason"] = "the run's latest attempt didn't fail";
            return $result;
        }

        $numbers = $this->pullRequestNumbers($token, $repoPrefix, $run, $pullRequestNumber);
        if (empty($numbers) === true) {
            $result["reason"] = "the run belongs to no open pull request";
            return $result;
        }

        $findings = $this->inspector->inspect($token, $repoPrefix, $runId, (int) $run->run_attempt);
        $result["findings"] = count($findings);
        if (empty($findings) === true) {
            $result["reason"] = "no job failed because of a dependency";
            return $result;
        }

        $workflowId = (int) $run->workflow_id;
        $body       = $this->builder->build($workflowId, (string) $run->name, (string) $run->html_url, (string) $run->head_sha, $findings);
        $marker     = $this->builder->marker($workflowId);

        [$owner, $repo] = explode("/", substr($repoPrefix, strlen("repos/")), 2);
        $commitUrl      = "https://github.com/{$owner}/{$repo}/commit/{$run->head_sha}";
        $title          = $this->builder->notificationTitle((string) $run->name);
        $message        = $this->builder->notificationMessage((string) $run->name, (string) $run->html_url, $commitUrl, (string) $run->head_sha, $findings);

        foreach ($numbers as $number) {
            $pullRequest = $this->pullRequest($token, $repoPrefix, $number);
            $skip        = $this->skipReason($token, $repoPrefix, $pullRequest, $run);
            if ($skip !== null) {
                $result["pullRequests"][$number] = $skip;
                continue;
            }

            $commentsUrl = "{$repoPrefix}/issues/{$number}/comments";
            $result["pullRequests"][$number] = $this->upserter->upsert($token, $commentsUrl, $repoPrefix, $marker, $body);

            if ($installationId !== null && $this->notifier->notify($owner, $repo, $installationId, $pullRequest, $title, $message) === true) {
                $result["notified"][] = $number;
            }
        }

        return $result;

    }//end report()


    /**
     * The pull requests of the run: the ones GitHub lists on it (only those of this repository), the one
     * the webhook named, and, when there is neither (a pull request from a fork), the open pull requests
     * associated with the run's commit, even if their head moved on since.
     *
     * @param string   $token             The installation token.
     * @param string   $repoPrefix        The repository's API path.
     * @param object   $run               The workflow run.
     * @param int|null $pullRequestNumber The pull request the webhook named.
     *
     * @return int[]
     */
    private function pullRequestNumbers(string $token, string $repoPrefix, object $run, ?int $pullRequestNumber): array
    {
        $numbers = [];
        foreach (($run->pull_requests ?? []) as $pullRequest) {
            if (($pullRequest->base->repo->id ?? null) === ($run->repository->id ?? null)) {
                $numbers[] = (int) $pullRequest->number;
            }
        }

        if ($pullRequestNumber !== null) {
            $numbers[] = $pullRequestNumber;
        }

        if (empty($numbers) === true) {
            $response = doRequestGitHub($token, "{$repoPrefix}/commits/{$run->head_sha}/pulls", null, "GET");
            $response->ensureSuccessStatus();
            foreach ((json_decode($response->getBody()) ?? []) as $pullRequest) {
                // Its head may have moved on since: skipReason() decides whether the run still counts.
                if (($pullRequest->state ?? null) === "open") {
                    $numbers[] = (int) $pullRequest->number;
                }
            }
        }

        return array_values(array_unique($numbers));

    }//end pullRequestNumbers()


    /**
     * A pull request, as GitHub returns it.
     *
     * @param string $token      The installation token.
     * @param string $repoPrefix The repository's API path.
     * @param int    $number     The pull request.
     *
     * @return object
     */
    private function pullRequest(string $token, string $repoPrefix, int $number): object
    {
        $response = doRequestGitHub($token, "{$repoPrefix}/pulls/{$number}", null, "GET");
        $response->ensureSuccessStatus();

        return json_decode($response->getBody());

    }//end pullRequest()


    /**
     * Why a pull request is not commented on, if it isn't: it's closed, or its head moved
     * to a commit the workflow ran on, whose own run then is the one that counts.
     *
     * @param string $token       The installation token.
     * @param string $repoPrefix  The repository's API path.
     * @param object $pullRequest The pull request.
     * @param object $run         The workflow run.
     *
     * @return string|null Null when the pull request is to be commented on.
     */
    private function skipReason(string $token, string $repoPrefix, object $pullRequest, object $run): ?string
    {
        if (($pullRequest->state ?? null) !== "open") {
            return "skipped: closed";
        }

        $headSha = ($pullRequest->head->sha ?? null);
        if ($headSha === $run->head_sha) {
            return null;
        }

        $url      = "{$repoPrefix}/actions/workflows/{$run->workflow_id}/runs?head_sha={$headSha}&per_page=1";
        $response = doRequestGitHub($token, $url, null, "GET");
        $response->ensureSuccessStatus();
        if ((json_decode($response->getBody())->total_count ?? 0) > 0) {
            return "skipped: the workflow ran on the new head";
        }

        return null;

    }//end skipReason()


}//end class
