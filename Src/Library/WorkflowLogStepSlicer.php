<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * Cuts a GitHub Actions job log down to the lines one step wrote.
 *
 * A job log doesn't name its steps, but every line starts with a timestamp
 * and the jobs API gives each step's start and end, to the second. Keeping
 * only the lines stamped within the failed step means an error printed by an
 * earlier step that recovered (`npm ci || npm install`) is not blamed for a
 * failure that happened later.
 */
class WorkflowLogStepSlicer
{
    /** Length of an ISO 8601 timestamp to the second: `2026-12-02T16:26:19`. */
    private const SECOND_LENGTH = 19;


    /**
     * The lines of the log written while the step ran.
     *
     * @param string $log  The job log.
     * @param object $step The step, as the jobs API returns it (`started_at`, `completed_at`).
     *
     * @return string The step's lines; the whole log when the step has no times or no line falls within them.
     */
    public function slice(string $log, object $step): string
    {
        $start = $this->toSecond(($step->started_at ?? null));
        $end   = $this->toSecond(($step->completed_at ?? null));
        if ($start === null || $end === null) {
            return $log;
        }

        $kept   = [];
        $inside = false;
        foreach (preg_split('/\r\n|\r|\n/', $log) as $line) {
            $second = $this->toSecond($line);
            if ($second !== null) {
                $inside = ($second >= $start && $second <= $end);
            }

            if ($inside === true) {
                $kept[] = $line;
            }
        }

        if (empty($kept) === true) {
            return $log;
        }

        return implode("\n", $kept);

    }//end slice()


    /**
     * The timestamp a value starts with, cut to the second, or null when it doesn't start with one.
     *
     * @param string|null $value A timestamp or a log line.
     *
     * @return string|null
     */
    private function toSecond(?string $value): ?string
    {
        if ($value === null || preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d/', $value) !== 1) {
            return null;
        }

        return substr($value, 0, self::SECOND_LENGTH);

    }//end toSecond()


}//end class
