<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\BotCommentUpserter;
use GuiBranco\GStracciniBot\Library\DependencyFailureCommentBuilder;
use GuiBranco\GStracciniBot\Library\DependencyFailureReporter;
use PHPUnit\Framework\TestCase;

/**
 * How DependencyFailureReporter comments on the pull requests of a failed workflow run.
 */
class DependencyFailureReporterTest extends TestCase
{
    private const REPO = "repos/owner/repo";

    private const RUN_ID = 46924386247;

    private const WORKFLOW_ID = 99;

    private const HEAD_SHA = "aead4f6bcdaf4ac96e2967b64c85c5cc939e9db5";

    private const MERGE_SHA = "49607db6086334d64be30417c3933a32c0d16961";

    private const JOB_ID = 143614861809;

    /**
     * The fake GitHub API.
     *
     * @var FakeGitHub
     */
    private ?FakeGitHub $github = null;

    /**
     * The reporter under test.
     *
     * @var DependencyFailureReporter
     */
    private ?DependencyFailureReporter $reporter = null;


    /**
     * Sets up a failed run of pull request #1, like guibranco/pull-request-ui#1035.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->github   = new FakeGitHub();
        $this->reporter = new DependencyFailureReporter();
        $this->github->comments(1, []);

    }//end setUp()


    /**
     * Sets up the run, its jobs and the failed job's log. Registered first: the fake matches URLs by
     * their parts, in the order they were set up, and the run's URL is a part of its jobs' URL.
     *
     * @param string $conclusion The run's conclusion.
     * @param string $log        The failed job's log.
     *
     * @return void
     */
    private function failedRun(string $conclusion = "failure", ?string $log = null): void
    {
        $log ??= file_get_contents(__DIR__."/Fixtures/WorkflowLogs/npm-eresolve-pull-request-ui-1035.log");

        $job = [
            "id"         => self::JOB_ID,
            "name"       => "Build and Test",
            "conclusion" => "failure",
            "html_url"   => "https://github.com/owner/repo/actions/runs/".self::RUN_ID."/job/".self::JOB_ID,
            "steps"      => [
                [
                    "name"       => "Checkout repository",
                    "conclusion" => "success",
                ],
                [
                    "name"       => "Install dependencies",
                    "conclusion" => "failure",
                ],
                [
                    "name"       => "Build",
                    "conclusion" => "skipped",
                ],
            ],
        ];
        $passed = [
            "id"         => 1,
            "name"       => "Lint",
            "conclusion" => "success",
            "steps"      => [],
        ];

        $this->github->answer("actions/runs/".self::RUN_ID."/attempts/1/jobs", json_encode(["jobs" => [$passed, $job]]));
        $this->github->answer("actions/jobs/".self::JOB_ID."/logs", $log);
        $this->github->answer("actions/runs/".self::RUN_ID, json_encode([
            "id"            => self::RUN_ID,
            "name"          => "Build and Test on Pull Request",
            "workflow_id"   => self::WORKFLOW_ID,
            "conclusion"    => $conclusion,
            "run_attempt"   => 1,
            "head_sha"      => self::HEAD_SHA,
            "html_url"      => "https://github.com/owner/repo/actions/runs/".self::RUN_ID,
            "repository"    => ["id" => 7],
            "pull_requests" => [
                [
                    "number" => 1,
                    "base"   => ["repo" => ["id" => 7]],
                ],
            ],
        ]));

    }//end failedRun()


    /**
     * Sets up pull request #1.
     *
     * @param string $headSha Its head.
     * @param string $state   Its state.
     *
     * @return void
     */
    private function pullRequest(string $headSha = self::HEAD_SHA, string $state = "open"): void
    {
        $this->github->answer(self::REPO."/pulls/1", json_encode(["number" => 1, "state" => $state, "head" => ["sha" => $headSha]]));

    }//end pullRequest()


    /**
     * A dependency failure is explained on the pull request, with the job, the step and the conflict.
     *
     * @return void
     */
    public function testCommentsOnTheDependencyFailure(): void
    {
        $this->failedRun();
        $this->pullRequest();

        $result = $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1);

        $this->assertSame(1, $result["findings"]);
        $this->assertSame([1 => BotCommentUpserter::CREATED], $result["pullRequests"]);
        $this->assertCount(1, $this->github->posted());

