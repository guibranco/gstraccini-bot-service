<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * Builds the pull request comment about a failed workflow run: why it failed
 * when it was because of a dependency, otherwise which jobs failed and the
 * lines of their logs that show it. There is one comment per workflow, found
 * again by its marker, so a later failure of the same workflow updates it,
 * whichever kind it is.
 */
class DependencyFailureCommentBuilder
{
    /** Start of the marker; the workflow id and " -->" follow. */
    public const MARKER_PREFIX = "<!-- gstraccini-bot:dependency-failure:";

    /** The largest notification message kept with its log excerpts (the notifications table keeps a TEXT). */
    private const NOTIFICATION_MAX_BYTES = 60000;

    /** The longest fallback comment, under GitHub's 65,536-character limit with room to spare. */
    private const FAILURE_BODY_MAX_LENGTH = 60000;

    /** Most characters kept back from the excerpts for the links to the jobs whose log wasn't read. */
    private const LISTED_JOBS_MAX_LENGTH = 20000;

    /** Longest job, step or workflow name kept whole in the fallback comment. */
    private const NAME_MAX_LENGTH = 200;

    /** What a job gets instead of an excerpt that doesn't fit. */
    private const EXCERPT_TOO_LONG = "The log excerpt is too long to show here: see the job.\n\n";


    /**
     * The marker of a workflow's comment.
     *
     * @param int $workflowId The workflow.
     *
     * @return string
     */
    public function marker(int $workflowId): string
    {
        return self::MARKER_PREFIX.$workflowId." -->";

    }//end marker()


    /**
     * The comment.
     *
     * @param int                            $workflowId   The workflow.
     * @param string                         $workflowName The workflow's name, e.g. "Build and Test on Pull Request".
     * @param string                         $runUrl       The run's page on GitHub.
     * @param string                         $headSha      The commit the run checked.
     * @param WorkflowJobDependencyFailure[] $findings     The jobs that failed because of a dependency.
     *
     * @return string
     */
    public function build(int $workflowId, string $workflowName, string $runUrl, string $headSha, array $findings): string
    {
        $shortSha = substr($headSha, 0, 7);
        $workflow = $this->inline($workflowName);

        $body  = $this->marker($workflowId)."\n";
        $body .= "### 📦 Dependency problem\n\n";
        $body .= "The [{$workflow}]({$runUrl}) workflow failed on {$shortSha} because of a dependency:\n\n";

        foreach ($findings as $finding) {
            $body .= $this->describe($finding);
        }

        $body .= "<sub>Detected from the job logs of {$shortSha}. {$this->advice($findings)}</sub>\n";

        return $body;

    }//end build()


    /**
     * The comment about a run that failed for a reason not recognised as a dependency problem, at most
     * FAILURE_BODY_MAX_LENGTH characters (GitHub refuses a comment over 65,536). Every part but the
     * excerpts and the list of links has a bounded size (names are cut at NAME_MAX_LENGTH), so the
     * budget is shared out in order: each job whose log was read gets its heading, the jobs whose
     * log wasn't read get up to LISTED_JOBS_MAX_LENGTH for their links, and the excerpts get what is
     * left, one by one. Links that don't fit are counted and pointed to the run's page, which lists
     * every job.
     *
     * @param int                  $workflowId   The workflow.
     * @param string               $workflowName The workflow's name.
     * @param string               $runUrl       The run's page on GitHub.
     * @param string               $headSha      The commit the run checked.
     * @param WorkflowJobFailure[] $failedJobs   The failed jobs.
     *
     * @return string
     */
    public function buildFailure(
        int $workflowId,
        string $workflowName,
        string $runUrl,
        string $headSha,
        array $failedJobs
    ): string {
        $shortSha = substr($headSha, 0, 7);
        $workflow = $this->name($workflowName);

        $footer  = "<sub>Taken from the job logs of {$shortSha}; no dependency problem was recognised in them. ";
        $footer .= "This comment is updated when the workflow fails again.</sub>\n";

        $body  = $this->marker($workflowId)."\n";
        $body .= "### ❌ Workflow failed\n\n";
        $body .= "The [{$workflow}]({$runUrl}) workflow failed on {$shortSha}:\n\n";

        $read    = [];
        $notRead = [];
        foreach ($failedJobs as $job) {
            if ($job->log === WorkflowJobFailure::LOG_NOT_READ) {
                $notRead[] = $job;
                continue;
            }

            $read[] = $job;
        }

        // What every read job takes at least (heading and a one-line note), and the room for the links.
        $reserved = 0;
        foreach ($read as $job) {
            $reserved += mb_strlen($this->failedJobHeading($job).self::EXCERPT_TOO_LONG);
        }

        $allLinks  = $this->listNotReadJobs($notRead, $runUrl, PHP_INT_MAX);
        $reserved += min(self::LISTED_JOBS_MAX_LENGTH, mb_strlen($allLinks));

        foreach ($read as $job) {
            $reserved -= mb_strlen($this->failedJobHeading($job).self::EXCERPT_TOO_LONG);
            $budget    = (self::FAILURE_BODY_MAX_LENGTH - mb_strlen($body) - mb_strlen($footer) - $reserved);
            $body     .= $this->describeFailedJob($job, $budget);
        }

        $budget = (self::FAILURE_BODY_MAX_LENGTH - mb_strlen($body) - mb_strlen($footer));
        $body  .= $this->listNotReadJobs($notRead, $runUrl, $budget);

        return $body.$footer;

    }//end buildFailure()


