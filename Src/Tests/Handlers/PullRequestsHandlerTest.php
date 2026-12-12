<?php

namespace GuiBranco\GStracciniBot\Handlers;

use GuiBranco\GStracciniBot\Tests\Handlers\PullRequestsHandlerTest;
use GuiBranco\Pancake\Response;

/**
 * Test-only override of the global doRequestGitHub() used by the Handlers namespace.
 * PHP falls back to the global function only when no same-namespaced one exists, so
 * this shadows the real (network-calling) implementation from Src/lib/github.php for
 * every call made from within GuiBranco\GStracciniBot\Handlers during these tests.
 */
function doRequestGitHub(string $token, string $url, mixed $data, string $method, string $accept = "application/vnd.github+json"): Response
{
    return PullRequestsHandlerTest::handleFakeRequest($url, $data, $method);
}

namespace GuiBranco\GStracciniBot\Tests\Handlers;

use GuiBranco\GStracciniBot\Handlers\PullRequestsHandler;
use GuiBranco\GStracciniBot\Library\ActionRequiredNotifier;
use GuiBranco\GStracciniBot\Library\BreakingChangeCommentBuilder;
use GuiBranco\GStracciniBot\Library\FeatureSettings;
use GuiBranco\GStracciniBot\Library\GitHubRequestException;
use GuiBranco\GStracciniBot\Library\PendingConfirmation;
use GuiBranco\GStracciniBot\Library\PendingConfirmationTracker;
use GuiBranco\GStracciniBot\Library\PullRequestNotification;
use GuiBranco\GStracciniBot\Library\ReviewEffortCommentBuilder;
use GuiBranco\GStracciniBot\Library\VersionBumpCommentBuilder;
use GuiBranco\GStracciniBot\Tests\Library\FakeGitHub;
use GuiBranco\GStracciniBot\Tests\Library\InMemoryNotificationStore;
use GuiBranco\GStracciniBot\Tests\Library\InMemoryPendingConfirmationStore;
use GuiBranco\Pancake\Response;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;

class PullRequestsHandlerTest extends TestCase
{
    /** @var array<string, Response> Maps a substring of a request URL to the fake response for it. */
    private static array $responses = [];

    /** @var array<int, array{url: string, data: mixed, method: string}> */
    private static array $requestLog = [];

    /**
     * Where the handler records the pending confirmations.
     *
     * @var InMemoryPendingConfirmationStore
     */
    private InMemoryPendingConfirmationStore $pendingConfirmations;

    /**
     * Where the handler logs the pending actions.
     *
     * @var InMemoryNotificationStore
     */
    private InMemoryNotificationStore $notifications;

    protected function setUp(): void
    {
        self::$responses = [];
        self::$requestLog = [];
        $this->pendingConfirmations = new InMemoryPendingConfirmationStore();
        $this->notifications = new InMemoryNotificationStore();
    }

    public static function handleFakeRequest(string $url, mixed $data, string $method): Response
    {
        self::$requestLog[] = ["url" => $url, "data" => $data, "method" => $method];

        // A key may be prefixed with "METHOD " to answer that method only.
        foreach (self::$responses as $urlSubstring => $response) {
            $parts = explode(" ", $urlSubstring, 2);
            if (count($parts) === 2 && $parts[0] !== $method) {
                continue;
            }
            if (strpos($url, end($parts)) !== false) {
                return $response;
            }
        }

        return Response::success("[]", $url, [], 200);
    }

    /**
     * Invokes the private PullRequestsHandler::checkVersionBump() method.
     *
     * @param array           $metadata           Metadata for the GitHub API requests.
     * @param object          $pullRequestUpdated The pull request as returned by the GitHub API.
     * @param FeatureSettings $settings           The feature settings.
     *
     * @return bool Whether the version bump decision is resolved.
     */
    private function invokeCheckVersionBump(array $metadata, object $pullRequestUpdated, FeatureSettings $settings): bool
    {
        $handler = new PullRequestsHandler($settings, new PendingConfirmationTracker($this->pendingConfirmations), null, new ActionRequiredNotifier($this->notifications));
        $method = (new ReflectionClass($handler))->getMethod("checkVersionBump");
        $method->setAccessible(true);

        return $method->invoke($handler, $metadata, $pullRequestUpdated);
    }

    private function buildMetadata(): array
    {
        $metadata                   = [
            "token" => "fake-token",
            "pullRequestUrl" => "repos/owner/repo/pulls/1",
            "commentsUrl" => "repos/owner/repo/issues/1/comments",
        ];
        $metadata['owner']          = 'owner';
        $metadata['repo']           = 'repo';
        $metadata['installationId'] = 7;

        return $metadata;
    }

    private function buildFeaturePullRequest(): object
    {
        $pullRequest              = (object) [
            "title" => "feat: add cool feature",
            "head" => (object) ["ref" => "feature/cool-thing"],
            "labels" => [],
        ];
        $pullRequest->number      = 1;
        $pullRequest->user        = new stdClass();
        $pullRequest->user->login = 'author';

        return $pullRequest;
    }

    public function testResolvedWhenNoneWasAlreadyDecided(): void
    {
        self::$responses["/commits"] = Response::success(
            json_encode([(object) ["commit" => (object) ["message" => "Add cool feature"]]]),
            "",
            [],
            200
        );

        $decidedComment = VersionBumpCommentBuilder::MARKER . "\n### Version bump needed\n\n" .
            VersionBumpCommentBuilder::COMPLETION_MARKER . "\n✅ No version bump applied.\n";
        self::$responses["/issues/1/comments"] = Response::success(
            json_encode([(object) ["body" => $decidedComment]]),
            "",
            [],
            200
        );

        $result = $this->invokeCheckVersionBump($this->buildMetadata(), $this->buildFeaturePullRequest(), new FixedFeatureSettings(true));

        $this->assertTrue($result, "A pull request whose comment already carries the completion marker must be treated as resolved.");

        foreach (self::$requestLog as $request) {
            if ($request["method"] === "POST") {
                $this->fail("No new version bump comment should be posted once the decision (none) was already applied.");
            }
        }
    }

