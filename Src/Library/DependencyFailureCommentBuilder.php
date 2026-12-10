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

    /** Characters kept back from the excerpts for the list of the jobs whose log wasn't read. */
    private const LISTED_JOBS_RESERVE = 6000;

    /** Most jobs named in that list. */
    private const MAX_LISTED_JOBS = 20;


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
     * The comment about a run that failed for a reason not recognised as a dependency problem. Every
     * failed job is named and linked; the jobs whose log was read get its excerpt while the comment
     * stays within FAILURE_BODY_MAX_LENGTH (GitHub refuses a comment over 65,536 characters), the
     * others are listed after them, at most MAX_LISTED_JOBS.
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
        $workflow = $this->inline($workflowName);

        $footer  = "<sub>Taken from the job logs of {$shortSha}; no dependency problem was recognised in them. ";
        $footer .= "This comment is updated when the workflow fails again.</sub>\n";

        $body  = $this->marker($workflowId)."\n";
        $body .= "### ❌ Workflow failed\n\n";
        $body .= "The [{$workflow}]({$runUrl}) workflow failed on {$shortSha}:\n\n";

        $notRead = [];
        foreach ($failedJobs as $job) {
            if ($job->log === WorkflowJobFailure::LOG_NOT_READ) {
                $notRead[] = $job;
                continue;
            }

            $used   = (mb_strlen($body) + mb_strlen($footer) + self::LISTED_JOBS_RESERVE);
            $body  .= $this->describeFailedJob($job, (self::FAILURE_BODY_MAX_LENGTH - $used));
        }

        $body .= $this->listNotReadJobs($notRead);

        return $body.$footer;

    }//end buildFailure()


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
        $text = "#### {$this->jobLink($job->jobName, $job->jobUrl, true)}";
        if ($job->stepName !== null) {
            $text .= " › {$this->inline($job->stepName)}";
        }

        $text .= "\n\n";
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
            return $text."The log excerpt is too long to show here: see the job.\n\n";
        }

        return $text.$details;

    }//end describeFailedJob()


    /**
     * The failed jobs whose log wasn't read, as one line of links, at most MAX_LISTED_JOBS.
     *
     * @param WorkflowJobFailure[] $jobs The jobs.
     *
     * @return string
     */
    private function listNotReadJobs(array $jobs): string
    {
        if (empty($jobs) === true) {
            return "";
        }

        $links = [];
        foreach (array_slice($jobs, 0, self::MAX_LISTED_JOBS) as $job) {
            $links[] = $this->jobLink($job->jobName, $job->jobUrl, false);
        }

        $text = sprintf("%d more job(s) failed, whose logs weren't read: %s", count($jobs), implode(", ", $links));
        if (count($jobs) > self::MAX_LISTED_JOBS) {
            $text .= sprintf(" and %d more", (count($jobs) - self::MAX_LISTED_JOBS));
        }

        return $text.".\n\n";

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
        $text = $this->inline($name);
        if ($bold === true) {
            $text = "**{$text}**";
        }

        if ($url === "") {
            return $text;
        }

        return "[{$text}]({$url})";

    }//end jobLink()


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
