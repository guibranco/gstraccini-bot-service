<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\ActionRequiredNotifier;
use GuiBranco\GStracciniBot\Library\PullRequestNotification;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * How ActionRequiredNotifier logs the pending action of a pull request
 * waiting on a version bump decision, and withdraws it once decided.
 */
class ActionRequiredNotifierTest extends TestCase
{
    /**
     * Where the notifications go.
     *
     * @var InMemoryNotificationStore
     */
    private ?InMemoryNotificationStore $store = null;

    /**
     * The notifier under test.
     *
     * @var ActionRequiredNotifier
     */
    private ?ActionRequiredNotifier $notifier = null;


    /**
     * Sets up the notifier on an in-memory store.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->store    = new InMemoryNotificationStore();
        $this->notifier = new ActionRequiredNotifier($this->store);

    }//end setUp()


    /**
     * Builds a pull request as GitHub returns it.
     *
     * @param array<string, mixed> $fields The fields to override.
     *
     * @return stdClass
     */
    private function pullRequest(array $fields = []): stdClass
    {
        $pullRequest              = new stdClass();
        $pullRequest->id          = 99;
        $pullRequest->number      = 7;
        $pullRequest->node_id     = "PR_kwDO123";
        $pullRequest->html_url    = "https://github.com/owner/repo/pull/7";
        $pullRequest->title       = "feat: add cool feature";
        foreach ($fields as $name => $value) {
            $pullRequest->{$name} = $value;
        }

        return $pullRequest;

    }//end pullRequest()


    /**
     * A pull request waiting on a version bump gets a pending action naming it and the decision.
     *
     * @return void
     */
    public function testNotifiesAVersionBumpDecision(): void
    {
        $logged = $this->notifier->notifyVersionBumpRequired("owner", "repo", 5, $this->pullRequest());

        $this->assertTrue($logged);
        $this->assertCount(1, $this->store->pendingActions);
        $this->assertCount(1, $this->store->unread);

        $notification = array_values($this->store->pendingActions)[0];
        $this->assertSame("owner", $notification->owner);
        $this->assertSame("repo", $notification->repo);
        $this->assertSame(5, $notification->installationId);
        $this->assertSame(PullRequestNotification::TYPE_ACTION_REQUIRED, $notification->type);
        $this->assertSame(ActionRequiredNotifier::TITLE_VERSION_BUMP, $notification->title);
        $this->assertSame(99, $notification->pullRequestId);
        $this->assertSame(7, $notification->pullRequestNumber);
        $this->assertSame("PR_kwDO123", $notification->pullRequestNodeId);
        $this->assertSame("https://github.com/owner/repo/pull/7", $notification->url);
        $this->assertStringContainsString("\"feat: add cool feature\" (#7)", $notification->message);
        $this->assertStringContainsString("waiting on a version bump decision", $notification->message);

    }//end testNotifiesAVersionBumpDecision()


    /**
     * Waiting on the same decision again updates the pending action instead of duplicating it.
     *
     * @return void
     */
    public function testRepeatedDecisionUpdatesThePendingAction(): void
    {
        $this->notifier->notifyVersionBumpRequired("owner", "repo", 5, $this->pullRequest());
        $this->notifier->notifyVersionBumpRequired("owner", "repo", 5, $this->pullRequest());

        $this->assertCount(1, $this->store->pendingActions);
        $this->assertCount(1, $this->store->unread);
        $this->assertSame(1, $this->store->updates);

    }//end testRepeatedDecisionUpdatesThePendingAction()


    /**
     * Once the decision is made, its pending action is withdrawn with its notification.
     *
     * @return void
     */
    public function testWithdrawingRemovesThePendingAction(): void
    {
        $pullRequest = $this->pullRequest();
        $this->notifier->notifyVersionBumpRequired("owner", "repo", 5, $pullRequest);

        $withdrawn = $this->notifier->withdrawVersionBumpRequired("owner", "repo", $pullRequest);

        $this->assertTrue($withdrawn);
        $this->assertSame([], $this->store->pendingActions);
        $this->assertSame([], $this->store->unread);

    }//end testWithdrawingRemovesThePendingAction()


    /**
     * Withdrawing a decision that was never logged is a no-op, not an error.
     *
     * @return void
     */
    public function testWithdrawingNothingIsNotThrown(): void
    {
        $this->assertTrue($this->notifier->withdrawVersionBumpRequired("owner", "repo", $this->pullRequest()));
        $this->assertSame([], $this->store->pendingActions);

    }//end testWithdrawingNothingIsNotThrown()


    /**
     * Without an installation or a pull request node id, nothing can be logged or withdrawn.
     *
     * @return void
     */
    public function testSkipsWithoutAnInstallationOrNodeId(): void
    {
        $this->assertFalse($this->notifier->notifyVersionBumpRequired("owner", "repo", 0, $this->pullRequest()));
        $this->assertFalse($this->notifier->notifyVersionBumpRequired("owner", "repo", 5, $this->pullRequest(["node_id" => null])));
        $this->assertFalse($this->notifier->withdrawVersionBumpRequired("owner", "repo", $this->pullRequest(["node_id" => null])));
        $this->assertSame([], $this->store->pendingActions);
        $this->assertSame([], $this->store->unread);

    }//end testSkipsWithoutAnInstallationOrNodeId()


    /**
     * A database failure is reported as not logged, not thrown.
     *
     * @return void
     */
    public function testDatabaseFailureIsNotThrown(): void
    {
        $this->store->databaseDown = true;

        $this->assertFalse($this->notifier->notifyVersionBumpRequired("owner", "repo", 5, $this->pullRequest()));
        $this->assertFalse($this->notifier->withdrawVersionBumpRequired("owner", "repo", $this->pullRequest()));

    }//end testDatabaseFailureIsNotThrown()


}//end class
