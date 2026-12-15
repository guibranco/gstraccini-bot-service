<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\WorkflowRunApprovalNotification;
use GuiBranco\GStracciniBot\Library\WorkflowRunApprovalTracker;
use PHPUnit\Framework\TestCase;

/**
 * How WorkflowRunApprovalTracker keeps the pending actions of the workflow runs awaiting approval.
 */
class WorkflowRunApprovalTrackerTest extends TestCase
{
    private const RUN_ID = 46924386247;

    private const INSTALLATION_ID = 12345;

    private const RUN_URL = "https://github.com/owner/repo/actions/runs/46924386247";

    /**
     * The fake GitHub API.
     *
     * @var FakeGitHub
     */
    private ?FakeGitHub $github = null;

    /**
     * Where the items go.
     *
     * @var InMemoryNotificationStore
     */
    private ?InMemoryNotificationStore $store = null;

    /**
     * The tracker under test.
     *
     * @var WorkflowRunApprovalTracker
     */
    private ?WorkflowRunApprovalTracker $tracker = null;


    /**
     * Sets up the fake API and an empty store.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->github  = new FakeGitHub();
        $this->store   = new InMemoryNotificationStore();
        $this->tracker = new WorkflowRunApprovalTracker($this->store);

    }//end setUp()


    /**
     * Sets up the run.
     *
     * @param string      $status       Its status.
     * @param string|null $conclusion   Its conclusion.
     * @param array       $pullRequests What GitHub lists on it (nothing for a fork).
     *
     * @return void
     */
    private function workflowRun(string $status, ?string $conclusion, array $pullRequests = []): void
    {
        $this->github->answer("actions/runs/".self::RUN_ID, json_encode([
            "id"                => self::RUN_ID,
            "name"              => "Build",
            "run_number"        => 321,
            "status"            => $status,
            "conclusion"        => $conclusion,
            "head_sha"          => "abc123",
            "head_branch"       => "patch-1",
            "head_repository"   => ["owner" => ["login" => "contributor"]],
            "repository"        => ["id" => 7],
            "triggering_actor"  => ["login" => "contributor"],
            "pull_requests"     => $pullRequests,
        ]));

    }//end run()


    /**
     * A pull request as GitHub lists it.
     *
     * @param int    $number Its number.
     * @param string $state  Its state.
     *
     * @return array
     */
    private function pullRequest(int $number, string $state = "open"): array
    {
        return [
            "id"       => 9000 + $number,
            "number"   => $number,
            "node_id"  => "PR_node{$number}",
            "title"    => "Fix typo",
            "state"    => $state,
            "html_url" => "https://github.com/owner/repo/pull/{$number}",
        ];

    }//end pullRequest()


    /**
     * GitHub's statuses and conclusions map to the reasons a run waits.
     *
     * @return void
     */
    public function testWaitingReason(): void
    {
        $this->assertSame(WorkflowRunApprovalNotification::REASON_APPROVAL, WorkflowRunApprovalTracker::waitingReason("completed", "action_required"));
        $this->assertSame(WorkflowRunApprovalNotification::REASON_APPROVAL, WorkflowRunApprovalTracker::waitingReason("action_required", null));
        $this->assertSame(WorkflowRunApprovalNotification::REASON_DEPLOYMENT_REVIEW, WorkflowRunApprovalTracker::waitingReason("waiting", null));
        $this->assertNull(WorkflowRunApprovalTracker::waitingReason("completed", "failure"));
        $this->assertNull(WorkflowRunApprovalTracker::waitingReason("in_progress", null));
        $this->assertNull(WorkflowRunApprovalTracker::waitingReason(null, null));

    }//end testWaitingReason()


    /**
     * A fork's run lists no pull request: the head commit's open pull request is the one it belongs to.
     *
     * @return void
     */
    public function testForkRunAwaitingApprovalIsTrackedOnItsPullRequest(): void
    {
        $this->workflowRun("completed", "action_required");
        $this->github->answer("commits/abc123/pulls", json_encode([$this->pullRequest(5, "closed"), $this->pullRequest(6)]));

        $outcome = $this->tracker->track(FakeGitHub::TOKEN, "owner", "repo", self::RUN_ID, self::INSTALLATION_ID);

        $this->assertSame("awaits approval (#6)", $outcome);
        $item = $this->store->pendingActions[self::RUN_URL];
        $this->assertSame("Build #321 awaits approval", $item->title);
        $this->assertSame(6, $item->pullRequestNumber);
        $this->assertSame(9006, $item->pullRequestId);
        $this->assertSame("PR_node6", $item->pullRequestNodeId);
        $this->assertSame(self::INSTALLATION_ID, $item->installationId);
        $this->assertStringContainsString("pull request #6 (Fix typo)", $item->message);
        $this->assertStringContainsString("@contributor", $item->message);
        $this->assertStringContainsString("**Approve and run**", $item->message);

    }//end testForkRunAwaitingApprovalIsTrackedOnItsPullRequest()


