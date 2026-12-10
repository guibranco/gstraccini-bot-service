<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\DependencyFailure;
use GuiBranco\GStracciniBot\Library\DependencyFailureCommentBuilder;
use GuiBranco\GStracciniBot\Library\WorkflowJobDependencyFailure;
use GuiBranco\GStracciniBot\Library\WorkflowJobFailure;
use PHPUnit\Framework\TestCase;

/**
 * How DependencyFailureCommentBuilder writes the website/portal notification.
 */
class DependencyFailureCommentBuilderTest extends TestCase
{
    private const SHA = "5f61c36a7e05bc108adcba107aac983016597671";

    private const RUN_URL = "https://github.com/guibranco/projects-monitor-ui/actions/runs/48351763957";

    private const JOB_URL = "https://github.com/guibranco/projects-monitor-ui/actions/runs/48351763957/job/148473959799";

    private const COMMIT_URL = "https://github.com/guibranco/projects-monitor-ui/commit/".self::SHA;


    /**
     * A finding of the validate job.
     *
     * @param string[] $excerpt The log excerpt.
     *
     * @return WorkflowJobDependencyFailure
     */
    private function finding(array $excerpt = ["code ERESOLVE", "ERESOLVE could not resolve"]): WorkflowJobDependencyFailure
    {
        $failure = new DependencyFailure(
            "npm",
            "ERESOLVE",
            DependencyFailure::KIND_INSTALL,
            "`eslint@10.16.0` is installed, but `eslint-plugin-react@7.37.5` requires `eslint@^9.7` (peer dependency).",
            $excerpt
        );

        return new WorkflowJobDependencyFailure("validate / Validate", self::JOB_URL, "Install dependencies", $failure);

    }//end finding()


    /**
     * The title names the workflow, so each workflow keeps its own notification.
     *
     * @return void
     */
    public function testTheTitleNamesTheWorkflow(): void
    {
        $title = (new DependencyFailureCommentBuilder())->notificationTitle("  Build and Test\non Pull Request ");

        $this->assertSame("📦 Dependency problem in Build and Test on Pull Request", $title);

    }//end testTheTitleNamesTheWorkflow()


    /**
     * The message is the comment in plain Markdown: linked run, commit and job, the conflict and the log excerpt.
     *
     * @return void
     */
    public function testTheMessageExplainsTheProblem(): void
    {
        $message = (new DependencyFailureCommentBuilder())->notificationMessage(
            "Build and Test on Pull Request",
            self::RUN_URL,
            self::COMMIT_URL,
            self::SHA,
            [$this->finding()]
        );

        $expected  = "The [Build and Test on Pull Request](".self::RUN_URL.") workflow failed on [5f61c36](".self::COMMIT_URL.") because of a dependency:\n\n";
        $expected .= "[validate / Validate](".self::JOB_URL.") › Install dependencies\n";
        $expected .= "npm `ERESOLVE` while installing packages:\n";
        $expected .= "`eslint@10.16.0` is installed, but `eslint-plugin-react@7.37.5` requires `eslint@^9.7` (peer dependency).\n\n";
        $expected .= "```log\ncode ERESOLVE\nERESOLVE could not resolve\n```\n\n";
        $expected .= "Detected from the job logs of [5f61c36](".self::COMMIT_URL."). A dependency bot update can't pass until this is resolved: ";
        $expected .= "update the packages that hold it back, or ignore this version.";

        $this->assertSame($expected, $message);

    }//end testTheMessageExplainsTheProblem()


    /**
     * A log excerpt too long for the notifications table is left out, with a link to the job instead.
     *
     * @return void
     */
    public function testAnExcerptTooLongIsLeftOut(): void
    {
        $excerpt = array_fill(0, 2000, str_repeat("x", 40));
        $message = (new DependencyFailureCommentBuilder())->notificationMessage(
            "Build",
            self::RUN_URL,
            self::COMMIT_URL,
            self::SHA,
            [$this->finding($excerpt)]
        );

        $this->assertLessThan(65535, strlen($message));
        $this->assertStringNotContainsString("```", $message);
        $this->assertStringContainsString("[see the job](".self::JOB_URL.")", $message);

    }//end testAnExcerptTooLongIsLeftOut()


