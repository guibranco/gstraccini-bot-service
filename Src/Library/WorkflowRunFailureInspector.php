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

    /**
     * Reads the logs.
     *
     * @var DependencyFailureDetector
     */
    private DependencyFailureDetector $detector;


    /**
     * Sets up the inspector.
     *
     * @param DependencyFailureDetector|null $detector Reads the logs.
     */
    public function __construct(?DependencyFailureDetector $detector = null)
    {
        $this->detector = ($detector ?? new DependencyFailureDetector());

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
        $response = doRequestGitHub($token, "{$repoPrefix}/actions/runs/{$runId}/attempts/{$attempt}/jobs?per_page=100", null, "GET");
        $response->ensureSuccessStatus();
        $jobs = (json_decode($response->getBody())->jobs ?? []);

        $failedJobs = array_values(array_filter($jobs, static fn ($job) => ($job->conclusion ?? null) === "failure"));

        $findings = [];
        foreach (array_slice($failedJobs, 0, self::MAX_JOBS) as $job) {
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
        // A log that's gone (expired, deleted) or not ready yet is expected: it just can't be read.
        $response = doRequestGitHubExpecting($token, "{$repoPrefix}/actions/jobs/{$job->id}/logs", "GET", [404, 410]);
        if ($response->getStatusCode() !== 200) {
            return null;
        }

        $failure = $this->detector->detect((string) $response->getBody());
        if ($failure === null) {
            return null;
        }

        return new WorkflowJobDependencyFailure(
            (string) ($job->name ?? "job {$job->id}"),
            (string) ($job->html_url ?? ""),
            $this->failedStep($job),
            $failure
        );

    }//end inspectJob()


    /**
     * The name of the first step that failed.
     *
     * @param object $job The job.
     *
     * @return string|null
     */
    private function failedStep(object $job): ?string
    {
        foreach (($job->steps ?? []) as $step) {
            if (($step->conclusion ?? null) === "failure") {
                return (string) $step->name;
            }
        }

        return null;

    }//end failedStep()


}//end class
