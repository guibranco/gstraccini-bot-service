<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * Goes through the failed jobs of a workflow run and reads their logs, to
 * find the ones that failed because of a dependency.
 *
 * GitHub serves a job's log from `actions/jobs/{id}/logs` as a redirect to a
 * plain-text download, which the request client follows.
 */
class WorkflowRunFailureInspector
{
    /** Most failed jobs whose log is downloaded for one run: a matrix can fail dozens of times the same way. */
    private const MAX_JOBS = 5;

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
     * Sets up the inspector.
     *
     * @param DependencyFailureDetector|null $detector Reads the logs.
     * @param WorkflowLogStepSlicer|null     $slicer   Keeps the lines of the failed step.
     */
    public function __construct(?DependencyFailureDetector $detector = null, ?WorkflowLogStepSlicer $slicer = null)
    {
        $this->detector = ($detector ?? new DependencyFailureDetector());
        $this->slicer   = ($slicer ?? new WorkflowLogStepSlicer());

    }//end __construct()


    /**
     * Finds the failed jobs of a run attempt that failed because of a dependency.
     *
     * @param string $token      The installation token.
     * @param string $repoPrefix The repository's API path, `repos/{owner}/{repo}`.
     * @param int    $runId      The workflow run.
     * @param int    $attempt    The run attempt.
     *
     * @return WorkflowJobDependencyFailure[] One per job whose log shows a dependency problem.
     *
     * @throws \GuiBranco\Pancake\RequestException When the jobs can't be listed.
     */
    public function inspect(string $token, string $repoPrefix, int $runId, int $attempt): array
    {
        $findings = [];
        foreach ($this->failedJobs($token, $repoPrefix, $runId, $attempt) as $job) {
            $finding = $this->inspectJob($token, $repoPrefix, $job);
            if ($finding !== null) {
                $findings[] = $finding;
            }
        }

        return $findings;

    }//end inspect()


    /**
     * Reads the log of a failed job.
     *
     * @param string $token      The installation token.
     * @param string $repoPrefix The repository's API path.
     * @param object $job        The job, as the jobs listing returns it.
     *
     * @return WorkflowJobDependencyFailure|null Null when the log can't be read or shows no dependency problem.
     */
    private function inspectJob(string $token, string $repoPrefix, object $job): ?WorkflowJobDependencyFailure
    {
        // A log that's gone (expired, deleted) is expected: it just can't be read. Any other error is not.
        $response = doRequestGitHubExpecting($token, "{$repoPrefix}/actions/jobs/{$job->id}/logs", "GET", self::MISSING_LOG_STATUSES);
        if (in_array($response->getStatusCode(), self::MISSING_LOG_STATUSES, true) === true) {
            return null;
        }

        $response->ensureSuccessStatus();

        $step = $this->failedStep($job);
        $log  = (string) $response->getBody();
        if ($step !== null) {
            $log = $this->slicer->slice($log, $step);
        }

        $failure = $this->detector->detect($log);
        if ($failure === null) {
            return null;
        }

        $stepName = null;
        if ($step !== null) {
            $stepName = (string) $step->name;
        }

        return new WorkflowJobDependencyFailure(
            (string) ($job->name ?? "job {$job->id}"),
            (string) ($job->html_url ?? ""),
            $stepName,
            $failure
        );

    }//end inspectJob()


    /**
     * The failed jobs of a run attempt, following the pagination until MAX_JOBS are found:
     * a large matrix can list a failed job past the first page.
     *
     * @param string $token      The installation token.
     * @param string $repoPrefix The repository's API path.
     * @param int    $runId      The workflow run.
     * @param int    $attempt    The run attempt.
     *
     * @return array The failed jobs, at most MAX_JOBS.
     *
     * @throws \GuiBranco\Pancake\RequestException When a page of jobs can't be listed.
     */
    private function failedJobs(string $token, string $repoPrefix, int $runId, int $attempt): array
    {
        $failed = [];
        for ($page = 1; $page <= self::MAX_JOB_PAGES; $page++) {
            $url      = sprintf("%s/actions/runs/%d/attempts/%d/jobs?per_page=%d&page=%d", $repoPrefix, $runId, $attempt, self::JOBS_PER_PAGE, $page);
            $response = doRequestGitHub($token, $url, null, "GET");
            $response->ensureSuccessStatus();
            $jobs = (json_decode($response->getBody())->jobs ?? []);

            foreach ($jobs as $job) {
                if (($job->conclusion ?? null) === "failure") {
                    $failed[] = $job;
                }
            }

            if (count($failed) >= self::MAX_JOBS || count($jobs) < self::JOBS_PER_PAGE) {
                break;
            }
        }

        return array_slice($failed, 0, self::MAX_JOBS);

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