    public function testStillPendingWhenNoDecisionMadeYet(): void
    {
        self::$responses["/commits"] = Response::success(
            json_encode([(object) ["commit" => (object) ["message" => "Add cool feature"]]]),
            "",
            [],
            200
        );
        self::$responses["/issues/1/comments"] = Response::success(json_encode([]), "", [], 200);

        $result = $this->invokeCheckVersionBump($this->buildMetadata(), $this->buildFeaturePullRequest(), new FixedFeatureSettings(true));

        $this->assertFalse($result, "Without a semver directive or a prior decision, the version bump must remain pending.");

        $postedComment = false;
        foreach (self::$requestLog as $request) {
            if ($request["method"] === "POST" && strpos($request["url"], "comments") !== false) {
                $postedComment = true;
                $this->assertStringContainsString(VersionBumpCommentBuilder::MARKER, $request["data"]["body"]);
            }
        }
        $this->assertTrue($postedComment, "The actionable decision comment should be posted when nothing has been decided yet.");
    }

    /**
     * A posted version bump decision comment is recorded as a pending confirmation.
     *
     * @return void
     */
    public function testPostedDecisionIsRecordedAsPendingConfirmation(): void
    {
        $created           = new stdClass();
        $created->id       = 555;
        $created->html_url = 'https://github.com/owner/repo/pull/1#issuecomment-555';
        $created->body     = '';
        self::$responses['/commits']                = new Response(true, json_encode([]), '', 200, '', []);
        self::$responses['POST /issues/1/comments'] = new Response(true, json_encode($created), '', 201, '', []);

        $this->invokeCheckVersionBump($this->buildMetadata(), $this->buildFeaturePullRequest(), new FixedFeatureSettings(true));

        $this->assertCount(1, $this->pendingConfirmations->recorded);
        $recorded = $this->pendingConfirmations->recorded[0];
        $this->assertSame(PendingConfirmation::KIND_VERSION_BUMP, $recorded->kind);
        $this->assertSame(555, $recorded->commentId);
        $this->assertSame(7, $recorded->installationId);
        $this->assertSame('author', $recorded->author);

    }//end testPostedDecisionIsRecordedAsPendingConfirmation()


    /**
     * A decision comment posted before the tracking existed is recorded when found.
     *
     * @return void
     */
    public function testExistingDecisionCommentIsBackfilled(): void
    {
        $existing                    = new stdClass();
        $existing->id                = 321;
        $existing->html_url          = 'u';
        $existing->body              = VersionBumpCommentBuilder::MARKER.PHP_EOL.'### Version bump needed';
        self::$responses['/commits'] = new Response(true, json_encode([]), '', 200, '', []);
        self::$responses['/issues/1/comments'] = new Response(true, json_encode([$existing]), '', 200, '', []);

        $result = $this->invokeCheckVersionBump($this->buildMetadata(), $this->buildFeaturePullRequest(), new FixedFeatureSettings(true));

        $this->assertFalse($result);
        $this->assertSame(['record version_bump 321'], $this->pendingConfirmations->calls);

    }//end testExistingDecisionCommentIsBackfilled()


    /**
     * A pushed `+semver` directive supersedes the pending decision.
     *
     * @return void
     */
    public function testSemverDirectiveSupersedesAPendingDecision(): void
    {
        $commit                  = new stdClass();
        $commit->commit          = new stdClass();
        $commit->commit->message = 'bump'.PHP_EOL.PHP_EOL.'+semver: minor';
        self::$responses['/commits'] = new Response(true, json_encode([$commit]), '', 200, '', []);

        $result = $this->invokeCheckVersionBump($this->buildMetadata(), $this->buildFeaturePullRequest(), new FixedFeatureSettings(true));

        $this->assertTrue($result);
        $this->assertSame(['resolveForPullRequest owner/repo#1 version_bump superseded'], $this->pendingConfirmations->calls);

    }//end testSemverDirectiveSupersedesAPendingDecision()


    /**
     * A feature pull request carrying the ids a pending action is logged with.
     *
     * @return object
     */
    private function buildPendingActionPullRequest(): object
    {
        $pullRequest              = $this->buildFeaturePullRequest();
        $pullRequest->id          = 99;
        $pullRequest->node_id     = 'PR_kwDO123';
        $pullRequest->html_url    = 'https://github.com/owner/repo/pull/1';

        return $pullRequest;

    }//end buildPendingActionPullRequest()


    /**
     * A posted version bump decision also logs a pending action for the pull request.
     *
     * @return void
     */
    public function testPostedDecisionCreatesPendingAction(): void
    {
        $created           = new stdClass();
        $created->id       = 555;
        $created->html_url = 'https://github.com/owner/repo/pull/1#issuecomment-555';
        $created->body     = '';
        self::$responses['/commits']                = new Response(true, json_encode([]), '', 200, '', []);
        self::$responses['POST /issues/1/comments'] = new Response(true, json_encode($created), '', 201, '', []);

        $result = $this->invokeCheckVersionBump($this->buildMetadata(), $this->buildPendingActionPullRequest(), new FixedFeatureSettings(true));

        $this->assertFalse($result);
        $this->assertCount(1, $this->notifications->pendingActions);
        $notification = array_values($this->notifications->pendingActions)[0];
        $this->assertSame(PullRequestNotification::TYPE_ACTION_REQUIRED, $notification->type);
        $this->assertSame(ActionRequiredNotifier::TITLE_VERSION_BUMP, $notification->title);
        $this->assertSame(99, $notification->pullRequestId);
        $this->assertSame(1, $notification->pullRequestNumber);
        $this->assertSame('PR_kwDO123', $notification->pullRequestNodeId);
        $this->assertSame(7, $notification->installationId);
        $this->assertStringContainsString('waiting on a version bump decision', $notification->message);

    }//end testPostedDecisionCreatesPendingAction()


