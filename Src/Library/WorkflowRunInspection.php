<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * What the logs of a failed workflow run show: the jobs that failed because
 * of a dependency, and every failed job, for when none did.
 */
class WorkflowRunInspection
{
    /**
     * Creates the inspection.
     *
     * @param WorkflowJobDependencyFailure[] $dependencyFailures The jobs whose log shows a dependency problem.
     * @param WorkflowJobFailure[]           $failedJobs         Every failed job looked at, with its log excerpt.
     */
    public function __construct(
        public readonly array $dependencyFailures,
        public readonly array $failedJobs
    ) {

    }//end __construct()


}//end class