    /**
     * A message still too long without its excerpts (many findings with long summaries) is cut to fit.
     *
     * @return void
     */
    public function testAMessageTooLongIsCut(): void
    {
        $failure  = new DependencyFailure("npm", "ERESOLVE", DependencyFailure::KIND_INSTALL, str_repeat("é", 20000), ["x"]);
        $findings = array_fill(0, 3, new WorkflowJobDependencyFailure("job", self::JOB_URL, null, $failure));

        $message = (new DependencyFailureCommentBuilder())->notificationMessage("Build", self::RUN_URL, self::COMMIT_URL, self::SHA, $findings);

        $this->assertLessThanOrEqual(60000, strlen($message));
        $this->assertTrue(mb_check_encoding($message, "UTF-8"), "Cut on a character boundary.");
        $this->assertStringEndsWith("…", $message);

    }//end testAMessageTooLongIsCut()


    /**
     * Failed jobs: the first five read with an excerpt of 40 lines of 500 characters, then the
     * jobs whose log wasn't read.
     *
     * @param int $notRead How many jobs weren't read.
     * @param int $nameLength The length of each job's name.
     *
     * @return WorkflowJobFailure[]
     */
    private function failedJobs(int $notRead, int $nameLength = 10): array
    {
        $jobs    = [];
        $excerpt = array_fill(0, 40, str_repeat("y", 500));
        for ($i = 1; $i <= (5 + $notRead); $i++) {
            $name   = str_pad("job {$i} ", $nameLength, "n");
            $url    = self::RUN_URL."/job/{$i}";
            $log    = WorkflowJobFailure::LOG_READ;
            $lines  = $excerpt;
            if ($i > 5) {
                $log   = WorkflowJobFailure::LOG_NOT_READ;
                $lines = [];
            }

            $jobs[] = new WorkflowJobFailure($name, $url, str_repeat("s", $nameLength), $lines, $log);
        }

        return $jobs;

    }//end failedJobs()


    /**
     * Every job whose log wasn't read is linked when they fit, past the old limit of 20.
     *
     * @return void
     */
    public function testLinksEveryJobThatFits(): void
    {
        $builder = new DependencyFailureCommentBuilder();
        $comment = $builder->buildFailure(1, "CI", self::RUN_URL, self::SHA, $this->failedJobs(26));

        $this->assertStringContainsString("26 more job(s) failed, whose logs weren't read: [job 6 nnnn]", $comment);
        $this->assertStringContainsString("[job 31 nnn](".self::RUN_URL."/job/31).", $comment);
        $this->assertStringNotContainsString("run's page", $comment);

    }//end testLinksEveryJobThatFits()


    /**
     * The whole comment stays within the limit, however long the names and however many jobs:
     * the links that don't fit are counted and pointed to the run's page.
     *
     * @return void
     */
    public function testTheWholeCommentStaysWithinTheLimit(): void
    {
        $comment = (new DependencyFailureCommentBuilder())->buildFailure(
            1,
            str_repeat("w", 5000),
            self::RUN_URL,
            self::SHA,
            $this->failedJobs(995, 5000)
        );

        $this->assertLessThanOrEqual(60000, mb_strlen($comment));
        $pointer = "/, and \\d+ more on the \\[run's page\\]\\(".preg_quote(self::RUN_URL, "/")."\\)\\.\\n/";
        $this->assertMatchesRegularExpression($pointer, $comment);
        $this->assertSame(5, substr_count($comment, "#### "));
        $this->assertStringNotContainsString(str_repeat("n", 201), $comment);

    }//end testTheWholeCommentStaysWithinTheLimit()


}//end class
