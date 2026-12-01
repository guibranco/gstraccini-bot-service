<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * Builds the pull request comment of the review effort: the bucket, the main
 * signals and notes, and a link to the check run with the full estimate.
 *
 * The bot keeps one such comment per pull request, found by its marker and
 * edited in place when the estimate changes.
 */
class ReviewEffortCommentBuilder
{
    /** The marker that identifies the review effort comment. */
    public const MARKER = "<!-- gstraccini-bot:review-effort -->";

    /** The heaviest files named in the comment. */
    public const MAX_FILES = 3;

    /**
     * Formats the paths, as in the check run.
     *
     * @var ReviewEffortReportBuilder
     */
    private ReviewEffortReportBuilder $reportBuilder;


    /**
     * Creates the builder.
     */
    public function __construct()
    {
        $this->reportBuilder = new ReviewEffortReportBuilder();

    }//end __construct()


    /**
     * The comment for an estimate from the diff.
     *
     * @param array<string, mixed> $estimate The result of ReviewEffortEstimator::estimateDiff().
     * @param string               $checkUrl The web page of the review effort check run.
     * @param string               $headSha  The head commit the estimate is for.
     *
     * @return string Markdown.
     */
    public function build(array $estimate, string $checkUrl, string $headSha): string
    {
        $comment  = $this->header($estimate);
        $comment .= $this->signalsLine($estimate);
        $comment .= $this->notes($estimate);
        $comment .= $this->heaviestFiles($estimate["files"]);
        $comment .= $this->footer($checkUrl, $headSha);

        return $comment;

    }//end build()


    /**
     * The comment for a rough estimate from the pull request totals.
     *
     * @param array<string, mixed> $estimate The result of ReviewEffortEstimator::estimateTotals().
     * @param string               $checkUrl The web page of the review effort check run.
     * @param string               $headSha  The head commit the estimate is for.
     *
     * @return string Markdown.
     */
    public function buildRough(array $estimate, string $checkUrl, string $headSha): string
    {
        $comment  = $this->header($estimate);
        $comment .= "Score **{$estimate["score"]}**, a rough estimate from the number of changed files and lines: the diff could not be read.\n";
        $comment .= $this->footer($checkUrl, $headSha);

        return $comment;

    }//end buildRough()


    /**
     * The marker and the title with the bucket.
     *
     * @param array<string, mixed> $estimate The estimate.
     *
     * @return string
     */
    private function header(array $estimate): string
    {
        $marker = self::MARKER;

        return "{$marker}\n### Review effort: {$estimate["bucket"]}\n\n";

    }//end header()


    /**
     * The score and the main signals, on one line.
     *
     * @param array<string, mixed> $estimate The estimate.
     *
     * @return string
     */
    private function signalsLine(array $estimate): string
    {
        $parts   = [];
        $parts[] = "Score **{$estimate["score"]}**";
        $parts[] = sprintf("%d file(s)", count($estimate["files"]));
        $parts[] = sprintf("%d hunk(s)", $estimate["hunks"]);
        $parts[] = sprintf("%d module(s)", count($estimate["modules"]));
        if (empty($estimate["languages"]) === false) {
            $parts[] = sprintf("%d language(s) (%s)", count($estimate["languages"]), implode(", ", $estimate["languages"]));
        }

        return sprintf("%s\n", implode(" · ", $parts));

    }//end signalsLine()


    /**
     * The notes on sensitive paths and missing tests, as a list.
     *
     * @param array<string, mixed> $estimate The estimate.
     *
     * @return string Empty when there is nothing to note.
     */
    private function notes(array $estimate): string
    {
        $notes = [];
        if (empty($estimate["riskyFiles"]) === false) {
            $notes[] = "- 🔐 Sensitive paths changed: {$this->reportBuilder->listPaths($estimate["riskyFiles"])}.";
        }

        if ($estimate["missingTests"] === true) {
            $notes[] = "- 🧪 Source code changed without any test changes.";
        }

        if (empty($notes) === true) {
            return "";
        }

        return sprintf("\n%s\n", implode("\n", $notes));

    }//end notes()


    /**
     * The heaviest files, with their scores.
     *
     * @param array<int, array<string, mixed>> $files The files, heaviest first.
     *
     * @return string Empty when no file was counted.
     */
    private function heaviestFiles(array $files): string
    {
        if (empty($files) === true) {
            return "";
        }

        $listed = [];
        foreach (array_slice($files, 0, self::MAX_FILES) as $file) {
            $listed[] = "{$this->reportBuilder->codeSpan($file["path"])} ({$file["score"]})";
        }

        return sprintf("\nHeaviest files: %s\n", implode(", ", $listed));

    }//end heaviestFiles()


    /**
     * The link to the check run and the commit the estimate is for.
     *
     * @param string $checkUrl The web page of the review effort check run.
     * @param string $headSha  The head commit the estimate is for.
     *
     * @return string
     */
    private function footer(string $checkUrl, string $headSha): string
    {
        $commit = substr($headSha, 0, 7);

        return "\n[See the full estimate]({$checkUrl}) · <sub>Estimated for {$commit}. A heuristic from the diff, not a measure.</sub>\n";

    }//end footer()


}//end class