    /**
     * A decision comment found waiting again logs no second pending action.
     *
     * @return void
     */
    public function testExistingDecisionDoesNotDuplicateThePendingAction(): void
    {
        $existing                      = new stdClass();
        $existing->id                  = 321;
        $existing->html_url            = 'u';
        $existing->body                = VersionBumpCommentBuilder::MARKER.PHP_EOL.'### Version bump needed';
        self::$responses['/commits']   = new Response(true, json_encode([]), '', 200, '', []);
        self::$responses['/issues/1/comments'] = new Response(true, json_encode([$existing]), '', 200, '', []);

        $pullRequest = $this->buildPendingActionPullRequest();
        $this->invokeCheckVersionBump($this->buildMetadata(), $pullRequest, new FixedFeatureSettings(true));
        $this->invokeCheckVersionBump($this->buildMetadata(), $pullRequest, new FixedFeatureSettings(true));

        $this->assertCount(1, $this->notifications->pendingActions);
        $this->assertCount(1, $this->notifications->unread);
        $this->assertSame(1, $this->notifications->updates);

    }//end testExistingDecisionDoesNotDuplicateThePendingAction()


    /**
     * A pushed `+semver` directive withdraws the pending action of the decision it supersedes.
     *
     * @return void
     */
    public function testSemverDirectiveWithdrawsThePendingAction(): void
    {
        $pullRequest = $this->buildPendingActionPullRequest();
        (new ActionRequiredNotifier($this->notifications))->notifyVersionBumpRequired('owner', 'repo', 7, $pullRequest);

        $commit                  = new stdClass();
        $commit->commit          = new stdClass();
        $commit->commit->message = 'bump'.PHP_EOL.PHP_EOL.'+semver: minor';
        self::$responses['/commits'] = new Response(true, json_encode([$commit]), '', 200, '', []);

        $result = $this->invokeCheckVersionBump($this->buildMetadata(), $pullRequest, new FixedFeatureSettings(true));

        $this->assertTrue($result);
        $this->assertSame([], $this->notifications->pendingActions);
        $this->assertSame([], $this->notifications->unread);

    }//end testSemverDirectiveWithdrawsThePendingAction()


    /**
     * A decision already applied withdraws the pending action logged for it.
     *
     * @return void
     */
    public function testCompletedDecisionWithdrawsThePendingAction(): void
    {
        $pullRequest = $this->buildPendingActionPullRequest();
        (new ActionRequiredNotifier($this->notifications))->notifyVersionBumpRequired('owner', 'repo', 7, $pullRequest);

        $decidedComment = VersionBumpCommentBuilder::MARKER . "\n### Version bump needed\n\n" .
            VersionBumpCommentBuilder::COMPLETION_MARKER . "\n✅ No version bump applied.\n";
        self::$responses['/commits'] = new Response(true, json_encode([]), '', 200, '', []);
        self::$responses['/issues/1/comments'] = new Response(true, json_encode([(object) ["body" => $decidedComment]]), '', 200, '', []);

        $result = $this->invokeCheckVersionBump($this->buildMetadata(), $pullRequest, new FixedFeatureSettings(true));

        $this->assertTrue($result);
        $this->assertSame([], $this->notifications->pendingActions);
        $this->assertSame([], $this->notifications->unread);

    }//end testCompletedDecisionWithdrawsThePendingAction()


    /**
     * Runs the private PullRequestsHandler::checkBreakingChanges() method.
     *
     * @param object          $pullRequestUpdated The pull request as returned by the GitHub API.
     * @param FeatureSettings $settings           The feature settings.
     *
     * @return void
     */
    private function checkBreakingChanges(object $pullRequestUpdated, FeatureSettings $settings): void
    {
        $handler = new PullRequestsHandler($settings, new PendingConfirmationTracker($this->pendingConfirmations));
        $method = (new ReflectionClass($handler))->getMethod("checkBreakingChanges");
        $method->setAccessible(true);

        $metadata = $this->buildMetadata();
        $metadata["labelsUrl"] = "repos/owner/repo/issues/1/labels";
        $method->invoke($handler, $metadata, $pullRequestUpdated);

    }//end checkBreakingChanges()


    /**
     * A pull request whose description answers the breaking change question.
     *
     * @param string   $yesMark The mark of the "Yes" box.
     * @param string   $noMark  The mark of the "No" box.
     * @param string[] $labels  The labels of the pull request.
     *
     * @return object
     */
    private function buildBreakingChangePullRequest(string $yesMark, string $noMark, array $labels): object
    {
        $pullRequest = $this->buildFeaturePullRequest();
        $pullRequest->title = "Drop the v1 API";
        $pullRequest->body = <<<MARKDOWN
            ## ☢️ Does this introduce a breaking change?
            <!-- If this introduces a breaking change, make sure to note it here -->
            - [{$yesMark}] Yes
            - [{$noMark}] No

            MARKDOWN;
        $pullRequest->labels = array_map(static fn (string $name): object => (object) ["name" => $name], $labels);
        $pullRequest->head->repo = (object) ["full_name" => "owner/repo"];

        $repository = new stdClass();
        $repository->id = 2;
        $repository->full_name = "owner/repo";
        $repository->owner = (object) ["id" => 1];
        $pullRequest->base = new stdClass();
        $pullRequest->base->ref = "main";
        $pullRequest->base->repo = $repository;

        return $pullRequest;

    }//end buildBreakingChangePullRequest()


    /**
     * The requests of a method, as "METHOD url".
     *
     * @param string $method The HTTP method.
     *
     * @return string[]
     */
    private function requestsOf(string $method): array
    {
        $requests = array_filter(self::$requestLog, static fn (array $request): bool => $request["method"] === $method);

        return array_values(array_map(static fn (array $request): string => "{$request["method"]} {$request["url"]}", $requests));

    }//end requestsOf()