    /**
     * When the head commit lists no pull request, the fork's branch finds it.
     *
     * @return void
     */
    public function testFallsBackToTheForkBranch(): void
    {
        $this->workflowRun("completed", "action_required");
        $this->github->answer("commits/abc123/pulls", "[]");
        $this->github->answer("pulls?state=open&head=contributor%3Apatch-1", json_encode([$this->pullRequest(8)]));

        $outcome = $this->tracker->track(FakeGitHub::TOKEN, "owner", "repo", self::RUN_ID, self::INSTALLATION_ID);

        $this->assertSame("awaits approval (#8)", $outcome);
        $this->assertSame(8, $this->store->pendingActions[self::RUN_URL]->pullRequestNumber);

    }//end testFallsBackToTheForkBranch()


    /**
     * A deployment awaiting review on a push has no pull request, and is tracked all the same.
     *
     * @return void
     */
    public function testDeploymentReviewWithoutPullRequest(): void
    {
        $this->workflowRun("waiting", null);
        $this->github->answer("commits/abc123/pulls", "[]");
        $this->github->answer("pulls?state=open", "[]");

        $outcome = $this->tracker->track(FakeGitHub::TOKEN, "owner", "repo", self::RUN_ID, self::INSTALLATION_ID);

        $this->assertSame("awaits deployment_review (no pull request)", $outcome);
        $item = $this->store->pendingActions[self::RUN_URL];
        $this->assertSame("Build #321 awaits a deployment review", $item->title);
        $this->assertNull($item->pullRequestNumber);
        $this->assertStringContainsString("on `patch-1`", $item->message);
        $this->assertStringContainsString("**Review deployments**", $item->message);

    }//end testDeploymentReviewWithoutPullRequest()


    /**
     * A run seen again while it waits updates its item rather than adding another.
     *
     * @return void
     */
    public function testRunSeenTwiceKeepsOneItem(): void
    {
        $this->workflowRun("completed", "action_required", [["number" => 6, "base" => ["repo" => ["id" => 7]]]]);
        $this->github->answer("pulls/6", json_encode($this->pullRequest(6)));

        $this->tracker->track(FakeGitHub::TOKEN, "owner", "repo", self::RUN_ID, self::INSTALLATION_ID);
        $this->tracker->track(FakeGitHub::TOKEN, "owner", "repo", self::RUN_ID, self::INSTALLATION_ID);

        $this->assertCount(1, $this->store->pendingActions);
        $this->assertSame(1, $this->store->updates);

    }//end testRunSeenTwiceKeepsOneItem()


    /**
     * A run approved by the time it's handled has its item withdrawn instead.
     *
     * @return void
     */
    public function testRunNoLongerWaitingIsResolved(): void
    {
        $this->store->pendingActions[self::RUN_URL] = new WorkflowRunApprovalNotification("owner", "repo", 1, self::RUN_URL, "t", "m");
        $this->workflowRun("in_progress", null);

        $outcome = $this->tracker->track(FakeGitHub::TOKEN, "owner", "repo", self::RUN_ID, self::INSTALLATION_ID);

        $this->assertSame("the run no longer waits", $outcome);
        $this->assertSame([], $this->store->pendingActions);

    }//end testRunNoLongerWaitingIsResolved()


    /**
     * A deleted run has its item withdrawn.
     *
     * @return void
     */
    public function testDeletedRunIsResolved(): void
    {
        $this->store->pendingActions[self::RUN_URL] = new WorkflowRunApprovalNotification("owner", "repo", 1, self::RUN_URL, "t", "m");
        $this->github->fail("actions/runs/".self::RUN_ID, 404);

        $outcome = $this->tracker->track(FakeGitHub::TOKEN, "owner", "repo", self::RUN_ID, self::INSTALLATION_ID);

        $this->assertSame("the run no longer exists", $outcome);
        $this->assertSame([], $this->store->pendingActions);

    }//end testDeletedRunIsResolved()


    /**
     * A database failure is reported in the outcome, not thrown.
     *
     * @return void
     */
    public function testDatabaseFailureIsNotThrown(): void
    {
        $this->workflowRun("waiting", null);
        $this->github->answer("commits/abc123/pulls", "[]");
        $this->github->answer("pulls?state=open", "[]");
        $this->store->databaseDown = true;

        $this->assertSame("could not log the pending action", $this->tracker->track(FakeGitHub::TOKEN, "owner", "repo", self::RUN_ID, self::INSTALLATION_ID));
        $this->assertFalse($this->tracker->resolve("owner", "repo", self::RUN_ID));

    }//end testDatabaseFailureIsNotThrown()


}//end class
