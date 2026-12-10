<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * A failed job of a workflow run, whatever made it fail: where it failed and
 * the lines of its log that show why.
 */
class WorkflowJobFailure
{
    /** The log was read; the excerpt is what it shows (empty when the step printed nothing). */
    public const LOG_READ = "read";

    /** The log can't be read any more (expired, deleted). */
    public const LOG_MISSING = "missing";

    /** The log wasn't downloaded: only the first failed jobs of a run are read. */
    public const LOG_NOT_READ = "not_read";


    /**
     * Creates the failure.
     *
     * @param string      $jobName  The job's name, e.g. "linter-check".
     * @param string      $jobUrl   The job's page on GitHub.
     * @param string|null $stepName The step that failed; null when GitHub doesn't say (a timeout, a lost runner).
     * @param string[]    $excerpt  The log lines that show why; empty unless the log was read.
     * @param string      $log      One of the LOG_* constants.
     */
    public function __construct(
        public readonly string $jobName,
        public readonly string $jobUrl,
        public readonly ?string $stepName,
        public readonly array $excerpt,
        public readonly string $log = self::LOG_READ
    ) {

    }//end __construct()


}//end class