    /**
     * "Yes" adds the plain label when the repository has no icon one.
     *
     * @return void
     */
    public function testBreakingChangeAddsThePlainLabel(): void
    {
        self::$responses["GET repos/owner/repo/labels/"] = new Response(false, "{}", "", 404, "", []);

        $this->checkBreakingChanges($this->buildBreakingChangePullRequest("x", " ", []), new FixedFeatureSettings(false));

        $this->assertSame(["POST repos/owner/repo/issues/1/labels"], $this->requestsOf("POST"));
        $this->assertSame(["labels" => ["breaking-changes"]], self::$requestLog[1]["data"]);
        $this->assertSame(["resolveForPullRequest owner/repo#1 breaking_change superseded"], $this->pendingConfirmations->calls);

    }//end testBreakingChangeAddsThePlainLabel()


    /**
     * "Yes" adds the icon label when the repository has it.
     *
     * @return void
     */
    public function testBreakingChangeUsesTheIconLabel(): void
    {
        $this->checkBreakingChanges($this->buildBreakingChangePullRequest("x", " ", []), new FixedFeatureSettings(false));

        $this->assertSame(["labels" => ["☢️ breaking-changes"]], self::$requestLog[1]["data"]);

    }//end testBreakingChangeUsesTheIconLabel()


    /**
     * Nothing is added when the pull request already has the label.
     *
     * @return void
     */
    public function testBreakingChangeKeepsAnExistingLabel(): void
    {
        $this->checkBreakingChanges($this->buildBreakingChangePullRequest("x", " ", ["☢️ Breaking-Changes"]), new FixedFeatureSettings(false));

        $this->assertSame([], $this->requestsOf("POST"));
        $this->assertSame([], $this->requestsOf("GET"));

    }//end testBreakingChangeKeepsAnExistingLabel()


    /**
     * "No" removes the label and closes a pending decision.
     *
     * @return void
     */
    public function testNoBreakingChangeRemovesTheLabel(): void
    {
        $this->checkBreakingChanges($this->buildBreakingChangePullRequest(" ", "x", ["breaking-changes", "🐛 bug"]), new FixedFeatureSettings(true));

        $this->assertSame(["DELETE repos/owner/repo/issues/1/labels/breaking-changes"], $this->requestsOf("DELETE"));
        $this->assertSame([], $this->requestsOf("POST"));
        $this->assertSame(["resolveForPullRequest owner/repo#1 breaking_change superseded"], $this->pendingConfirmations->calls);

    }//end testNoBreakingChangeRemovesTheLabel()


    /**
     * An unanswered question leaves the labels alone.
     *
     * @return void
     */
    public function testUnansweredBreakingChangeKeepsLabels(): void
    {
        $this->checkBreakingChanges($this->buildBreakingChangePullRequest(" ", " ", ["breaking-changes"]), new FixedFeatureSettings(true));

        $this->assertSame([], self::$requestLog);

    }//end testUnansweredBreakingChangeKeepsLabels()


    /**
     * With the version bump requested and GitVersion in use, the major bump is asked for and tracked.
     *
     * @return void
     */
    public function testBreakingChangeAsksForMajorBump(): void
    {
        $gitHub = new FakeGitHub();
        $gitHub->answer("repos/owner/repo/contents/GitVersion.yml?ref=", json_encode(["type" => "file", "sha" => "s", "content" => base64_encode("mode: Mainline\n")]));
        $created = new stdClass();
        $created->id = 900;
        $created->html_url = "u";
        $created->body = "";
        self::$responses["POST /issues/1/comments"] = new Response(true, json_encode($created), "", 201, "", []);

        $this->checkBreakingChanges($this->buildBreakingChangePullRequest("x", " ", ["breaking-changes"]), new FixedFeatureSettings(true));

        $posted = array_values(array_filter(self::$requestLog, static fn (array $request): bool => $request["method"] === "POST"));
        $this->assertCount(1, $posted);
        $this->assertStringContainsString(BreakingChangeCommentBuilder::MARKER, $posted[0]["data"]["body"]);
        $this->assertStringContainsString("+semver: major", $posted[0]["data"]["body"]);
        $this->assertSame(["record breaking_change 900"], $this->pendingConfirmations->calls);

    }//end testBreakingChangeAsksForMajorBump()


    /**
     * Without GitVersion or AppVeyor, nothing is asked.
     *
     * @return void
     */
    public function testBreakingChangeWithoutVersioning(): void
    {
        $gitHub = new FakeGitHub();

        $this->checkBreakingChanges($this->buildBreakingChangePullRequest("x", " ", ["breaking-changes"]), new FixedFeatureSettings(true));

        $this->assertCount(5, $gitHub->requests(), "Every GitVersion and AppVeyor file is looked up on the head branch.");
        $this->assertSame([], $this->requestsOf("POST"));
        $this->assertSame(["resolveForPullRequest owner/repo#1 breaking_change superseded"], $this->pendingConfirmations->calls);

    }//end testBreakingChangeWithoutVersioning()


    /**
     * Invokes the private PullRequestsHandler::isFromFork() method.
     *
     * @param object $pullRequestUpdated The pull request as returned by the GitHub API.
     *
     * @return bool Whether the pull request comes from a fork.
     */
    private function invokeIsFromFork(object $pullRequestUpdated): bool
    {
        $handler = new PullRequestsHandler();
        $method = (new ReflectionClass($handler))->getMethod("isFromFork");
        $method->setAccessible(true);

        return $method->invoke($handler, $pullRequestUpdated);
    }

    /**
     * Builds a repository object as returned by the GitHub API, or null when absent.
     *
     * @param string|null $fullName The repository full name (owner/name).
     *
     * @return object|null The repository object.
     */
    private function buildRepo(?string $fullName): ?object
    {
        if ($fullName === null) {
            return null;
        }

        return (object) ["full_name" => $fullName];
    }