    /**
     * The heading of a failed job: its name, linked, and the step that failed.
     *
     * @param WorkflowJobFailure $job The job.
     *
     * @return string
     */
    private function failedJobHeading(WorkflowJobFailure $job): string
    {
        $text = "#### {$this->jobLink($job->jobName, $job->jobUrl, true)}";
        if ($job->stepName !== null) {
            $text .= " › {$this->name($job->stepName)}";
        }

        return $text."\n\n";

    }//end failedJobHeading()


    /**
     * One failed job of the fallback comment: its heading, and its log excerpt when it fits the budget.
     *
     * @param WorkflowJobFailure $job    The job.
     * @param int                $budget The characters left for this job in the comment.
     *
     * @return string
     */
    private function describeFailedJob(WorkflowJobFailure $job, int $budget): string
    {
        $text = $this->failedJobHeading($job);
        if ($job->log === WorkflowJobFailure::LOG_MISSING) {
            return $text."The job's log can't be read any more.\n\n";
        }

        if (empty($job->excerpt) === true) {
            return $text."The failed step printed nothing.\n\n";
        }

        $excerpt  = implode("\n", $job->excerpt);
        $fence    = $this->fence($excerpt);
        $details  = "<details><summary>Log excerpt</summary>\n\n";
        $details .= "{$fence}text\n{$excerpt}\n{$fence}\n\n";
        $details .= "</details>\n\n";
        if (mb_strlen($text.$details) > $budget) {
            return $text.self::EXCERPT_TOO_LONG;
        }

        return $text.$details;

    }//end describeFailedJob()


    /**
     * The failed jobs whose log wasn't read, as one line of links, as many as fit the budget; the
     * others are counted and pointed to the run's page.
     *
     * @param WorkflowJobFailure[] $jobs   The jobs.
     * @param string               $runUrl The run's page on GitHub.
     * @param int                  $budget The characters the line may take.
     *
     * @return string Empty when there is no such job.
     */
    private function listNotReadJobs(array $jobs, string $runUrl, int $budget): string
    {
        if (empty($jobs) === true) {
            return "";
        }

        $intro = sprintf("%d more job(s) failed, whose logs weren't read: ", count($jobs));
        // The longest ending: the count of the jobs left out and the link to the run.
        $rest  = sprintf(", and %d more on the [run's page](%s).\n\n", count($jobs), $runUrl);
        $links = [];
        $used  = (mb_strlen($intro) + mb_strlen($rest));
        foreach ($jobs as $job) {
            $link = $this->jobLink($job->jobName, $job->jobUrl, false);
            if ($used + mb_strlen($link) + 2 > $budget) {
                break;
            }

            $links[] = $link;
            $used   += (mb_strlen($link) + 2);
        }

        $left = (count($jobs) - count($links));
        if ($left === 0) {
            return $intro.implode(", ", $links).".\n\n";
        }

        if (empty($links) === true) {
            return $intro.sprintf("see the [run's page](%s).\n\n", $runUrl);
        }

        return $intro.implode(", ", $links).sprintf(", and %d more on the [run's page](%s).\n\n", $left, $runUrl);

    }//end listNotReadJobs()