        $comment = $this->github->posted()[0];
        $this->assertStringStartsWith((new DependencyFailureCommentBuilder())->marker(self::WORKFLOW_ID), $comment);
        $this->assertStringContainsString("Build and Test on Pull Request", $comment);
        $this->assertStringContainsString("**Build and Test**", $comment);
        $this->assertStringContainsString("› Install dependencies", $comment);
        $this->assertStringContainsString("npm `ERESOLVE` while installing packages", $comment);
        $this->assertStringContainsString("`typescript@7.0.2` is installed, but `typescript-eslint@8.74.0` requires `typescript@>=4.8.4 <6.1.0` (peer dependency).", $comment);
        $this->assertStringContainsString("aead4f6", $comment);

    }//end testCommentsOnTheDependencyFailure()


    /**
     * The log is fetched as a request whose missing log (expired, deleted) is expected.
     *
     * @return void
     */
    public function testAMissingLogIsExpected(): void
    {
        $this->failedRun();
        $this->pullRequest();

        $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1);

        $this->assertSame([404, 410], $this->github->expectedStatusCodes(self::REPO."/actions/jobs/".self::JOB_ID."/logs"));

    }//end testAMissingLogIsExpected()


    /**
     * A job that failed for another reason gets no comment.
     *
     * @return void
     */
    public function testNoCommentWhenTheFailureIsNotADependency(): void
    {
        $this->failedRun("failure", "FAIL src/App.test.tsx\n##[error]Process completed with exit code 1.\n");
        $this->pullRequest();

        $result = $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1);

        $this->assertSame("no job failed because of a dependency", $result["reason"]);
        $this->assertSame([], $this->github->posted());

    }//end testNoCommentWhenTheFailureIsNotADependency()


    /**
     * A run whose latest attempt passed (a re-run) is left alone, without reading any log.
     *
     * @return void
     */
    public function testARerunThatPassedIsLeftAlone(): void
    {
        $this->failedRun("success");

        $result = $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1);

        $this->assertSame("the run's latest attempt didn't fail", $result["reason"]);
        $this->assertCount(1, $this->github->requests());

    }//end testARerunThatPassedIsLeftAlone()


    /**
     * A closed pull request gets no comment.
     *
     * @return void
     */
    public function testClosedPullRequestIsSkipped(): void
    {
        $this->failedRun();
        $this->pullRequest(self::HEAD_SHA, "closed");

        $result = $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1);

        $this->assertSame([1 => "skipped: closed"], $result["pullRequests"]);
        $this->assertSame([], $this->github->posted());

    }//end testClosedPullRequestIsSkipped()


    /**
     * When the head moved to a commit the workflow didn't run on (the bot merged the base branch),
     * the failure is still the pull request's latest result, so it's reported.
     *
     * @return void
     */
    public function testReportsWhenTheWorkflowDidNotRunOnTheNewHead(): void
    {
        $this->github->answer("workflows/".self::WORKFLOW_ID."/runs?head_sha=".self::MERGE_SHA, json_encode(["total_count" => 0]));
        $this->failedRun();
        $this->pullRequest(self::MERGE_SHA);

        $result = $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1);

        $this->assertSame([1 => BotCommentUpserter::CREATED], $result["pullRequests"]);

    }//end testReportsWhenTheWorkflowDidNotRunOnTheNewHead()


    /**
     * When the workflow already ran on the new head, that run is the one that counts.
     *
     * @return void
     */
    public function testSkipsWhenTheWorkflowRanOnTheNewHead(): void
    {
        $this->github->answer("workflows/".self::WORKFLOW_ID."/runs?head_sha=".self::MERGE_SHA, json_encode(["total_count" => 1]));
        $this->failedRun();
        $this->pullRequest(self::MERGE_SHA);

        $result = $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1);

        $this->assertSame([1 => "skipped: the workflow ran on the new head"], $result["pullRequests"]);
        $this->assertSame([], $this->github->posted());

    }//end testSkipsWhenTheWorkflowRanOnTheNewHead()


    /**
     * The bot's earlier comment for the workflow is edited rather than a new one posted.
     *
     * @return void
     */
    public function testUpdatesItsEarlierComment(): void
    {
        $marker = (new DependencyFailureCommentBuilder())->marker(self::WORKFLOW_ID);
        $this->github->comments(1, [["id" => 555, "user" => ["type" => "Bot"], "body" => "{$marker}\nold failure"]]);
        $this->github->answer("issues/comments/555", "{}");
        $this->failedRun();
        $this->pullRequest();

        $result = $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1);

        $this->assertSame([1 => BotCommentUpserter::UPDATED], $result["pullRequests"]);
        $this->assertContains("PATCH ".FakeGitHub::TOKEN." ".self::REPO."/issues/comments/555", $this->github->requests());
        $this->assertSame([], $this->github->posted());

    }//end testUpdatesItsEarlierComment()


    /**
     * A run GitHub no longer has is nothing to report.
     *
     * @return void
     */
    public function testARunThatIsGoneIsSkipped(): void
    {
        $this->github->fail("actions/runs/".self::RUN_ID, 404);

        $result = $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1);

        $this->assertSame("the run no longer exists", $result["reason"]);

    }//end testARunThatIsGoneIsSkipped()


}//end class