    /**
     * Builds a pull request with the given head and base repositories.
     *
     * @param string|null $headRepo The head repository full name, null for a deleted fork.
     * @param string|null $baseRepo The base repository full name.
     *
     * @return object The pull request object.
     */
    private function buildPullRequestRepos(?string $headRepo, ?string $baseRepo): object
    {
        $pullRequest = new stdClass();
        $pullRequest->head = (object) ["repo" => $this->buildRepo($headRepo)];
        $pullRequest->base = (object) ["repo" => $this->buildRepo($baseRepo)];

        return $pullRequest;
    }

    /**
     * A pull request whose head lives in another repository comes from a fork.
     *
     * @return void
     */
    public function testIsFromForkWhenHeadRepoDiffers(): void
    {
        $this->assertTrue($this->invokeIsFromFork($this->buildPullRequestRepos("contributor/repo", "owner/repo")));
    }

    /**
     * A pull request whose fork was deleted (null head repository) still comes from a fork.
     *
     * @return void
     */
    public function testIsFromForkWhenForkWasDeleted(): void
    {
        $this->assertTrue($this->invokeIsFromFork($this->buildPullRequestRepos(null, "owner/repo")));
    }

    /**
     * A pull request between branches of the same repository (case-insensitive) is not from a fork.
     *
     * @return void
     */
    public function testIsNotFromForkWhenSameRepo(): void
    {
        $this->assertFalse($this->invokeIsFromFork($this->buildPullRequestRepos("Owner/Repo", "owner/repo")));
    }

    /**
     * Without a known base repository the pull request is not treated as coming from a fork.
     *
     * @return void
     */
    public function testIsNotFromForkWhenBaseRepoUnknown(): void
    {
        $this->assertFalse($this->invokeIsFromFork($this->buildPullRequestRepos("contributor/repo", null)));
    }

    /**
     * Requesting a version bump is opt-in: with the setting off for the repository and its
     * account, the decision is resolved without reading commits or posting a comment.
     *
     * @return void
     */
    public function testSkipsWhenVersionBumpDisabled(): void
    {
        $result = $this->invokeCheckVersionBump($this->buildMetadata(), $this->buildFeaturePullRequest(), new FixedFeatureSettings(false));

        $this->assertTrue($result, "A pull request of a repository that did not opt in must be treated as resolved.");
        $this->assertSame([], self::$requestLog, "No GitHub request should be made when the feature is disabled.");
        $this->assertSame(['resolveForPullRequest owner/repo#1 version_bump superseded'], $this->pendingConfirmations->calls, 'A decision still pending when the feature was turned off is no longer awaited.');

    }//end testSkipsWhenVersionBumpDisabled()


    /**
     * The repository and account ids of the base repository are the ones the settings are looked up with.
     *
     * @return void
     */
    public function testLooksUpBaseRepositoryAndOwner(): void
    {
        $settings = new FixedFeatureSettings(false);
        $handler = new PullRequestsHandler($settings);
        $method = (new ReflectionClass($handler))->getMethod("checkVersionBump");
        $method->setAccessible(true);

        $pullRequest = $this->buildFeaturePullRequest();
        $repo = new stdClass();
        $repo->id = 123;
        $repo->owner = (object) ["id" => 456];
        $pullRequest->base = (object) ["repo" => $repo];
        $method->invoke($handler, $this->buildMetadata(), $pullRequest);

        $this->assertSame(["456:123"], $settings->lookups);

    }//end testLooksUpBaseRepositoryAndOwner()


    public function testResolvedWhenSemverDirectiveAlreadyPresent(): void
    {
        self::$responses["/commits"] = Response::success(
            json_encode([(object) ["commit" => (object) ["message" => "Apply requested minor version bump\n\n+semver: minor"]]]),
            "",
            [],
            200
        );

        $result = $this->invokeCheckVersionBump($this->buildMetadata(), $this->buildFeaturePullRequest(), new FixedFeatureSettings(true));

        $this->assertTrue($result, "A commit carrying a +semver directive must resolve the decision without consulting comments.");

        foreach (self::$requestLog as $request) {
            $this->assertStringNotContainsString("comments", $request["url"], "Comments should not be looked up once a +semver directive is found.");
        }
    }

    /**
     * The bot's approval on a later page of reviews must still be found.
     *
     * @return void
     */
    public function testGetReviewsReadsAllPages(): void
    {
        $otherReviews = array_fill(0, 100, ["user" => ["login" => "some-review-bot[bot]"]]);
        self::$responses["/reviews?per_page=100&page=1"] = new Response(true, json_encode($otherReviews), "", 200, "", []);
        self::$responses["/reviews?per_page=100&page=2"] = new Response(true, json_encode([["user" => ["login" => "gstraccini[bot]"]]]), "", 200, "", []);

        $handler = new PullRequestsHandler(null, new PendingConfirmationTracker($this->pendingConfirmations));
        $method = (new ReflectionClass($handler))->getMethod("getReviews");
        $method->setAccessible(true);

        $reviews = $method->invoke($handler, ["token" => "fake-token", "reviewsUrl" => "repos/owner/repo/pulls/1/reviews"]);
        $logins = array_map(static fn ($review) => $review->user->login, $reviews);

        $this->assertCount(101, $logins);
        $this->assertContains("gstraccini[bot]", $logins);
    }

    /**
     * A page of reviews that can't be read must throw, not return a partial list.
     *
     * @return void
     */
    public function testGetReviewsThrowsOnError(): void
    {
        self::$responses["/reviews"] = new Response(false, null, "boom", 500, "", null);

        $handler = new PullRequestsHandler(null, new PendingConfirmationTracker($this->pendingConfirmations));
        $method = (new ReflectionClass($handler))->getMethod("getReviews");
        $method->setAccessible(true);

        $this->expectException(\RuntimeException::class);
        $method->invoke($handler, ["token" => "fake-token", "reviewsUrl" => "repos/owner/repo/pulls/1/reviews"]);
    }