    /**
     * A job's name, linked to its page when there is one.
     *
     * @param string $name The job's name.
     * @param string $url  The job's page, or "".
     * @param bool   $bold Whether the name is in bold.
     *
     * @return string
     */
    private function jobLink(string $name, string $url, bool $bold): string
    {
        $text = $this->name($name);
        if ($bold === true) {
            $text = "**{$text}**";
        }

        if ($url === "") {
            return $text;
        }

        return "[{$text}]({$url})";

    }//end jobLink()


    /**
     * A job, step or workflow name for the fallback comment: cut at NAME_MAX_LENGTH, then made safe
     * inside its Markdown.
     *
     * @param string $value The name.
     *
     * @return string
     */
    private function name(string $value): string
    {
        $value = preg_replace('/\s+/', ' ', trim($value));
        if (mb_strlen($value) > self::NAME_MAX_LENGTH) {
            $value = mb_substr($value, 0, self::NAME_MAX_LENGTH)."…";
        }

        return $this->inline($value);

    }//end name()


    /**
     * The title of the website/portal notification; one per workflow, like the comment.
     *
     * @param string $workflowName The workflow's name.
     *
     * @return string
     */
    public function notificationTitle(string $workflowName): string
    {
        $workflow = preg_replace('/\s+/', ' ', trim($workflowName));

        return mb_substr("📦 Dependency problem in {$workflow}", 0, 255);

    }//end notificationTitle()


    /**
     * The message of the website/portal notification: the comment's content in plain Markdown
     * (no HTML, no marker, no heading — the title carries it), with the commit linked, and each
     * log excerpt in a ```log fence the website shows as a collapsible "Log excerpt".
     *
     * @param string                         $workflowName The workflow's name.
     * @param string                         $runUrl       The run's page on GitHub.
     * @param string                         $commitUrl    The commit's page on GitHub.
     * @param string                         $headSha      The commit the run checked.
     * @param WorkflowJobDependencyFailure[] $findings     The jobs that failed because of a dependency.
     *
     * @return string
     */
    public function notificationMessage(string $workflowName, string $runUrl, string $commitUrl, string $headSha, array $findings): string
    {
        $message = $this->notificationText($workflowName, $runUrl, $commitUrl, $headSha, $findings, true);

        // The notifications table keeps a TEXT (64 KB): without the excerpts, the message still says what failed,
        // and in the unlikely case it is still too long (many findings with long summaries), it is cut.
        if (strlen($message) > self::NOTIFICATION_MAX_BYTES) {
            $message = $this->notificationText($workflowName, $runUrl, $commitUrl, $headSha, $findings, false);
        }

        if (strlen($message) > self::NOTIFICATION_MAX_BYTES) {
            $message = mb_strcut($message, 0, self::NOTIFICATION_MAX_BYTES - 4)."\n…";
        }

        return $message;

    }//end notificationMessage()


    /**
     * The notification message, with or without the log excerpts.
     *
     * @param string                         $workflowName The workflow's name.
     * @param string                         $runUrl       The run's page on GitHub.
     * @param string                         $commitUrl    The commit's page on GitHub.
     * @param string                         $headSha      The commit the run checked.
     * @param WorkflowJobDependencyFailure[] $findings     The jobs that failed because of a dependency.
     * @param bool                           $withExcerpts Whether to include the log excerpts.
     *
     * @return string
     */
    private function notificationText(
        string $workflowName,
        string $runUrl,
        string $commitUrl,
        string $headSha,
        array $findings,
        bool $withExcerpts
    ): string {
        $shortSha = substr($headSha, 0, 7);
        $commit   = "[{$shortSha}]({$commitUrl})";

        $text = "The [{$this->inline($workflowName)}]({$runUrl}) workflow failed on {$commit} because of a dependency:\n\n";

        foreach ($findings as $finding) {
            $failure = $finding->failure;
            $where   = $this->inline($finding->jobName);
            if ($finding->jobUrl !== "") {
                $where = "[{$where}]({$finding->jobUrl})";
            }

            if ($finding->stepName !== null) {
                $where .= " › {$this->inline($finding->stepName)}";
            }

            $text .= "{$where}\n";
            $text .= "{$failure->ecosystem} `{$failure->code}` while {$this->kind($failure)}:\n";
            $text .= "{$failure->summary}\n\n";

            if ($withExcerpts === true) {
                $excerpt = implode("\n", $failure->excerpt);
                $fence   = $this->fence($excerpt);
                $text   .= "{$fence}log\n{$excerpt}\n{$fence}\n\n";
            } elseif ($finding->jobUrl !== "") {
                $text .= "The log excerpt is too long to keep here: [see the job]({$finding->jobUrl}).\n\n";
            }
        }

        $text .= "Detected from the job logs of {$commit}. {$this->advice($findings)}";

        return $text;

    }//end notificationText()


