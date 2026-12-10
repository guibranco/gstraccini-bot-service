<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * Cleans a GitHub Actions job log and picks the lines worth showing for a
 * failure that isn't a recognised dependency problem: the errors the job
 * printed and the lines that led to the first one, or the end of the log
 * when it printed none.
 */
class WorkflowLogExcerpt
{
    /** Most lines kept in an excerpt. */
    private const LIMIT = 40;

    /** Lines kept before the first error. */
    private const LINES_BEFORE_ERROR = 15;

    /** Lines kept from the end of a log that printed no error. */
    private const TAIL_LINES = 20;

    /** GitHub Actions' error marker. */
    private const ERROR_PREFIX = "##[error]";


    /**
     * Splits a log in lines without the timestamps GitHub Actions adds nor the ANSI colours.
     *
     * @param string $log The job log.
     *
     * @return string[]
     */
    public function lines(string $log): array
    {
        $log   = preg_replace('/^\xEF\xBB\xBF/', '', $log);
        $lines = preg_split('/\r\n|\r|\n/', $log);
        $clean = [];
        foreach ($lines as $line) {
            $line    = preg_replace('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?Z ?/', '', $line);
            $line    = preg_replace('/\x1B\[[0-9;]*[A-Za-z]/', '', $line);
            $clean[] = rtrim($line);
        }

        return $clean;

    }//end lines()


    /**
     * The lines that show why the job failed: from a few lines before the first error to the last
     * one, or the end of the log when it printed none.
     *
     * @param string $log The job log, or the failed step's part of it.
     *
     * @return string[] Without GitHub Actions' own markers nor its step headers; `##[error]` lines read `Error: …`.
     */
    public function extract(string $log): array
    {
        $lines = $this->readable($this->lines($log));

        $first = null;
        $last  = null;
        foreach ($lines as $index => $line) {
            if (str_starts_with($line, self::ERROR_PREFIX) === true) {
                $first ??= $index;
                $last    = $index;
            }
        }

        if ($first === null) {
            return array_slice($this->trimBlankLines($lines), -self::TAIL_LINES);
        }

        $start = max(0, ($first - self::LINES_BEFORE_ERROR));
        $kept  = [];
        foreach (array_slice($lines, $start, ($last - $start + 1)) as $line) {
            if (str_starts_with($line, self::ERROR_PREFIX) === true) {
                $line = "Error: ".substr($line, strlen(self::ERROR_PREFIX));
            }

            $kept[] = $line;
        }

        return $this->limit($this->trimBlankLines($kept));

    }//end extract()


    /**
     * The lines the job printed: without the header the runner writes before each step (its
     * `##[group]Run …` block: the script, `shell:`, `env:`) nor GitHub Actions' other markers,
     * except the errors.
     *
     * @param string[] $lines The lines.
     *
     * @return string[]
     */
    private function readable(array $lines): array
    {
        $kept     = [];
        $inHeader = false;
        foreach ($lines as $line) {
            if (str_starts_with($line, "##[group]Run ") === true) {
                $inHeader = true;
                continue;
            }

            if ($inHeader === true) {
                $inHeader = (str_starts_with($line, "##[endgroup]") === false);
                continue;
            }

            $isError  = str_starts_with($line, self::ERROR_PREFIX);
            $isMarker = (str_starts_with($line, "##[") === true && $isError === false);
            if ($isMarker === true || str_starts_with($line, "Post job cleanup") === true) {
                continue;
            }

            $kept[] = $line;
        }

        return $kept;

    }//end readable()


    /**
     * Drops the blank lines at both ends.
     *
     * @param string[] $lines The lines.
     *
     * @return string[]
     */
    private function trimBlankLines(array $lines): array
    {
        while (empty($lines) === false && trim(reset($lines)) === "") {
            array_shift($lines);
        }

        while (empty($lines) === false && trim(end($lines)) === "") {
            array_pop($lines);
        }

        return array_values($lines);

    }//end trimBlankLines()


    /**
     * Keeps at most LIMIT lines, saying how many were left out.
     *
     * @param string[] $lines The lines.
     *
     * @return string[]
     */
    private function limit(array $lines): array
    {
        if (count($lines) <= self::LIMIT) {
            return $lines;
        }

        $kept   = array_slice($lines, 0, self::LIMIT);
        $kept[] = sprintf("… %d more line(s)", (count($lines) - self::LIMIT));

        return $kept;

    }//end limit()


}//end class