    /**
     * Builds a review as returned by the GitHub API.
     *
     * @param string $login    The reviewer login.
     * @param string $state    The review state.
     * @param string $commitId The reviewed commit.
     *
     * @return object The review.
     */
    private static function review(string $login, string $state, string $commitId): object
    {
        $type = "User";
        if (str_ends_with($login, "[bot]") === true) {
            $type = "Bot";
        }

        return json_decode(json_encode(["user" => ["login" => $login, "type" => $type], "state" => $state, "commit_id" => $commitId]));
    }

    /**
     * Invokes isApprovedOnHead() with a collaborator list of the owner and the bot's user account.
     *
     * @param array $reviews The reviews.
     *
     * @return bool The result.
     */
    private function approvedOnHead(array $reviews): bool
    {
        $handler = new PullRequestsHandler(null, new PendingConfirmationTracker($this->pendingConfirmations));
        $method = (new ReflectionClass($handler))->getMethod("isApprovedOnHead");
        $method->setAccessible(true);

        return $method->invoke($handler, $reviews, ["gstraccini", "guibranco", "renovate[bot]"], "head", "contributor");
    }

    /**
     * One collaborator approving the head is enough, even when other collaborators never review.
     *
     * @return void
     */
    public function testApprovedOnHeadByOneCollaborator(): void
    {
        $reviews   = [];
        $reviews[] = self::review("gstraccini[bot]", "APPROVED", "head");
        $reviews[] = self::review("guibranco", "APPROVED", "head");
        $reviews[] = self::review("guibranco", "COMMENTED", "head");

        $this->assertTrue($this->approvedOnHead($reviews));
    }

    /**
     * Code pushed after the approval means the pull request needs triage again.
     *
     * @return void
     */
    public function testNotApprovedOnOlderCommit(): void
    {
        $this->assertFalse($this->approvedOnHead([self::review("guibranco", "APPROVED", "older")]));
    }

    /**
     * A later "changes requested" or a dismissed approval revokes the approval.
     *
     * @return void
     */
    public function testNotApprovedWhenRevoked(): void
    {
        $revoked   = [];
        $revoked[] = self::review("guibranco", "APPROVED", "head");
        $revoked[] = self::review("guibranco", "CHANGES_REQUESTED", "head");
        $this->assertFalse($this->approvedOnHead($revoked));

        $dismissed   = [];
        $dismissed[] = self::review("guibranco", "APPROVED", "head");
        $dismissed[] = self::review("guibranco", "DISMISSED", "head");
        $this->assertFalse($this->approvedOnHead($dismissed));
    }

    /**
     * Bots, even listed as collaborators, and non-collaborators don't triage a pull request.
     *
     * @return void
     */
    public function testNotApprovedByBotOrOutsider(): void
    {
        $this->assertFalse($this->approvedOnHead([self::review("renovate[bot]", "APPROVED", "head")]));
        $this->assertFalse($this->approvedOnHead([self::review("someone-else", "APPROVED", "head")]));
    }

    /**
     * The label is removed when the head is approved, and kept otherwise.
     *
     * @return void
     */
    public function testRemoveAwaitingTriageIfApproved(): void
    {
        self::$responses["DELETE /labels/"] = new Response(true, "[]", "", 200, "", []);
        $handler = new PullRequestsHandler(null, new PendingConfirmationTracker($this->pendingConfirmations));
        $method = (new ReflectionClass($handler))->getMethod("removeAwaitingTriageIfApproved");
        $method->setAccessible(true);

        $metadata                   = [];
        $metadata["token"]          = "fake-token";
        $metadata["pullRequestUrl"] = "repos/owner/repo/pulls/1";
        $metadata["labelsUrl"]      = "repos/owner/repo/issues/1/labels";
        $metadata["owner"]          = "owner";
        $metadata["repo"]           = "repo";
        $pullRequest = json_decode(json_encode(["number" => 1, "labels" => [["name" => "🚦 awaiting triage"]]]));

        $method->invoke($handler, $metadata, $pullRequest, false);
        $this->assertCount(0, self::$requestLog, "The label must stay until the head commit is approved.");

        $method->invoke($handler, $metadata, $pullRequest, true);
        $this->assertCount(1, self::$requestLog);
        $this->assertSame("DELETE", self::$requestLog[0]["method"]);
        $this->assertSame("repos/owner/repo/issues/1/labels/🚦%20awaiting%20triage", self::$requestLog[0]["url"]);
    }

    /**
     * Invokes the private PullRequestsHandler::applySizeLabel() method.
     *
     * @param string[] $currentLabels The labels the pull request has.
     * @param string   $label         The size label it should have.
     *
     * @return void
     */
    private function applySizeLabel(array $currentLabels, string $label): void
    {
        $labels = array_map(static fn ($name) => ["name" => $name], $currentLabels);
        $this->invokeHandler("applySizeLabel", $this->reviewEffortMetadata(), json_decode(json_encode(["number" => 1, "labels" => $labels])), $label);
    }

    /**
     * A pull request without a size label gets one.
     *
     * @return void
     */
    public function testApplySizeLabelAddsTheLabel(): void
    {
        $this->applySizeLabel(["🐛 bug"], "size/M");

        $this->assertCount(1, self::$requestLog);
        $this->assertSame("POST", self::$requestLog[0]["method"]);
        $this->assertSame("repos/owner/repo/issues/1/labels", self::$requestLog[0]["url"]);
        $this->assertSame(["labels" => ["size/M"]], self::$requestLog[0]["data"]);
    }

    /**
     * A pull request that grew gets its new size label, then loses the old one (slash encoded).
     *
     * @return void
     */
    public function testApplySizeLabelReplacesTheStaleLabel(): void
    {
        $this->applySizeLabel(["size/S"], "size/L");

        $this->assertCount(2, self::$requestLog);
        $this->assertSame("POST", self::$requestLog[0]["method"]);
        $this->assertSame(["labels" => ["size/L"]], self::$requestLog[0]["data"]);
        $this->assertSame("DELETE", self::$requestLog[1]["method"]);
        $this->assertSame("repos/owner/repo/issues/1/labels/size%2FS", self::$requestLog[1]["url"]);
    }

