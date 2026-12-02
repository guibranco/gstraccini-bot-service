<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * A failed job of a workflow run whose log shows a dependency problem.
 */
class WorkflowJobDependencyFailure
{


    /**
     * Creates the finding.
     *
     * @param string            $jobName  The job's name, e.g. "Build and Test".
     * @param string            $jobUrl   The job's page on GitHub.
     * @param string|null       $stepName The step that failed, e.g. "Install dependencies"; null when GitHub doesn't say.
     * @param DependencyFailure $failure  What the log shows.
     */
    public function __construct(
        public readonly string $jobName,
        public readonly string $jobUrl,
        public readonly ?string $stepName,
        public readonly DependencyFailure $failure
    ) {

    }//end __construct()


}//end class
