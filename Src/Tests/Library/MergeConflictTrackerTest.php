<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use DateTimeImmutable;
use GuiBranco\GStracciniBot\Library\MergeConflictNotification;
use GuiBranco\GStracciniBot\Library\MergeConflictTracker;
use GuiBranco\GStracciniBot\Library\RecreateRequestStatus;
use GuiBranco\GStracciniBot\Library\WorkflowRunApprovalNotification;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * How MergeConflictTracker keeps the pending actions of pull requests whose conflicts need someone.
 */
class MergeConflictTrackerTest extends TestCase
{
    private const PR_URL = "https://github.com/ApiBR/sports-agenda-matches-worker/pull/302";

    private const DEPENDABOT = "dependabot[bot]";

    /**
     * Where the items go.
     *
     * @var InMemoryNotificationStore
     */
    private ?InMemoryNotificationStore $store = null;

    /**
     * The tracker under test.
     *
     * @var MergeConflictTracker
     */
    private ?MergeConflictTracker $tracker = null;

    /**
     * The moment the pull request is evaluated at.
     *
     * @var DateTimeImmutable
     */
    private ?DateTimeImmutable $now = null;


    /**
     * Sets up an empty store.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->store   = new InMemoryNotificationStore();
        $this->tracker = new MergeConflictTracker($this->store);
        $this->now     = new DateTimeImmutable("2026-12-16T10:40:00Z");

    }//end setUp()


    /**
     * The pull request, as GitHub returns it.
     *
     * @return object
     */
    private function pullRequest(): object
    {
        $pullRequest            = new stdClass();
        $pullRequest->id        = 3000000302;
        $pullRequest->number    = 302;
        $pullRequest->node_id   = "PR_kwDO302";
        $pullRequest->html_url  = self::PR_URL;
        $pullRequest->title     = "Bump Serilog and Serilog.Sinks.LogStream";
        $pullRequest->base      = new stdClass();
        $pullRequest->base->ref = "main";

        return $pullRequest;

    }//end pullRequest()


    /**
     * Tracks the pull request.
     *
     * @param string                     $author   Its author.
     * @param RecreateRequestStatus|null $recreate Where the recreate request stood.
     *
     * @return string|null
     */
    private function track(string $author, ?RecreateRequestStatus $recreate): ?string
    {
        return $this->tracker->track("ApiBR", "sports-agenda-matches-worker", 42, $this->pullRequest(), $author, $recreate, $this->now);

    }//end track()


    /**
     * Three recreate requests left unanswered (PR #302's case) log an item.
     *
     * @return void
     */
    public function testUnansweredRecreateRequestsLogItem(): void
    {
        $recreate = new RecreateRequestStatus(RecreateRequestStatus::GAVE_UP, 3, "2026-12-15T17:55:50Z");

        $this->assertSame(MergeConflictNotification::REASON_RECREATE_UNANSWERED, $this->track(self::DEPENDABOT, $recreate));

        $item = $this->store->pendingActions[self::PR_URL];
        $this->assertSame(MergeConflictNotification::TYPE, $item->type());
        $this->assertSame(302, $item->pullRequestNumber);
        $this->assertSame("PR_kwDO302", $item->pullRequestNodeId);
        $this->assertSame(42, $item->installationId);
        $this->assertSame("#302 has merge conflicts that need manual resolution", $item->title);
        $this->assertStringContainsString("Dependabot never acknowledged the 3 `@dependabot recreate` requests", $item->message);
        $this->assertStringContainsString("with `main`", $item->message);

    }//end testUnansweredRecreateRequestsLogItem()


    /**
     * A recreate acknowledged over a day ago, on the same head commit, logs an item.
     *
     * @return void
     */
    public function testStalledRecreateLogsItem(): void
    {
        $recreate = new RecreateRequestStatus(RecreateRequestStatus::ACKNOWLEDGED, 1, "2026-12-13T11:25:41Z");

        $this->assertSame(MergeConflictNotification::REASON_RECREATE_STALLED, $this->track("depfu[bot]", $recreate));
        $this->assertStringContainsString("Depfu acknowledged the `@depfu recreate` request", $this->store->pendingActions[self::PR_URL]->message);

    }//end testStalledRecreateLogsItem()


    /**
     * A recreate acknowledged less than a day ago is left to the dependency bot.
     *
     * @return void
     */
    public function testRecentAcknowledgementLogsNothing(): void
    {
        $recreate = new RecreateRequestStatus(RecreateRequestStatus::ACKNOWLEDGED, 1, "2026-12-16T09:00:00Z");

        $this->assertNull($this->track(self::DEPENDABOT, $recreate));
        $this->assertSame([], $this->store->pendingActions);

    }//end testRecentAcknowledgementLogsNothing()


    /**
     * While a recreate request is in flight the item is withdrawn, e.g. once a new head commit conflicts again.
     *
     * @return void
     */
    public function testRecreateInFlightWithdrawsItem(): void
    {
        $this->track(self::DEPENDABOT, new RecreateRequestStatus(RecreateRequestStatus::GAVE_UP, 3, "2026-12-15T17:55:50Z"));

        foreach ([RecreateRequestStatus::NOT_REQUESTED, RecreateRequestStatus::WAITING, RecreateRequestStatus::UNACKNOWLEDGED] as $status) {
            $this->assertNull($this->track(self::DEPENDABOT, new RecreateRequestStatus($status, 0, null)), $status);
            $this->assertArrayNotHasKey(self::PR_URL, $this->store->pendingActions, $status);
        }

    }//end testRecreateInFlightWithdrawsItem()


    /**
     * Someone else's pull request always needs someone.
     *
     * @return void
     */
    public function testOtherAuthorLogsItem(): void
    {
        $this->assertSame(MergeConflictNotification::REASON_AUTHOR, $this->track("contributor", null));
        $this->assertStringContainsString("by @contributor has merge conflicts with `main`", $this->store->pendingActions[self::PR_URL]->message);

    }//end testOtherAuthorLogsItem()


    /**
     * Seeing the same pull request again updates its item instead of adding one.
     *
     * @return void
     */
    public function testSeenAgainUpdatesItem(): void
    {
        $this->track("contributor", null);
        $this->track("contributor", null);

        $this->assertCount(1, $this->store->pendingActions);
        $this->assertSame(1, $this->store->updates);

    }//end testSeenAgainUpdatesItem()


    /**
     * Resolving withdraws only the merge conflict item of that link.
     *
     * @return void
     */
    public function testResolveWithdrawsOnlyItsOwnType(): void
    {
        $this->track("contributor", null);
        $this->assertTrue($this->tracker->resolve("ApiBR", "sports-agenda-matches-worker", $this->pullRequest()));
        $this->assertSame([], $this->store->pendingActions);

        $runUrl = "https://github.com/o/r/actions/runs/1";
        $this->store->pendingActions[$runUrl] = new WorkflowRunApprovalNotification("o", "r", 1, $runUrl, "t", "m", null, null, null);
        $this->store->deleteUnreadPendingAction($runUrl, MergeConflictNotification::TYPE);
        $this->assertArrayHasKey($runUrl, $this->store->pendingActions);

    }//end testResolveWithdrawsOnlyItsOwnType()


    /**
     * A database failure is logged, not thrown.
     *
     * @return void
     */
    public function testDatabaseFailureIsNotThrown(): void
    {
        $this->store->databaseDown = true;

        $this->assertNull($this->track("contributor", null));
        $this->assertFalse($this->tracker->resolve("ApiBR", "sports-agenda-matches-worker", $this->pullRequest()));

    }//end testDatabaseFailureIsNotThrown()


}//end class
