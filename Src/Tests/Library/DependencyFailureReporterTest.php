<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\BotCommentUpserter;
use GuiBranco\GStracciniBot\Library\DependencyFailureCommentBuilder;
use GuiBranco\GStracciniBot\Library\DependencyFailureReporter;
use GuiBranco\GStracciniBot\Library\DependencyProblemNotifier;
use GuiBranco\GStracciniBot\Library\GitHubRequestException;
use GuiBranco\GStracciniBot\Library\PullRequestNotification;
use GuiBranco\Pancake\RequestException;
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

    private const INSTALLATION_ID = 12345;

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
     * Where the reporter's notifications go.
     *
     * @var InMemoryNotificationStore
     */
    private ?InMemoryNotificationStore $notifications = null;


    /**
     * Sets up a failed run of pull request #1, like guibranco/pull-request-ui#1035.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->github   = new FakeGitHub();
        $this->notifications = new InMemoryNotificationStore();
        $this->reporter      = new DependencyFailureReporter(null, null, null, new DependencyProblemNotifier($this->notifications));
        $this->github->comments(1, []);

    }//end setUp()


    /**
     * Sets up the run, its jobs and the failed job's log. Registered first: the fake matches URLs by
     * their parts, in the order they were set up, and the run's URL is a part of its jobs' URL.
     *
     * @param string $conclusion   The run's conclusion.
     * @param string $log          The failed job's log.
     * @param bool   $listsItsPulls Whether GitHub lists the pull request on the run (it doesn't for a fork).
     *
     * @return void
     */
    private function failedRun(string $conclusion = "failure", ?string $log = null, bool $listsItsPulls = true): void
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
        $pullRequests = [];
        if ($listsItsPulls === true) {
            $pullRequests[] = [
                "number" => 1,
                "base"   => ["repo" => ["id" => 7]],
            ];
        }

        $this->github->answer("actions/runs/".self::RUN_ID, json_encode([
            "id"            => self::RUN_ID,
            "name"          => "Build and Test on Pull Request",
            "workflow_id"   => self::WORKFLOW_ID,
            "conclusion"    => $conclusion,
            "run_attempt"   => 1,
            "head_sha"      => self::HEAD_SHA,
            "html_url"      => "https://github.com/owner/repo/actions/runs/".self::RUN_ID,
            "repository"    => ["id" => 7],
            "pull_requests" => $pullRequests,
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
        $this->github->answer(self::REPO."/pulls/1", json_encode([
            "id"       => 1001,
            "node_id"  => "PR_kwDOnode1",
            "number"   => 1,
            "html_url" => "https://github.com/owner/repo/pull/1",
            "state"    => $state,
            "head"     => ["sha" => $headSha],
        ]));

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
     * A job that failed for another reason gets the fallback comment: the failed job and step,
     * with the lines that led to the error, and no notification.
     *
     * @return void
     */
    public function testFallsBackWhenNotADependency(): void
    {
        $log = "FAIL src/App.test.tsx\n  Expected: 2, Received: 3\n##[error]Process completed with exit code 1.\n";
        $this->failedRun("failure", $log);
        $this->pullRequest();

        $result = $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1, self::INSTALLATION_ID);

        $this->assertSame(0, $result["findings"]);
        $this->assertSame(DependencyFailureReporter::KIND_FAILURE, $result["kind"]);
        $this->assertNull($result["reason"]);
        $this->assertSame([1 => BotCommentUpserter::CREATED], $result["pullRequests"]);
        $this->assertSame([], $result["notified"]);
        $this->assertSame([], $this->notifications->unread);

        $comment = $this->github->posted()[0];
        $this->assertStringStartsWith((new DependencyFailureCommentBuilder())->marker(self::WORKFLOW_ID), $comment);
        $this->assertStringContainsString("### ❌ Workflow failed", $comment);
        $runLink = "[Build and Test on Pull Request](https://github.com/owner/repo/actions/runs/".self::RUN_ID.")";
        $this->assertStringContainsString("{$runLink} workflow failed on aead4f6", $comment);
        $this->assertStringContainsString("**Build and Test**", $comment);
        $this->assertStringContainsString("› Install dependencies", $comment);
        $excerpt = "FAIL src/App.test.tsx\n  Expected: 2, Received: 3\nError: Process completed with exit code 1.";
        $this->assertStringContainsString($excerpt, $comment);
        $this->assertStringNotContainsString("📦", $comment);

    }//end testFallsBackWhenNotADependency()


    /**
     * A failed job whose log is gone is still listed by the fallback comment.
     *
     * @return void
     */
    public function testFallbackListsAJobWhoseLogIsGone(): void
    {
        $this->failedRun();
        $this->github->fail("actions/jobs/".self::JOB_ID."/logs", 410);
        $this->pullRequest();

        $result = $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1);

        $this->assertSame(DependencyFailureReporter::KIND_FAILURE, $result["kind"]);
        $this->assertStringContainsString("The job's log can't be read any more.", $this->github->posted()[0]);

    }//end testFallbackListsAJobWhoseLogIsGone()


    /**
     * A job that printed nothing in its failed step is told apart from one whose log is gone.
     *
     * @return void
     */
    public function testFallbackTellsAnEmptyStepApart(): void
    {
        $this->failedRun("failure", "\n\n");
        $this->pullRequest();

        $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1);

        $comment = $this->github->posted()[0];
        $this->assertStringContainsString("The failed step printed nothing.", $comment);
        $this->assertStringNotContainsString("can't be read any more", $comment);

    }//end testFallbackTellsAnEmptyStepApart()


    /**
     * Every failed or timed out job is named: the logs of the first five are read, the others listed.
     *
     * @return void
     */
    public function testFallbackListsEveryFailedJob(): void
    {
        $jobs = [];
        for ($i = 1; $i <= 7; $i++) {
            $jobs[] = [
                "id"         => $i,
                "name"       => "matrix {$i}",
                "conclusion" => ($i === 7 ? "timed_out" : "failure"),
                "html_url"   => "https://github.com/owner/repo/actions/runs/".self::RUN_ID."/job/{$i}",
                "steps"      => [],
            ];
            $this->github->answer("actions/jobs/{$i}/logs", "##[error]Process completed with exit code 1.\n");
        }

        $this->github->answer("jobs?per_page=100&page=1", json_encode(["jobs" => $jobs]));
        $this->failedRun();
        $this->pullRequest();

        $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1);

        $comment = $this->github->posted()[0];
        $this->assertSame(5, substr_count($comment, "<summary>Log excerpt</summary>"));
        $this->assertStringContainsString("2 more job(s) failed, whose logs weren't read: [matrix 6]", $comment);
        $jobLink = "[matrix 7](https://github.com/owner/repo/actions/runs/".self::RUN_ID."/job/7)";
        $this->assertStringContainsString($jobLink, $comment);
        $notRead = "GET ".FakeGitHub::TOKEN." ".self::REPO."/actions/jobs/6/logs";
        $this->assertNotContains($notRead, $this->github->requests());

    }//end testFallbackListsEveryFailedJob()


    /**
     * The fallback comment stays under GitHub's comment size limit: an excerpt that doesn't fit
     * is left out, its job still named.
     *
     * @return void
     */
    public function testFallbackStaysUnderTheSizeLimit(): void
    {
        $jobs = [];
        $line = "##[error]".str_repeat("y", 600)."\n";
        for ($i = 1; $i <= 5; $i++) {
            $jobs[] = [
                "id"         => $i,
                "name"       => "matrix {$i}",
                "conclusion" => "failure",
                "html_url"   => "https://github.com/owner/repo/actions/runs/".self::RUN_ID."/job/{$i}",
                "steps"      => [],
            ];
            $this->github->answer("actions/jobs/{$i}/logs", str_repeat($line, 60));
        }

        $this->github->answer("jobs?per_page=100&page=1", json_encode(["jobs" => $jobs]));
        $this->failedRun();
        $this->pullRequest();

        $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1);

        $comment = $this->github->posted()[0];
        $this->assertLessThan(65536, mb_strlen($comment));
        $this->assertStringContainsString("The log excerpt is too long to show here: see the job.", $comment);
        $this->assertStringContainsString("**matrix 5**", $comment);

    }//end testFallbackStaysUnderTheSizeLimit()


    /**
     * When the workflow fails again for another reason, its unread dependency notification is withdrawn.
     *
     * @return void
     */
    public function testFallbackWithdrawsTheNotification(): void
    {
        $this->failedRun();
        $this->pullRequest();
        $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1, self::INSTALLATION_ID);
        $this->assertCount(1, $this->notifications->unread);

        $this->failedRun("failure", "##[error]Process completed with exit code 1.\n");
        $result = $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1, self::INSTALLATION_ID);

        $this->assertSame(DependencyFailureReporter::KIND_FAILURE, $result["kind"]);
        $this->assertSame([], $result["notified"]);
        $this->assertSame([], $this->notifications->unread);

    }//end testFallbackWithdrawsTheNotification()


    /**
     * An out-of-support target framework, as the CSharpier linter action fails on it
     * (GuilhermeStracini/POC-dotnet-source-generator#184), is explained as a dependency problem.
     *
     * @return void
     */
    public function testExplainsAnUnsupportedTargetFramework(): void
    {
        $fixture = "dotnet-unsupported-framework-poc-dotnet-source-generator-184.log";
        $log     = file_get_contents(__DIR__."/Fixtures/WorkflowLogs/".$fixture);
        $this->failedRun("failure", $log);
        $this->pullRequest();

        $result = $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1, self::INSTALLATION_ID);

        $this->assertSame(1, $result["findings"]);
        $this->assertSame(DependencyFailureReporter::KIND_DEPENDENCY, $result["kind"]);
        $this->assertSame([1], $result["notified"]);

        $comment = $this->github->posted()[0];
        $finding = ".NET `UNSUPPORTED_TARGET_FRAMEWORK` while checking the target framework";
        $this->assertStringContainsString($finding, $comment);
        $this->assertStringContainsString("`net8.0` (out of support since 2026-11-10)", $comment);
        $advice = "The workflow can't pass until the projects target a framework the build supports.";
        $this->assertStringContainsString($advice, $comment);
        $this->assertStringNotContainsString("A dependency bot update can't pass", $comment);

    }//end testExplainsAnUnsupportedTargetFramework()


    /**
     * A failure after a dependency problem replaces the workflow's comment instead of adding another one.
     *
     * @return void
     */
    public function testFallbackUpdatesTheComment(): void
    {
        $marker = (new DependencyFailureCommentBuilder())->marker(self::WORKFLOW_ID);
        $earlier = [
            "id"   => 555,
            "user" => ["type" => "Bot"],
            "body" => "{$marker}\n### 📦 Dependency problem\n",
        ];
        $this->github->comments(1, [$earlier]);
        $this->github->answer("issues/comments/555", "{}");
        $this->failedRun("failure", "##[error]Process completed with exit code 1.\n");
        $this->pullRequest();

        $result = $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1);

        $this->assertSame([1 => BotCommentUpserter::UPDATED], $result["pullRequests"]);
        $patch = "PATCH ".FakeGitHub::TOKEN." ".self::REPO."/issues/comments/555";
        $this->assertContains($patch, $this->github->requests());
        $this->assertSame([], $this->github->posted());

    }//end testFallbackUpdatesTheComment()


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


    /**
     * A log download that fails for another reason than the log being gone is not taken as
     * "no dependency problem": the error goes up, so the run is processed again.
     *
     * @return void
     */
    public function testAFailedLogDownloadIsNotSwallowed(): void
    {
        $this->failedRun();
        $this->github->fail("actions/jobs/".self::JOB_ID."/logs", 500);
        $this->pullRequest();

        $this->expectException(RequestException::class);

        $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1);

    }//end testAFailedLogDownloadIsNotSwallowed()


    /**
     * A failed job listed past the first page of jobs is found.
     *
     * @return void
     */
    public function testFindsAFailedJobPastTheFirstPage(): void
    {
        $passed = [];
        for ($i = 1; $i <= 100; $i++) {
            $passed[] = [
                "id"         => $i,
                "name"       => "matrix {$i}",
                "conclusion" => "success",
                "steps"      => [],
            ];
        }

        $failed = [
            "id"         => self::JOB_ID,
            "name"       => "matrix 101",
            "conclusion" => "failure",
            "html_url"   => "https://github.com/owner/repo/actions/runs/".self::RUN_ID."/job/".self::JOB_ID,
            "steps"      => [],
        ];

        $this->github->answer("jobs?per_page=100&page=1", json_encode(["jobs" => $passed]));
        $this->github->answer("jobs?per_page=100&page=2", json_encode(["jobs" => [$failed]]));
        $this->failedRun();
        $this->pullRequest();

        $result = $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1);

        $this->assertSame(1, $result["findings"]);
        $this->assertStringContainsString("**matrix 101**", $this->github->posted()[0]);

    }//end testFindsAFailedJobPastTheFirstPage()


    /**
     * Another bot quoting the marker is not taken for this bot's comment.
     *
     * @return void
     */
    public function testIgnoresTheMarkerQuotedByAnotherBot(): void
    {
        $marker   = (new DependencyFailureCommentBuilder())->marker(self::WORKFLOW_ID);
        $comments = [
            [
                "id"   => 777,
                "user" => [
                    "type"  => "Bot",
                    "login" => "coderabbitai[bot]",
                ],
                "body" => "quoting {$marker}",
            ],
        ];
        $this->github->comments(1, $comments);
        $this->failedRun();
        $this->pullRequest();

        $reporter = new DependencyFailureReporter(null, null, new BotCommentUpserter("gstraccini[bot]"));
        $result   = $reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1);

        $this->assertSame([1 => BotCommentUpserter::CREATED], $result["pullRequests"]);
        $this->assertNotContains("PATCH ".FakeGitHub::TOKEN." ".self::REPO."/issues/comments/777", $this->github->requests());

    }//end testIgnoresTheMarkerQuotedByAnotherBot()


    /**
     * Past the last page looked through, the bot stops instead of posting what could be a duplicate.
     *
     * @return void
     */
    public function testStopsInsteadOfDuplicatingPastThePageLimit(): void
    {
        $page = [];
        for ($i = 1; $i <= 100; $i++) {
            $page[] = [
                "id"   => $i,
                "user" => ["type" => "User"],
                "body" => "comment {$i}",
            ];
        }

        for ($number = 1; $number <= 30; $number++) {
            $this->github->comments($number, $page);
        }

        $this->failedRun();
        $this->pullRequest();

        $this->expectException(GitHubRequestException::class);

        $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1);

    }//end testStopsInsteadOfDuplicatingPastThePageLimit()


    /**
     * A pull request found from the run's commit (a fork's, which GitHub doesn't list on the run) is
     * reported even when its head moved on, as long as the workflow didn't run on the new head.
     *
     * @return void
     */
    public function testReportsACommitDiscoveredPullRequestWhoseHeadMoved(): void
    {
        $pulls = [
            [
                "number" => 1,
                "state"  => "open",
                "head"   => ["sha" => self::MERGE_SHA],
            ],
        ];
        $this->github->answer("commits/".self::HEAD_SHA."/pulls", json_encode($pulls));
        $this->github->answer("workflows/".self::WORKFLOW_ID."/runs?head_sha=".self::MERGE_SHA, json_encode(["total_count" => 0]));
        $this->failedRun("failure", null, false);
        $this->pullRequest(self::MERGE_SHA);

        $result = $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, null);

        $this->assertSame([1 => BotCommentUpserter::CREATED], $result["pullRequests"]);

    }//end testReportsACommitDiscoveredPullRequestWhoseHeadMoved()


    /**
     * The pull request commented on also gets a "📦 Dependency problem" notification for the
     * website/portal, with the conflict in Markdown and the log excerpt in a ```log fence.
     *
     * @return void
     */
    public function testLogsANotificationForThePullRequest(): void
    {
        $this->failedRun();
        $this->pullRequest();

        $result = $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1, self::INSTALLATION_ID);

        $this->assertSame([1], $result["notified"]);
        $this->assertCount(1, $this->notifications->unread);

        $notification = array_values($this->notifications->unread)[0];
        $this->assertSame(PullRequestNotification::TYPE_DEPENDENCY_PROBLEM, $notification->type);
        $this->assertSame("owner", $notification->owner);
        $this->assertSame("repo", $notification->repo);
        $this->assertSame(self::INSTALLATION_ID, $notification->installationId);
        $this->assertSame("📦 Dependency problem in Build and Test on Pull Request", $notification->title);
        $this->assertSame("https://github.com/owner/repo/pull/1", $notification->url);
        $this->assertSame(1001, $notification->pullRequestId);
        $this->assertSame(1, $notification->pullRequestNumber);
        $this->assertSame("PR_kwDOnode1", $notification->pullRequestNodeId);

        $message = $notification->message;
        $this->assertStringStartsWith(
            "The [Build and Test on Pull Request](https://github.com/owner/repo/actions/runs/".self::RUN_ID.") workflow failed on "
            ."[aead4f6](https://github.com/owner/repo/commit/".self::HEAD_SHA.") because of a dependency:",
            $message
        );
        $this->assertStringContainsString("[Build and Test](https://github.com/owner/repo/actions/runs/".self::RUN_ID."/job/".self::JOB_ID.") › Install dependencies\n", $message);
        $this->assertStringContainsString("npm `ERESOLVE` while installing packages:\n", $message);
        $this->assertStringContainsString("`typescript@7.0.2` is installed, but `typescript-eslint@8.74.0` requires `typescript@>=4.8.4 <6.1.0` (peer dependency).", $message);
        $this->assertMatchesRegularExpression('/^```+log\n.*ERESOLVE/ms', $message);
        $this->assertStringContainsString("Detected from the job logs of [aead4f6](", $message);
        $this->assertStringNotContainsString("<details>", $message);

    }//end testLogsANotificationForThePullRequest()


    /**
     * A workflow that fails again updates its unread notification instead of adding another one.
     *
     * @return void
     */
    public function testRepeatedFailureUpdatesNotification(): void
    {
        $this->failedRun();
        $this->pullRequest();

        $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1, self::INSTALLATION_ID);
        $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1, self::INSTALLATION_ID);

        $this->assertCount(1, $this->notifications->unread);
        $this->assertSame(1, $this->notifications->updates);

    }//end testRepeatedFailureUpdatesNotification()


    /**
     * A skipped pull request (here, closed) gets no notification.
     *
     * @return void
     */
    public function testNoNotificationWithoutAComment(): void
    {
        $this->failedRun();
        $this->pullRequest(self::HEAD_SHA, "closed");

        $result = $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1, self::INSTALLATION_ID);

        $this->assertSame([], $result["notified"]);
        $this->assertSame([], $this->notifications->unread);

    }//end testNoNotificationWithoutAComment()


    /**
     * A notification that can't be written doesn't stop the comment: it is only logged.
     *
     * @return void
     */
    public function testNotificationFailureKeepsComment(): void
    {
        $this->notifications->databaseDown = true;
        $this->failedRun();
        $this->pullRequest();

        $result = $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1, self::INSTALLATION_ID);

        $this->assertSame([1 => BotCommentUpserter::CREATED], $result["pullRequests"]);
        $this->assertSame([], $result["notified"]);
        $this->assertCount(1, $this->github->posted());

    }//end testNotificationFailureKeepsComment()


    /**
     * Without an installation, the pull request is commented on, but no notification is logged.
     *
     * @return void
     */
    public function testNoNotificationWithoutAnInstallation(): void
    {
        $this->failedRun();
        $this->pullRequest();

        $result = $this->reporter->report(FakeGitHub::TOKEN, self::REPO, self::RUN_ID, 1);

        $this->assertSame([1 => BotCommentUpserter::CREATED], $result["pullRequests"]);
        $this->assertSame([], $this->notifications->unread);

    }//end testNoNotificationWithoutAnInstallation()


}//end class
