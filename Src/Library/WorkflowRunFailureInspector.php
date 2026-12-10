<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * Goes through the failed jobs of a workflow run and reads their logs, to
 * find the ones that failed because of a dependency, and to keep the lines
 * that show why each one failed, for when none did.
 *
 * GitHub serves a job's log from `actions/jobs/{id}/logs` as a redirect to a
 * plain-text download, which the request client follows.
 */
class WorkflowRunFailureInspector
{
    /** Most failed jobs whose log is downloaded for one run: a matrix can fail dozens of times the same way. */
    private const MAX_JOBS = 5;

    /** Job conclusions that count as failed: a job that ran past its timeout failed too. */
    private const FAILED_CONCLUSIONS = [
        "failure",
        "timed_out",
    ];

    /** Jobs asked for per page, the most GitHub returns. */
    private const JOBS_PER_PAGE = 100;

    /** Pages of jobs looked through for failed ones (1,000 jobs). */
    private const MAX_JOB_PAGES = 10;

    /** Answers for a job log that no longer exists. */
    private const MISSING_LOG_STATUSES = [
        404,
        410,
    ];

    /**
     * Reads the logs.
     *
     * @var DependencyFailureDetector
     */
    private DependencyFailureDetector $detector;

    /**
     * Keeps the lines of the failed step.
     *
     * @var WorkflowLogStepSlicer
     */
    private WorkflowLogStepSlicer $slicer;

    /**
     * Picks the lines that show why a job failed.
     *
     * @var WorkflowLogExcerpt
     */
    private WorkflowLogExcerpt $excerpt;


    /**
     * Sets up the inspector.
     *
     * @param DependencyFailureDetector|null $detector Reads the logs.
     * @param WorkflowLogStepSlicer|null     $slicer   Keeps the lines of the failed step.
     * @param WorkflowLogExcerpt|null        $excerpt  Picks the lines that show why a job failed.
     */
    public function __construct(
        ?DependencyFailureDetector $detector = null,
        ?WorkflowLogStepSlicer $slicer = null,
        ?WorkflowLogExcerpt $excerpt = null
    ) {
        $this->detector = ($detector ?? new DependencyFailureDetector());
        $this->slicer   = ($slicer ?? new WorkflowLogStepSlicer());
        $this->excerpt  = ($excerpt ?? new WorkflowLogExcerpt());

    }//end __construct()


    /**
     * Reads the logs of the failed jobs of a run attempt.
     *
     * @param string $token      The installation token.
     * @param string $repoPrefix The repository's API path, `repos/{owner}/{repo}`.
     * @param int    $runId      The workflow run.
     * @param int    $attempt    The run attempt.
     *
     * @return WorkflowRunInspection The jobs that failed because of a dependency, and every failed job.
     *
     * @throws \GuiBranco\Pancake\RequestException When the jobs can't be listed.
     */
    public function inspect(string $token, string $repoPrefix, int $runId, int $attempt): WorkflowRunInspection
    {
        $dependencyFailures = [];
        $failedJobs         = [];
        foreach ($this->failedJobs($token, $repoPrefix, $runId, $attempt) as $index => $job) {
            $step     = $this->failedStep($job);
            $stepName = null;
            if ($step !== null) {
                $stepName = (string) $step->name;
            }

            $jobName = (string) ($job->name ?? "job {$job->id}");
            $jobUrl  = (string) ($job->html_url ?? "");
            if ($index >= self::MAX_JOBS) {
                $notRead      = WorkflowJobFailure::LOG_NOT_READ;
                $failedJobs[] = new WorkflowJobFailure($jobName, $jobUrl, $stepName, [], $notRead);
                continue;
            }

            $log = $this->stepLog($token, $repoPrefix, $job, $step);
            if ($log === null) {
                $missing      = WorkflowJobFailure::LOG_MISSING;
                $failedJobs[] = new WorkflowJobFailure($jobName, $jobUrl, $stepName, [], $missing);
                continue;
            }

            $failedJobs[] = new WorkflowJobFailure($jobName, $jobUrl, $stepName, $this->excerpt->extract($log));

            $failure = $this->detector->detect($log);
            if ($failure !== null) {
                $dependencyFailures[] = new WorkflowJobDependencyFailure($jobName, $jobUrl, $stepName, $failure);
            }
        }

        return new WorkflowRunInspection($dependencyFailures, $failedJobs);

    }//end inspect()


    /**
     * The log of a failed job, cut down to its failed step when GitHub says which one it is.
     *
     * @param string      $token      The installation token.
     * @param string      $repoPrefix The repository's API path.
     * @param object      $job        The job, as the jobs listing returns it.
     * @param object|null $step       Its failed step.
     *
     * @return string|null Null when the log is gone (expired, deleted).
     */
    private function stepLog(string $token, string $repoPrefix, object $job, ?object $step): ?string
    {
        // A log that's gone (expired, deleted) is expected: it just can't be read. Any other error is not.
        $response = doRequestGitHubExpecting($token, "{$repoPrefix}/actions/jobs/{$job->id}/logs", "GET", self::MISSING_LOG_STATUSES);
        if (in_array($response->getStatusCode(), self::MISSING_LOG_STATUSES, true) === true) {
            return null;
        }

        $response->ensureSuccessStatus();

        $log = (string) $response->getBody();
        if ($step !== null) {
            $log = $this->slicer->slice($log, $step);
        }

        return $log;

    }//end stepLog()


    /**
     * The failed (or timed out) jobs of a run attempt, following the pagination: a large matrix can
     * list a failed job past the first page. Only the first MAX_JOBS have their log read.
     *
     * @param string $token      The installation token.
     * @param string $repoPrefix The repository's API path.
     * @param int    $runId      The workflow run.
     * @param int    $attempt    The run attempt.
     *
     * @return array The failed jobs, in GitHub's order, from at most MAX_JOB_PAGES pages.
     *
     * @throws \GuiBranco\Pancake\RequestException When a page of jobs can't be listed.
     */
    private function failedJobs(string $token, string $repoPrefix, int $runId, int $attempt): array
    {
        $failed = [];
        for ($page = 1; $page <= self::MAX_JOB_PAGES; $page++) {
            $path     = sprintf("%s/actions/runs/%d/attempts/%d/jobs", $repoPrefix, $runId, $attempt);
            $url      = sprintf("%s?per_page=%d&page=%d", $path, self::JOBS_PER_PAGE, $page);
            $response = doRequestGitHub($token, $url, null, "GET");
            $response->ensureSuccessStatus();
            $jobs = (json_decode($response->getBody())->jobs ?? []);

            foreach ($jobs as $job) {
                if (in_array(($job->conclusion ?? null), self::FAILED_CONCLUSIONS, true) === true) {
                    $failed[] = $job;
                }
            }

            if (count($jobs) < self::JOBS_PER_PAGE) {
                break;
            }
        }

        return $failed;

    }//end failedJobs()


    /**
     * The first step that failed.
     *
     * @param object $job The job.
     *
     * @return object|null
     */
    private function failedStep(object $job): ?object
    {
        foreach (($job->steps ?? []) as $step) {
            if (($step->conclusion ?? null) === "failure") {
                return $step;
            }
        }

        return null;

    }//end failedStep()


}//end class
