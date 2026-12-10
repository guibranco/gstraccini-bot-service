<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * A failed job of a workflow run, whatever made it fail: where it failed and
 * the lines of its log that show why.
 */
class WorkflowJobFailure
{
    /**
     * Creates the failure.
     *
     * @param string      $jobName  The job's name, e.g. "linter-check".
     * @param string      $jobUrl   The job's page on GitHub.
     * @param string|null $stepName The step that failed; null when GitHub doesn't say (a timeout, a lost runner).
     * @param string[]    $excerpt  The log lines that show why; empty when the log can't be read any more.
     */
    public function __construct(
        public readonly string $jobName,
        public readonly string $jobUrl,
        public readonly ?string $stepName,
        public readonly array $excerpt
    ) {

    }//end __construct()


}//end class