    /**
     * Nothing is sent when the pull request already has the right size label.
     *
     * @return void
     */
    public function testApplySizeLabelKeepsTheCurrentLabel(): void
    {
        $this->applySizeLabel(["size/M", "🐛 bug"], "size/M");

        $this->assertCount(0, self::$requestLog);
    }

    /**
     * A stale label someone already removed (404) is fine.
     *
     * @return void
     */
    public function testApplySizeLabelToleratesGoneLabel(): void
    {
        self::$responses["DELETE /labels/"] = new Response(false, "{}", "", 404, "", []);

        $this->applySizeLabel(["size/S"], "size/L");

        $this->assertCount(2, self::$requestLog);
    }

    /**
     * A refused label update fails the size check instead of reporting success.
     *
     * @return void
     */
    public function testApplySizeLabelThrowsWhenRefused(): void
    {
        self::$responses["POST /labels"] = new Response(false, "{}", "", 403, "", []);

        try {
            $this->applySizeLabel(["size/S"], "size/L");
            $this->fail("The refused add should throw.");
        } catch (GitHubRequestException $exception) {
            $this->assertSame("Could not add the size label size/L (HTTP 403)", $exception->getMessage());
        }

        // The stale label stays: a refused add never leaves the pull request without a size label.
        $this->assertCount(1, self::$requestLog);
    }

    /**
     * Metadata for the review effort requests.
     *
     * @return array<string, string>
     */
    private function reviewEffortMetadata(): array
    {
        $prefix = "repos/owner/repo/issues";
        return json_decode(sprintf('{"token":"fake-token","owner":"owner","repo":"repo","labelsUrl":"%1$s/1/labels","commentsUrl":"%1$s/1/comments","issuesUrl":"%1$s"}', $prefix), true);
    }

    /**
     * Invokes a private PullRequestsHandler method with the given arguments.
     *
     * @return void
     */
    private function invokeHandler(string $name, mixed ...$arguments): void
    {
        $handler = new PullRequestsHandler(null, new PendingConfirmationTracker($this->pendingConfirmations));
        $method = (new ReflectionClass($handler))->getMethod($name);
        $method->setAccessible(true);
        $method->invoke($handler, ...$arguments);
    }

    /**
     * A comment as the GitHub API returns it, with its absolute URL and author type ("Bot" or "User").
     *
     * @return array<string, mixed>
     */
    private static function apiComment(int $commentId, string $body, string $type): array
    {
        $url = "https://api.github.com/repos/owner/repo/issues/comments/{$commentId}";
        return json_decode(sprintf('{"id":%d,"url":"%s","body":%s,"user":{"type":"%s"}}', $commentId, $url, json_encode($body), $type), true);
    }

    /**
     * Without a review effort comment, the bot posts one.
     *
     * @return void
     */
    public function testUpsertCommentPostsWhenMissing(): void
    {
        $body = sprintf("%s\nnew", ReviewEffortCommentBuilder::MARKER);

        $this->invokeHandler("upsertComment", $this->reviewEffortMetadata(), ReviewEffortCommentBuilder::MARKER, $body);

        $this->assertCount(2, self::$requestLog);
        $this->assertSame("GET", self::$requestLog[0]["method"]);
        $this->assertSame("repos/owner/repo/issues/1/comments?per_page=100&page=1", self::$requestLog[0]["url"]);
        $this->assertSame("POST", self::$requestLog[1]["method"]);
        $this->assertSame("repos/owner/repo/issues/1/comments", self::$requestLog[1]["url"]);
        $this->assertSame(["body" => $body], self::$requestLog[1]["data"]);
    }

    /**
     * A changed estimate edits the bot's comment through the relative API path, not its absolute URL.
     *
     * @return void
     */
    public function testUpsertCommentEditsWithRelativePath(): void
    {
        $old = self::apiComment(7, sprintf("%s\nold", ReviewEffortCommentBuilder::MARKER), "Bot");
        self::$responses["GET /comments?per_page=100&page=1"] = new Response(true, json_encode([$old]), "", 200, "", []);
        $body = sprintf("%s\nnew", ReviewEffortCommentBuilder::MARKER);

        $this->invokeHandler("upsertComment", $this->reviewEffortMetadata(), ReviewEffortCommentBuilder::MARKER, $body);

        $this->assertCount(2, self::$requestLog);
        $this->assertSame("PATCH", self::$requestLog[1]["method"]);
        $this->assertSame("repos/owner/repo/issues/comments/7", self::$requestLog[1]["url"]);
        $this->assertSame(["body" => $body], self::$requestLog[1]["data"]);
    }

    /**
     * An unchanged comment is left alone.
     *
     * @return void
     */
    public function testUpsertCommentSkipsUnchangedBody(): void
    {
        $body = sprintf("%s\nsame", ReviewEffortCommentBuilder::MARKER);
        $same = self::apiComment(7, "{$body}\n", "Bot");
        self::$responses["GET /comments?per_page=100&page=1"] = new Response(true, json_encode([$same]), "", 200, "", []);

        $this->invokeHandler("upsertComment", $this->reviewEffortMetadata(), ReviewEffortCommentBuilder::MARKER, $body);

        $this->assertCount(1, self::$requestLog);
    }

    /**
     * A person's comment that quotes the marker is not the bot's comment.
     *
     * @return void
     */
    public function testUpsertCommentIgnoresPeoplesComments(): void
    {
        $quoted = self::apiComment(9, sprintf("%s\nquoted", ReviewEffortCommentBuilder::MARKER), "User");
        self::$responses["GET /comments?per_page=100&page=1"] = new Response(true, json_encode([$quoted]), "", 200, "", []);

        $this->invokeHandler("upsertComment", $this->reviewEffortMetadata(), ReviewEffortCommentBuilder::MARKER, sprintf("%s\nnew", ReviewEffortCommentBuilder::MARKER));

        $this->assertCount(2, self::$requestLog);
        $this->assertSame("POST", self::$requestLog[1]["method"]);
    }