    /**
     * What was being done when the dependency failed.
     *
     * @param DependencyFailure $failure The failure.
     *
     * @return string
     */
    private function kind(DependencyFailure $failure): string
    {
        if ($failure->kind === DependencyFailure::KIND_BUILD) {
            return "loading a package";
        }

        if ($failure->kind === DependencyFailure::KIND_FRAMEWORK) {
            return "checking the target framework";
        }

        return "installing packages";

    }//end kind()


    /**
     * What to do about the findings: retarget the projects when they're all about the target
     * framework, otherwise sort out the packages.
     *
     * @param WorkflowJobDependencyFailure[] $findings The findings.
     *
     * @return string
     */
    private function advice(array $findings): string
    {
        $frameworkOnly = (empty($findings) === false);
        foreach ($findings as $finding) {
            if ($finding->failure->kind !== DependencyFailure::KIND_FRAMEWORK) {
                $frameworkOnly = false;
                break;
            }
        }

        if ($frameworkOnly === true) {
            return "The workflow can't pass until the projects target a framework the build supports.";
        }

        return "A dependency bot update can't pass until this is resolved: "
            ."update the packages that hold it back, or ignore this version.";

    }//end advice()


    /**
     * One failed job: where it failed, why, and the lines of the log that show it.
     *
     * @param WorkflowJobDependencyFailure $finding The job.
     *
     * @return string
     */
    private function describe(WorkflowJobDependencyFailure $finding): string
    {
        $failure = $finding->failure;
        $where   = "**{$this->inline($finding->jobName)}**";
        if ($finding->jobUrl !== "") {
            $where = "[{$where}]({$finding->jobUrl})";
        }

        if ($finding->stepName !== null) {
            $where .= " › {$this->inline($finding->stepName)}";
        }

        $kind = $this->kind($failure);

        $excerpt = implode("\n", $failure->excerpt);
        $fence   = $this->fence($excerpt);

        $text  = "#### {$where}\n\n";
        $text .= "{$failure->ecosystem} `{$failure->code}` while {$kind}:\n\n";
        $text .= "> {$failure->summary}\n\n";
        $text .= "<details><summary>Log excerpt</summary>\n\n";
        $text .= "{$fence}text\n{$excerpt}\n{$fence}\n\n";
        $text .= "</details>\n\n";

        return $text;

    }//end describe()


    /**
     * A name from GitHub, safe inside the comment's Markdown: on one line, without the
     * characters that would open a link, an emphasis or HTML.
     *
     * @param string $value The name.
     *
     * @return string
     */
    private function inline(string $value): string
    {
        $value = preg_replace('/\s+/', ' ', trim($value));

        return str_replace(["\\", "[", "]", "*", "_", "`", "<", ">"], ["\\\\", "\\[", "\\]", "\\*", "\\_", "\\`", "&lt;", "&gt;"], $value);

    }//end inline()


    /**
     * A code fence longer than any run of backticks in the excerpt, so the log can't close it.
     *
     * @param string $excerpt The excerpt.
     *
     * @return string
     */
    private function fence(string $excerpt): string
    {
        $longest = 0;
        if (preg_match_all('/`+/', $excerpt, $matches) > 0) {
            $longest = max(array_map('strlen', $matches[0]));
        }

        return str_repeat("`", max(3, ($longest + 1)));

    }//end fence()


}//end class