    /**
     * The bot's comment is found past the first page of comments.
     *
     * @return void
     */
    public function testUpsertCommentFollowsPages(): void
    {
        $firstPage = [];
        for ($index = 1; $index <= 100; $index++) {
            $firstPage[] = self::apiComment($index, "chatter", "User");
        }

        $botComment = self::apiComment(150, sprintf("%s\nold", ReviewEffortCommentBuilder::MARKER), "Bot");
        self::$responses["GET /comments?per_page=100&page=1"] = new Response(true, json_encode($firstPage), "", 200, "", []);
        self::$responses["GET /comments?per_page=100&page=2"] = new Response(true, json_encode([$botComment]), "", 200, "", []);

        $this->invokeHandler("upsertComment", $this->reviewEffortMetadata(), ReviewEffortCommentBuilder::MARKER, sprintf("%s\nnew", ReviewEffortCommentBuilder::MARKER));

        $this->assertCount(3, self::$requestLog);
        $this->assertSame("repos/owner/repo/issues/1/comments?per_page=100&page=2", self::$requestLog[1]["url"]);
        $this->assertSame("PATCH", self::$requestLog[2]["method"]);
        $this->assertSame("repos/owner/repo/issues/comments/150", self::$requestLog[2]["url"]);
    }

    /**
     * A refused comment fails the check instead of reporting success.
     *
     * @return void
     */
    public function testUpsertCommentThrowsWhenRefused(): void
    {
        self::$responses["POST /comments"] = new Response(false, "{}", "", 403, "", []);

        $this->expectException(GitHubRequestException::class);
        $this->expectExceptionMessage("Could not post the comment");

        $this->invokeHandler("upsertComment", $this->reviewEffortMetadata(), ReviewEffortCommentBuilder::MARKER, ReviewEffortCommentBuilder::MARKER);
    }

    /**
     * Without icon labels in the repository: plain label added, stale one removed, comment posted.
     *
     * @return void
     */
    public function testPublishReviewEffortSwapsLabel(): void
    {
        self::$responses["GET /labels/"] = new Response(false, "{}", "", 404, "", []);
        $labels = array_map(static fn ($name) => ["name" => $name], ["size/M", "review-effort/light", "medium effort"]);
        $pullRequest = json_decode(json_encode(["number" => 1, "labels" => $labels]));

        $this->invokeHandler("publishReviewEffort", $this->reviewEffortMetadata(), $pullRequest, "heavy", ReviewEffortCommentBuilder::MARKER);

        $this->assertCount(5, self::$requestLog);
        $this->assertSame("repos/owner/repo/labels/%F0%9F%94%8D%20review-effort%2Fheavy", self::$requestLog[0]["url"]);
        $this->assertSame(["labels" => ["review-effort/heavy"]], self::$requestLog[1]["data"]);
        $this->assertSame("DELETE", self::$requestLog[2]["method"]);
        $this->assertSame("repos/owner/repo/issues/1/labels/review-effort%2Flight", self::$requestLog[2]["url"]);
        $this->assertSame("POST", self::$requestLog[4]["method"]);
        $this->assertSame("repos/owner/repo/issues/1/comments", self::$requestLog[4]["url"]);
    }

    /**
     * In a repository with the icon labels, publishing adds the label with its icon.
     *
     * @return void
     */
    public function testPublishReviewEffortUsesIconStyle(): void
    {
        $pullRequest = json_decode(json_encode(["number" => 1, "labels" => []]));

        $this->invokeHandler("publishReviewEffort", $this->reviewEffortMetadata(), $pullRequest, "heavy", ReviewEffortCommentBuilder::MARKER);

        $this->assertSame("GET", self::$requestLog[0]["method"]);
        $this->assertSame(["labels" => ["🔍 review-effort/heavy"]], self::$requestLog[1]["data"]);
    }

    /**
     * A pull request that already has its label, in either style, needs no label request.
     *
     * @return void
     */
    public function testPublishReviewEffortKeepsCurrentLabel(): void
    {
        $labels = array_map(static fn ($name) => ["name" => $name], ["🔍 review-effort/heavy"]);
        $pullRequest = json_decode(json_encode(["number" => 1, "labels" => $labels]));

        $this->invokeHandler("publishReviewEffort", $this->reviewEffortMetadata(), $pullRequest, "heavy", ReviewEffortCommentBuilder::MARKER);

        $this->assertCount(2, self::$requestLog);
        $this->assertSame("GET", self::$requestLog[0]["method"]);
        $this->assertStringContainsString("/comments?", self::$requestLog[0]["url"]);
    }
}

/**
 * Feature settings with a fixed answer instead of the database.
 */
class FixedFeatureSettings extends FeatureSettings
{
    /**
     * How a lookup is recorded: the account id, then the repository id.
     */
    public const LOOKUP_FORMAT = '%d:%d';

    /**
     * The lookups made, as "accountId:repositoryId".
     *
     * @var string[]
     */
    public array $lookups = [];

    /**
     * The answer of every lookup.
     *
     * @var boolean
     */
    private bool $enabled;


    /**
     * Sets the answer of every lookup.
     *
     * @param bool $enabled Whether the version bump decision is requested.
     */
    public function __construct(bool $enabled)
    {
        $this->enabled = $enabled;

    }//end __construct()


    /**
     * Returns the fixed answer.
     *
     * @param int $accountId    The account looked up.
     * @param int $repositoryId The repository looked up.
     *
     * @return bool The fixed answer.
     */
    public function isRequestVersionBumpEnabled(int $accountId, int $repositoryId): bool
    {
        $this->lookups[] = sprintf(self::LOOKUP_FORMAT, $accountId, $repositoryId);
        return $this->enabled;

    }//end isRequestVersionBumpEnabled()

}
