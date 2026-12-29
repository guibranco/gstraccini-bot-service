<?php

namespace GuiBranco\GStracciniBot\Handlers;

use DateTimeImmutable;
use GuiBranco\GStracciniBot\Library\ActionRequiredNotifier;
use GuiBranco\GStracciniBot\Library\BranchUpdateGate;
use GuiBranco\GStracciniBot\Library\BreakingChangeCommentBuilder;
use GuiBranco\GStracciniBot\Library\BreakingChangeDetector;
use GuiBranco\GStracciniBot\Library\BreakingChangePlanner;
use GuiBranco\GStracciniBot\Library\DependencyFileLabelService;
use GuiBranco\GStracciniBot\Library\GitHubRequestException;
use GuiBranco\GStracciniBot\Library\FeatureSettings;
use GuiBranco\GStracciniBot\Library\LogContext;
use GuiBranco\GStracciniBot\Library\MarkdownGroupCheckboxValidator;
use GuiBranco\GStracciniBot\Library\MergeConflictTracker;
use GuiBranco\GStracciniBot\Library\NotificationStore;
use GuiBranco\GStracciniBot\Library\OwnerCredentials;
use GuiBranco\GStracciniBot\Library\OwnerTokenResolver;
use GuiBranco\GStracciniBot\Library\PendingConfirmation;
use GuiBranco\GStracciniBot\Library\PendingConfirmationTracker;
use GuiBranco\GStracciniBot\Library\PullRequestCodeScanner;
use GuiBranco\GStracciniBot\Library\PullRequestHeadWatcher;
use GuiBranco\GStracciniBot\Library\PullRequestSizeLabeler;
use GuiBranco\GStracciniBot\Library\RecreateRequestStatus;
use GuiBranco\GStracciniBot\Library\RecreateRequester;
use GuiBranco\GStracciniBot\Library\ReviewEffortCommentBuilder;
use GuiBranco\GStracciniBot\Library\ReviewEffortEstimator;
use GuiBranco\GStracciniBot\Library\ReviewEffortLevels;
use GuiBranco\GStracciniBot\Library\ReviewEffortReportBuilder;
use GuiBranco\GStracciniBot\Library\TrustedSenderMatch;
use GuiBranco\GStracciniBot\Library\TrustedSenders;
use GuiBranco\GStracciniBot\Library\VersionBumpAnalyzer;
use GuiBranco\GStracciniBot\Library\VersionBumpCommentBuilder;
use GuiBranco\Pancake\Response;
use RuntimeException;

define("ISSUES", "/issues/");
define("PULLS", "/pulls/");

/**
 * Handles pull request events shared by the HTTP webhook entry point
 * (Src/pullRequests.php) and the queue worker (Src/Workers/pullRequests.php).
 */
class PullRequestsHandler implements IHandler
{
    private const AWAITING_TRIAGE_LABEL = "🚦 awaiting triage";

    /** The label of a pull request whose description says it introduces a breaking change. */
    private const BREAKING_CHANGES_LABEL = "breaking-changes";

    /** The same label, for repositories whose labels were created with icons. */
    private const BREAKING_CHANGES_LABEL_WITH_ICON = "☢️ breaking-changes";

    /** The category every entry of this handler is logged under. */
    private const LOG_CATEGORY = "pull_requests";

    /**
     * The delivery the pull request being processed belongs to, sent as the
     * trace id of every entry so all the steps of one run are grouped.
     *
     * @var string|null
     */
    private ?string $traceId = null;

    /**
     * The `owner/name` of the repository of the pull request being processed.
     *
     * @var string
     */
    private string $repoSlug = "";

    /**
     * The number of the pull request being processed.
     *
     * @var integer
     */
    private int $prNumber = 0;

    /**
     * When the processing of the current pull request started, in seconds.
     *
     * @var float
     */
    private float $startedAt = 0.0;

    /**
     * Resolves the opt-in features (account and repository settings) of the repository.
     *
     * @var FeatureSettings
     */
    private FeatureSettings $featureSettings;

    /**
     * Records the comments waiting for the user's confirmation (version bump decision).
     *
     * @var PendingConfirmationTracker|null
     */
    private ?PendingConfirmationTracker $pendingConfirmations;

    /**
     * Logs the pending actions of the pull requests waiting on the user (version bump decision).
     *
     * @var ActionRequiredNotifier|null
     */
    private ?ActionRequiredNotifier $actionNotifier;

    /**
     * Finds the senders the users of an installation trusted (portal / website settings).
     *
     * @var TrustedSenders
     */
    private TrustedSenders $trustedSenders;

    /**
     * Keeps the pending actions of the pull requests whose conflicts need someone, created on first use.
     *
     * @var MergeConflictTracker|null
     */
    private ?MergeConflictTracker $mergeConflicts;

    /**
     * The diff of the pull request being processed, fetched once and shared by the checks that read it.
     *
     * @var Response|null
     */
    private ?Response $diffResponse = null;

    /**
     * The title and commit messages of the pull request being processed, fetched once and shared by the checks that read them.
     *
     * @var string[]|null
     */
    private ?array $commitMessages = null;


    /**
     * Sets up the handler.
     *
     * @param FeatureSettings|null            $featureSettings      Resolves the opt-in features; read from the database when null.
     * @param PendingConfirmationTracker|null $pendingConfirmations Tracks the pending confirmations (default: the database).
     * @param TrustedSenders|null             $trustedSenders       Finds the user-trusted senders; read from the database when null.
     * @param MergeConflictTracker|null       $mergeConflicts       Tracks merge conflicts (default: the database).
     * @param ActionRequiredNotifier|null     $actionNotifier Logs the pending actions (default: the database).
     *
     * @return void
     */
    public function __construct(?FeatureSettings $featureSettings = null, ?PendingConfirmationTracker $pendingConfirmations = null, ?TrustedSenders $trustedSenders = null, ?MergeConflictTracker $mergeConflicts = null, ?ActionRequiredNotifier $actionNotifier = null)
    {
        $this->mergeConflicts       = $mergeConflicts;
        $this->featureSettings      = ($featureSettings ?? new FeatureSettings());
        $this->pendingConfirmations = $pendingConfirmations;
        $this->trustedSenders       = ($trustedSenders ?? new TrustedSenders());
        $this->actionNotifier       = $actionNotifier;

    }//end __construct()


    /**
     * The tracker of pending confirmations, created on first use.
     *
     * @return PendingConfirmationTracker
     */
    private function pendingConfirmations(): PendingConfirmationTracker
    {
        $this->pendingConfirmations ??= new PendingConfirmationTracker();

        return $this->pendingConfirmations;

    }//end pendingConfirmations()


    /**
     * The notifier of the pending actions, created on first use.
     *
     * @return ActionRequiredNotifier
     */
    private function actionNotifier(): ActionRequiredNotifier
    {
        $this->actionNotifier ??= new ActionRequiredNotifier();

        return $this->actionNotifier;

    }//end actionNotifier()


    /**
     * The tracker of merge conflicts that need someone, created on first use.
     *
     * @return MergeConflictTracker
     */
    private function mergeConflicts(): MergeConflictTracker
    {
        $this->mergeConflicts ??= new MergeConflictTracker(new NotificationStore());

        return $this->mergeConflicts;

    }//end mergeConflicts()


    /**
     * Sends a step of the processing to LogStream, with the repository, the
     * pull request number and the delivery as trace id added to its context.
     *
     * @param string $level   The level: debug, info, notice, warning or error.
     * @param string $message The message template, its placeholders being the keys of the context.
     * @param array  $context The details of the step.
     *
     * @return void
     */
    private function trace(string $level, string $message, array $context): void
    {
        global $logStream;

        if ($logStream === null || method_exists($logStream, $level) === false) {
            return;
        }

        $values = array_merge(["repo" => $this->repoSlug, "pr" => $this->prNumber], $context);
        $logStream->{$level}($message, (new LogContext(...$values))->toArray(), self::LOG_CATEGORY, $this->traceId);

    }//end trace()


    /**
     * Logs the end of the processing of the pull request, with how its check run was left.
     *
     * @param string $outcome How the "pull request" check run was left.
     *
     * @return void
     */
    private function traceFinished(string $outcome): void
    {
        $elapsed = (int) round(((microtime(true) - $this->startedAt) * 1000));
        $this->trace('info', 'Finished processing pull request {repo}#{pr} — check run {outcome} in {elapsed_ms} ms', ["outcome" => $outcome, "elapsed_ms" => $elapsed]);

    }//end traceFinished()


    public function handleItem($pullRequest, $isRetry = false)
    {
        global $logStream;

        $this->traceId = ($pullRequest->DeliveryIdText ?? null);
        $this->repoSlug = "{$pullRequest->RepositoryOwner}/{$pullRequest->RepositoryName}";
        $this->prNumber = (int) $pullRequest->Number;
        if ($isRetry === false) {
            $this->startedAt = microtime(true);
        }

        if (!$isRetry) {
            $logStream?->info(
                'Processing pull request {repo}#{pr}',
                (new LogContext(repo: "{$pullRequest->RepositoryOwner}/{$pullRequest->RepositoryName}", pr: $pullRequest->Number, sender: $pullRequest->Sender))->toArray(),
                "pull_requests",
                $pullRequest->DeliveryIdText
            );
        }

        $config = loadConfig();
        $this->trace('debug', 'PR {repo}#{pr}: generating installation token', ["installation_id" => $pullRequest->InstallationId, "retry" => $isRetry]);
        $token = generateInstallationAccessToken((string) $pullRequest->InstallationId);
        $metadata = $this->createMetadata($token, $pullRequest, $config);
        $this->trace('debug', 'PR {repo}#{pr}: fetching pull request from GitHub', []);
        $pullRequestResponse = doRequestGitHub($metadata["token"], $metadata["pullRequestUrl"], null, "GET");
        try {
            $pullRequestResponse->ensureSuccessStatus();
        } catch (\Exception $e) {
            $logStream?->error(
                'Failed to fetch pull request {repo}#{pr}: {error}',
                (new LogContext(repo: "{$pullRequest->RepositoryOwner}/{$pullRequest->RepositoryName}", pr: $pullRequest->Number))->withError($e)->toArray(),
                "pull_requests",
                $pullRequest->DeliveryIdText
            );
            return;
        }
        $pullRequestUpdated = json_decode($pullRequestResponse->getBody());
        $fetched = [];
        $fetched["state"] = $pullRequestUpdated->state;
        $fetched["mergeable_state"] = ($pullRequestUpdated->mergeable_state ?? null);
        $fetched["mergeable"] = ($pullRequestUpdated->mergeable ?? null);
        $fetched["head_sha"] = ($pullRequestUpdated->head->sha ?? null);
        $fetched["head_ref"] = ($pullRequestUpdated->head->ref ?? null);
        $fetched["base_ref"] = ($pullRequestUpdated->base->ref ?? null);
        $fetched["draft"] = ($pullRequestUpdated->draft ?? null);
        $fetched["author"] = ($pullRequestUpdated->user->login ?? null);
        $this->trace('debug', 'PR {repo}#{pr} fetched: state {state}, mergeable_state {mergeable_state}, head {head_sha}', $fetched);
        $metadata["trustedSender"] = $this->findTrustedSender($pullRequest, $pullRequestUpdated, $config);

        if ($pullRequestUpdated->state === "closed") {
            $logStream?->info(
                'PR {repo}#{pr} is closed — cleaning up labels',
                (new LogContext(repo: "{$pullRequest->RepositoryOwner}/{$pullRequest->RepositoryName}", pr: $pullRequest->Number))->toArray(),
                "pull_requests",
                $pullRequest->DeliveryIdText
            );
            $this->removeIssueWipLabel($metadata, $pullRequest);
            $this->removeLabels($metadata, $pullRequestUpdated);
            $this->checkForOtherPullRequests($metadata, $pullRequest);
            removeUnreadActionsForPullRequest($pullRequestUpdated->node_id);
            $this->trace('debug', 'PR {repo}#{pr}: removed unread actions of the closed pull request', []);
            $this->pendingConfirmations()->cancelForClosedPullRequest(
                (string) $pullRequest->RepositoryOwner,
                (string) $pullRequest->RepositoryName,
                (int) $pullRequest->Number,
                (bool) ($pullRequestUpdated->merged ?? false)
            );

            if ($pullRequestUpdated->merged) {
                $this->trace('info', 'PR {repo}#{pr} was merged — recording recent activity', []);
                recordRecentActivity(
                    $pullRequest->RepositoryOwner,
                    $pullRequest->RepositoryName,
                    $pullRequest->InstallationId,
                    "merged_pr",
                    $pullRequestUpdated->title,
                    $pullRequestUpdated->html_url,
                    $pullRequestUpdated->id,
                    $pullRequestUpdated->number,
                    $pullRequestUpdated->node_id
                );
            }
        }

        if ($pullRequestUpdated->state != "open") {
            $logStream?->info(
                'PR {repo}#{pr} state is {state} — skipping',
                (new LogContext(repo: "{$pullRequest->RepositoryOwner}/{$pullRequest->RepositoryName}", pr: $pullRequest->Number, state: $pullRequestUpdated->state))->toArray(),
                "pull_requests",
                $pullRequest->DeliveryIdText
            );
            updatePullRequestClosedState($pullRequest->Sequence, $pullRequestUpdated->merged ?? false);

            return;
        }

        if ($isRetry === false && $pullRequestUpdated->mergeable_state === "unknown") {
            sleep(5);
            $logStream?->warning(
                'PR {repo}#{pr} has unknown mergeable state — retrying',
                (new LogContext(repo: "{$pullRequest->RepositoryOwner}/{$pullRequest->RepositoryName}", pr: $pullRequest->Number, sender: $pullRequest->Sender))->toArray(),
                "pull_requests",
                $pullRequest->DeliveryIdText
            );
            $this->handleItem($pullRequest, true);
            return;
        }

        $this->ensureForkCommitCheckRun($metadata, $pullRequest, $pullRequestUpdated);

        $existingCheckRun = findBotCheckRun($metadata, $pullRequestUpdated->head->sha, "pull request");
        $alreadyActionRequired = $existingCheckRun !== null && $existingCheckRun->conclusion === "action_required";
        $checkRunId = null;

        $existing = [];
        $existing["check_run_id"] = ($existingCheckRun->id ?? null);
        $existing["status"] = ($existingCheckRun->status ?? null);
        $existing["conclusion"] = ($existingCheckRun->conclusion ?? null);
        $existing["already_action_required"] = $alreadyActionRequired;
        $this->trace('debug', 'PR {repo}#{pr}: existing "pull request" check run {check_run_id} ({conclusion})', $existing);

        if (!$alreadyActionRequired) {
            $checkRunId = setCheckRunInProgress($metadata, $pullRequestUpdated->head->sha, "pull request", $existingCheckRun);
            $this->trace('debug', 'PR {repo}#{pr}: "pull request" check run {check_run_id} set in progress', ["check_run_id" => $checkRunId]);
        }

        try {
            $this->runChecks($pullRequest, $pullRequestUpdated, $metadata, $config, $existingCheckRun, $alreadyActionRequired, $checkRunId);
        } catch (\Throwable $e) {
            $this->trace('error', 'PR {repo}#{pr}: processing failed: {error}', ["error" => $e->getMessage(), "file" => $e->getFile(), "line" => $e->getLine(), "check_run_id" => $checkRunId]);
            // Only a check run this run started is failed; an existing action_required one keeps its state.
            if ($checkRunId !== null) {
                failCheckRunOnError($metadata, $checkRunId, "pull request", $e);
            }

            throw $e;
        }
    }


    /**
     * Runs the pull request checks once its check run is in progress, and completes the check run.
     * Split from handleItem() so any failure in here completes the check run as failed instead of
     * leaving it in progress.
     *
     * @param object       $pullRequest        The pull request item being processed.
     * @param object       $pullRequestUpdated The pull request as returned by the GitHub API.
     * @param array        $metadata           Metadata for the GitHub API requests.
     * @param object       $config             The bot configuration.
     * @param object|null  $existingCheckRun   The bot's existing check run for the head commit, if any.
     * @param boolean      $actionRequired     Whether the existing check run already requires action.
     * @param integer|null $checkRunId         The check run started for this run, if any.
     *
     * @return void
     */
    private function runChecks($pullRequest, $pullRequestUpdated, array $metadata, $config, ?object $existingCheckRun, bool $actionRequired, ?int $checkRunId): void
    {
        global $logStream;

        $this->diffResponse = null;
        $this->commitMessages = null;

        $this->trace('debug', 'PR {repo}#{pr}: step enable auto-merge', []);
        $this->enableAutoMerge($metadata, $pullRequest, $pullRequestUpdated, $config);
        $this->trace('debug', 'PR {repo}#{pr}: step add labels from linked issues', []);
        $this->addLabelsFromIssue($metadata, $pullRequest, $pullRequestUpdated);
        $this->trace('debug', 'PR {repo}#{pr}: step update branch', []);
        $this->updateBranch($metadata, $pullRequest, $pullRequestUpdated);

        $labelsToAdd = [];
        if (strtolower($pullRequestUpdated->user->type) === "bot") {
            $labelsToAdd[] = "🤖 bot";
        }

        $collabResponse = doRequestGitHub($metadata["token"], "{$metadata["collaboratorsUrl"]}?per_page=100", null, "GET");
        $collaboratorsLogins = array_column(json_decode($collabResponse->getBody()), "login");

        $reviews = $this->getReviews($metadata);
        $reviewsLogins = array_map(static fn ($review) => ($review->user->login ?? ""), $reviews);
        $approvedOnHead = $this->isApprovedOnHead($reviews, $collaboratorsLogins, $pullRequestUpdated->head->sha, $pullRequest->Sender);
        $iAmTheOwner = $metadata["ownerLogin"] !== null && in_array($metadata["ownerLogin"], $collaboratorsLogins, true);
        $this->trace('debug', 'PR {repo}#{pr}: step review and assign', ["collaborators_status" => $collabResponse->getStatusCode(), "owner_is_collaborator" => $iAmTheOwner]);
        $labelsToAdd = array_merge(
            $labelsToAdd,
            $this->reviewAndAssign($metadata, $pullRequest, $pullRequestUpdated, $config, $collaboratorsLogins, $reviewsLogins, $iAmTheOwner)
        );

        if ($approvedOnHead === true) {
            // A collaborator approved the current head: the pull request is triaged.
            $labelsToAdd = array_values(array_diff($labelsToAdd, [self::AWAITING_TRIAGE_LABEL]));
        }

        $this->trace('debug', 'PR {repo}#{pr}: step awaiting-triage cleanup', []);
        $this->removeAwaitingTriageIfApproved($metadata, $pullRequestUpdated, $approvedOnHead);

        if (empty($labelsToAdd) === false) {
            $body = ["labels" => $labelsToAdd];
            $response = doRequestGitHub($metadata["token"], $metadata["labelsUrl"], $body, "POST");
            $this->trace('info', 'PR {repo}#{pr}: added labels {labels} (HTTP {status})', ["labels" => implode(", ", $labelsToAdd), "status" => $response->getStatusCode()]);
        }

        if ($iAmTheOwner) {
            $this->trace('debug', 'PR {repo}#{pr}: step resolve conflicts', []);
            $this->resolveConflicts($metadata, $pullRequest, $pullRequestUpdated);
            $this->trace('debug', 'PR {repo}#{pr}: step comment to merge', []);
            $this->handleCommentToMerge($metadata, $pullRequest, $collaboratorsLogins);
        }

        if ($iAmTheOwner === false) {
            $this->trace('debug', 'PR {repo}#{pr}: owner {owner} is not a collaborator — skipping conflicts and merge comment', ["owner" => ($metadata["ownerLogin"] ?? "(no owner token)")]);
        }

        $this->trace('debug', 'PR {repo}#{pr}: step version bump', []);
        $versionBumpResolved = $this->checkVersionBump($metadata, $pullRequestUpdated);

        $this->trace('debug', 'PR {repo}#{pr}: step breaking changes', []);
        $this->checkBreakingChanges($metadata, $pullRequestUpdated);

        $this->trace('debug', 'PR {repo}#{pr}: step description check', []);
        $this->checkPullRequestDescription($metadata, $pullRequestUpdated, $pullRequest->Sender);
        $this->trace('debug', 'PR {repo}#{pr}: step content check', []);
        $this->checkPullRequestContent($metadata, $pullRequestUpdated);
        $this->trace('debug', 'PR {repo}#{pr}: step dependency changes check', []);
        $this->checkDependencyChanges($metadata, $pullRequestUpdated);
        $this->trace('debug', 'PR {repo}#{pr}: step size label', []);
        $this->checkPullRequestSize($metadata, $pullRequestUpdated);
        $this->trace('debug', 'PR {repo}#{pr}: step review effort', []);
        $this->checkReviewEffort($metadata, $pullRequestUpdated);

        if ($versionBumpResolved === true) {
            setCheckRunSucceeded($metadata, ($checkRunId ?? $existingCheckRun->id), "pull request");
            $this->traceFinished("success");
            return;
        }

        if ($actionRequired === true) {
            $logStream?->info(
                'Version bump decision pending on {repo}#{pr} — check run already action_required, skipping redundant update',
                (new LogContext(repo: "{$pullRequest->RepositoryOwner}/{$pullRequest->RepositoryName}", pr: $pullRequest->Number))->toArray(),
                "pull_requests",
                $pullRequest->DeliveryIdText
            );
            $this->traceFinished("action_required (unchanged)");
            return;
        }

        setCheckRunActionRequired(
            $metadata,
            $checkRunId,
            "pull request",
            "Waiting on a version bump decision. Check one of the boxes on the bot's comment to continue."
        );
        $logStream?->warning(
            'Version bump decision pending on {repo}#{pr} — "pull request" check run marked as action_required',
            (new LogContext(repo: "{$pullRequest->RepositoryOwner}/{$pullRequest->RepositoryName}", pr: $pullRequest->Number, checkRunId: $checkRunId))->toArray(),
            "pull_requests",
            $pullRequest->DeliveryIdText
        );
        $this->traceFinished("action_required");

    }//end runChecks()


    /**
     * Assigns the collaborators, approves as the bot, auto-approves for trusted submitters and requests reviewers.
     *
     * @param array   $metadata            Metadata for the GitHub API requests.
     * @param object  $pullRequest         The pull request item being processed.
     * @param object  $pullRequestUpdated  The pull request as returned by the GitHub API.
     * @param object  $config              The bot configuration.
     * @param array   $collaboratorsLogins The logins of the repository collaborators.
     * @param array   $reviewsLogins       The logins of the users who reviewed the pull request.
     * @param boolean $iAmTheOwner         Whether the bot owner is a collaborator of the repository.
     *
     * @return string[] The labels to add to the pull request.
     */
    private function reviewAndAssign(array $metadata, $pullRequest, $pullRequestUpdated, $config, array $collaboratorsLogins, array $reviewsLogins, bool $iAmTheOwner): array
    {
        $botLogin = "{$config->botName}[bot]";
        $botReviewed = in_array($botLogin, $reviewsLogins, true);
        $invokerReviewed = (count(array_intersect($reviewsLogins, $collaboratorsLogins)) > 0);
        $builtInReview = in_array($pullRequest->Sender, $config->pullRequests->autoReviewSubmitters, true);
        $trustedMatch = ($metadata["trustedSender"] ?? new TrustedSenderMatch(false, []));
        $userTrusted = $trustedMatch->trusted;
        $autoReview = ($builtInReview || $userTrusted);
        // A user-trusted sender gets the owner's approval only with the stored token of a user who trusted it,
        // never with another user's token nor with the service-wide fallback secret.
        $ownerTokenStored = (($metadata["ownerSource"] ?? null) === OwnerCredentials::SOURCE_DATABASE);
        $ownerTrusted = ($ownerTokenStored && $trustedMatch->isTrustedBy(($metadata["ownerLogin"] ?? null)));
        $ownerMayApprove = ($builtInReview || $ownerTrusted);
        $reviewState = [];
        $reviewState["collaborators"] = implode(", ", $collaboratorsLogins);
        $reviewState["reviewers"] = implode(", ", array_unique($reviewsLogins));
        $reviewState["bot_reviewed"] = $botReviewed;
        $reviewState["collaborator_reviewed"] = $invokerReviewed;
        $reviewState["auto_review_submitter"] = $autoReview;
        $reviewState["user_trusted_sender"] = $userTrusted;
        $reviewState["sender"] = $pullRequest->Sender;
        $this->trace('debug', 'PR {repo}#{pr}: review state — bot reviewed {bot_reviewed}, collaborator reviewed {collaborator_reviewed}', $reviewState);

        if ($pullRequestUpdated->assignee === null) {
            $response = doRequestGitHub($metadata["token"], $metadata["assigneesUrl"], ["assignees" => $collaboratorsLogins], "POST");
            $this->trace('info', 'PR {repo}#{pr}: assigned collaborators (HTTP {status})', ["assignees" => implode(", ", $collaboratorsLogins), "status" => $response->getStatusCode()]);
        }

        if ($botReviewed === false) {
            $response = doRequestGitHub($metadata["token"], $metadata["reviewsUrl"], ["event" => "APPROVE"], "POST");
            $this->trace('info', 'PR {repo}#{pr}: approved by the bot (HTTP {status})', ["status" => $response->getStatusCode()]);
        }

        if ($invokerReviewed === true) {
            $this->trace('debug', 'PR {repo}#{pr}: a collaborator already reviewed — no review request', []);
            return [];
        }

        $ownerApproved = false;
        if ($autoReview === true && $iAmTheOwner === true && $ownerMayApprove === true) {
            $bodyMsg = "Automatically approved by {$metadata["botNameMarkdown"]}";
            $response = doRequestGitHub($metadata["userToken"], $metadata["reviewsUrl"], ["event" => "APPROVE", "body" => $bodyMsg], "POST");
            $ownerApproved = ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300);
            $this->trace('info', 'PR {repo}#{pr}: auto-approved as owner for submitter {sender} (HTTP {status})', ["sender" => $pullRequest->Sender, "status" => $response->getStatusCode()]);
        }

        if ($builtInReview === true || $ownerApproved === true) {
            return [];
        }

        return $this->requestReviewers($metadata, $pullRequest->Sender, $collaboratorsLogins);

    }//end reviewAndAssign()


    /**
     * Requests the collaborators other than the sender as reviewers, and flags a sender who
     * is not a collaborator for triage.
     *
     * @param array  $metadata            Metadata for the GitHub API requests.
     * @param string $sender              The login of the pull request sender.
     * @param array  $collaboratorsLogins The logins of the repository collaborators.
     *
     * @return string[] The labels to add to the pull request.
     */
    private function requestReviewers(array $metadata, string $sender, array $collaboratorsLogins): array
    {
        $reviewers = array_values(array_diff($collaboratorsLogins, [$sender]));
        if (count($reviewers) > 0) {
            $response = doRequestGitHub($metadata["token"], $metadata["requestReviewUrl"], ["reviewers" => $reviewers], "POST");
            $this->trace('info', 'PR {repo}#{pr}: requested review from {reviewers} (HTTP {status})', ["reviewers" => implode(", ", $reviewers), "status" => $response->getStatusCode()]);
        }

        if (in_array($sender, $collaboratorsLogins, true) === true) {
            return [];
        }

        $this->trace('debug', 'PR {repo}#{pr}: sender {sender} is not a collaborator — flagging for triage', ["sender" => $sender]);
        return [self::AWAITING_TRIAGE_LABEL];

    }//end requestReviewers()


    /**
     * Analyzes a pull request for a version bump decision: if it looks like a feature
     * (via title, branch name, or labels) and no GitVersion `+semver` directive is
     * already present in its title or commits, an actionable comment is posted asking
     * the user to choose a minor bump, a major bump, or no bump at all.
     *
     * Opt-in: only runs when the "request version bump" setting is enabled for the
     * repository (repository_settings) or, when the repository doesn't set it, for the
     * account owning it (account_settings). Otherwise the decision counts as resolved,
     * which also releases a check run left action_required before the feature was turned off.
     *
     * @param array $metadata Metadata for the GitHub API request
     * @param object $pullRequestUpdated The updated pull request data
     * @return bool True if the decision is resolved (no action needed, or already handled),
     *              false if it's still pending user input.
     */
    private function checkVersionBump(array $metadata, object $pullRequestUpdated): bool
    {
        $repositoryId = (int) ($pullRequestUpdated->base->repo->id ?? 0);
        $accountId = (int) ($pullRequestUpdated->base->repo->owner->id ?? 0);
        if ($this->featureSettings->isRequestVersionBumpEnabled($accountId, $repositoryId) === false) {
            $this->trace('debug', 'PR {repo}#{pr}: version bump resolved — request version bump is not enabled for the repository or its account', ["repository_id" => $repositoryId, "account_id" => $accountId]);
            $this->supersedeVersionBumpDecision($metadata, $pullRequestUpdated);
            return true;
        }

        $analyzer = new VersionBumpAnalyzer();

        $messages = $this->commitMessages($metadata, $pullRequestUpdated);

        if ($analyzer->hasSemverDirective($messages)) {
            $this->trace('debug', 'PR {repo}#{pr}: version bump resolved — +semver directive found in {messages} title/commit messages', ["messages" => count($messages)]);
            $this->supersedeVersionBumpDecision($metadata, $pullRequestUpdated);
            return true;
        }

        $labels = array_column($pullRequestUpdated->labels ?? [], "name");
        if (!$analyzer->looksLikeFeature($pullRequestUpdated->title, $pullRequestUpdated->head->ref, $labels)) {
            $this->trace('debug', 'PR {repo}#{pr}: version bump resolved — does not look like a feature', ["title" => $pullRequestUpdated->title, "head_ref" => $pullRequestUpdated->head->ref]);
            $this->supersedeVersionBumpDecision($metadata, $pullRequestUpdated);
            return true;
        }

        // A "no version bump" decision never adds a +semver directive, so it wouldn't
        // otherwise be recognized as resolved on later events (e.g. the check run
        // getting flipped back to action_required). The completion marker is the
        // durable signal that the decision was already made.
        if ($this->findCommentByContent($metadata, $pullRequestUpdated, VersionBumpCommentBuilder::COMPLETION_MARKER)) {
            $this->trace('debug', 'PR {repo}#{pr}: version bump resolved — decision already recorded in a comment', []);
            $this->withdrawVersionBumpRequired($metadata, $pullRequestUpdated);
            return true;
        }

        $decisionComment = $this->findComment($metadata, VersionBumpCommentBuilder::MARKER);
        if ($decisionComment !== null) {
            $this->trace('debug', 'PR {repo}#{pr}: version bump decision comment already posted — waiting on the user', []);
            // Also records the decisions posted before pending confirmations were tracked.
            $this->recordVersionBumpDecision($metadata, $pullRequestUpdated, $decisionComment);
            return false;
        }

        $builder = new VersionBumpCommentBuilder();
        $body = $builder->build($pullRequestUpdated->title);
        $response = doRequestGitHub($metadata["token"], $metadata["commentsUrl"], ["body" => $body], "POST");
        if ($response->getStatusCode() >= 300) {
            $this->trace('warning', 'PR {repo}#{pr}: failed to post version bump decision comment (HTTP {status})', ["status" => $response->getStatusCode()]);
            $this->notifyVersionBumpRequired($metadata, $pullRequestUpdated);
            return false;
        }

        $this->trace('info', 'PR {repo}#{pr}: posted version bump decision comment (HTTP {status})', ["status" => $response->getStatusCode()]);
        $created = json_decode((string) $response->getBody());
        if (is_object($created) === false) {
            $created = null;
        }

        $this->recordVersionBumpDecision($metadata, $pullRequestUpdated, $created);

        return false;
    }

    /**
     * Records the version bump decision comment as a pending confirmation.
     *
     * @param array       $metadata           Metadata for the GitHub API request.
     * @param object      $pullRequestUpdated The pull request.
     * @param object|null $comment            The decision comment, as GitHub returns it.
     *
     * @return void
     */
    private function recordVersionBumpDecision(array $metadata, object $pullRequestUpdated, ?object $comment): void
    {
        $this->pendingConfirmations()->record(
            PendingConfirmation::KIND_VERSION_BUMP,
            (string) ($metadata["owner"] ?? ""),
            (string) ($metadata["repo"] ?? ""),
            (int) ($metadata["installationId"] ?? 0),
            (int) ($pullRequestUpdated->number ?? $this->prNumber),
            $comment,
            ($pullRequestUpdated->title ?? null),
            ($pullRequestUpdated->user->login ?? null)
        );
        if ($comment === null || str_contains((string) ($comment->body ?? ""), VersionBumpCommentBuilder::COMPLETION_MARKER) === false) {
            $this->notifyVersionBumpRequired($metadata, $pullRequestUpdated);
        }

    }//end recordVersionBumpDecision()


    /**
     * Resolves a pending version bump decision that no longer needs an answer
     * (a `+semver` directive was pushed, or the pull request no longer looks like a feature).
     *
     * @param array  $metadata           Metadata for the GitHub API request.
     * @param object $pullRequestUpdated The pull request.
     *
     * @return void
     */
    private function supersedeVersionBumpDecision(array $metadata, object $pullRequestUpdated): void
    {
        $this->pendingConfirmations()->supersede(
            (string) ($metadata["owner"] ?? ""),
            (string) ($metadata["repo"] ?? ""),
            (int) ($pullRequestUpdated->number ?? $this->prNumber),
            PendingConfirmation::KIND_VERSION_BUMP
        );
        $this->withdrawVersionBumpRequired($metadata, $pullRequestUpdated);

    }//end supersedeVersionBumpDecision()


    /**
     * Logs the pending action of the pull request waiting on a version bump decision,
     * so the outstanding action is visible outside the pull request.
     *
     * @param array  $metadata           Metadata for the GitHub API request.
     * @param object $pullRequestUpdated The pull request.
     *
     * @return void
     */
    private function notifyVersionBumpRequired(array $metadata, object $pullRequestUpdated): void
    {
        $this->actionNotifier()->notifyVersionBumpRequired(
            (string) ($metadata["owner"] ?? ""),
            (string) ($metadata["repo"] ?? ""),
            (int) ($metadata["installationId"] ?? 0),
            $pullRequestUpdated
        );

    }//end notifyVersionBumpRequired()


    /**
     * Withdraws the version bump pending action of a pull request whose decision
     * was made or is no longer needed.
     *
     * @param array  $metadata           Metadata for the GitHub API request.
     * @param object $pullRequestUpdated The pull request.
     *
     * @return void
     */
    private function withdrawVersionBumpRequired(array $metadata, object $pullRequestUpdated): void
    {
        $this->actionNotifier()->withdrawVersionBumpRequired(
            (string) ($metadata["owner"] ?? ""),
            (string) ($metadata["repo"] ?? ""),
            $pullRequestUpdated
        );

    }//end withdrawVersionBumpRequired()


    /**
     * The pull request title followed by its commit messages, fetched once per run.
     *
     * @param array  $metadata           Metadata for the GitHub API request.
     * @param object $pullRequestUpdated The pull request.
     *
     * @return string[]
     */
    private function commitMessages(array $metadata, object $pullRequestUpdated): array
    {
        if ($this->commitMessages !== null) {
            return $this->commitMessages;
        }

        $messages = [$pullRequestUpdated->title];
        $commitsResponse = doRequestGitHub($metadata["token"], $metadata["pullRequestUrl"] . "/commits", null, "GET");
        if ($commitsResponse->getStatusCode() < 300) {
            foreach (json_decode($commitsResponse->getBody()) as $commit) {
                $messages[] = $commit->commit->message;
            }
        }

        $this->commitMessages = $messages;

        return $messages;

    }//end commitMessages()


    /**
     * Handles the "breaking change" Yes/No group of the pull request description:
     * labels the pull request `breaking-changes` when "Yes" is ticked (and removes
     * the label when "No" is), then, when the repository versions with GitVersion
     * and/or AppVeyor and the major version isn't bumped yet, posts a comment
     * asking whether to bump it (applied by CommentsHandler once a box is ticked).
     *
     * The question is opt-in like the version bump decision (the "request version
     * bump" setting); the label is not. It never holds the pull request check.
     *
     * @param array  $metadata           Metadata for the GitHub API request.
     * @param object $pullRequestUpdated The pull request.
     *
     * @return void
     */
    private function checkBreakingChanges(array $metadata, object $pullRequestUpdated): void
    {
        $breaking = (new BreakingChangeDetector())->detect(($pullRequestUpdated->body ?? null));
        $this->trace('debug', 'PR {repo}#{pr}: breaking change in description: {breaking}', ["breaking" => var_export($breaking, true)]);

        if ($breaking === false) {
            $this->removeBreakingChangesLabel($metadata, $pullRequestUpdated);
        }

        if ($breaking === true) {
            $this->addBreakingChangesLabel($metadata, $pullRequestUpdated);
        }

        if ($breaking === true && $this->canAskForMajorBump($metadata, $pullRequestUpdated) === true) {
            $this->askForMajorBump($metadata, $pullRequestUpdated);
            return;
        }

        $this->supersedeBreakingChangeDecision($metadata, $pullRequestUpdated);

    }//end checkBreakingChanges()


    /**
     * Whether the major version bump of a breaking change can be asked for: the "request
     * version bump" setting is on, the pull request isn't from a fork (the bot can't push
     * there) and the question wasn't already answered.
     *
     * @param array  $metadata           Metadata for the GitHub API request.
     * @param object $pullRequestUpdated The pull request.
     *
     * @return boolean
     */
    private function canAskForMajorBump(array $metadata, object $pullRequestUpdated): bool
    {
        $repositoryId = (int) ($pullRequestUpdated->base->repo->id ?? 0);
        $accountId = (int) ($pullRequestUpdated->base->repo->owner->id ?? 0);
        $enabled = $this->featureSettings->isRequestVersionBumpEnabled($accountId, $repositoryId);
        $fromFork = $this->isFromFork($pullRequestUpdated);
        $this->trace('debug', 'PR {repo}#{pr}: breaking change — request version bump {enabled}, from a fork {fork}', ["enabled" => $enabled, "fork" => $fromFork]);
        if ($enabled === false || $fromFork === true) {
            return false;
        }

        return $this->findComment($metadata, BreakingChangeCommentBuilder::COMPLETION_MARKER) === null;

    }//end canAskForMajorBump()


    /**
     * Asks whether to bump the major version of a breaking change, when the repository
     * versions with GitVersion and/or AppVeyor and the major isn't bumped yet.
     *
     * @param array  $metadata           Metadata for the GitHub API request.
     * @param object $pullRequestUpdated The pull request.
     *
     * @return void
     */
    private function askForMajorBump(array $metadata, object $pullRequestUpdated): void
    {
        $plan = (new BreakingChangePlanner())->plan(
            $metadata,
            (string) $pullRequestUpdated->head->ref,
            (string) ($pullRequestUpdated->base->ref ?? ""),
            $this->commitMessages($metadata, $pullRequestUpdated)
        );
        $planContext = [];
        $planContext["gitversion"] = $plan->usesGitVersion;
        $planContext["major_directive"] = $plan->hasMajorDirective;
        $planContext["appveyor"] = ($plan->appVeyorPath ?? "none");
        $planContext["appveyor_to"] = $plan->appVeyorTo;
        $this->trace('debug', 'PR {repo}#{pr}: breaking change plan — GitVersion {gitversion}, AppVeyor {appveyor}', $planContext);

        if ($plan->isNeeded() === false) {
            $this->supersedeBreakingChangeDecision($metadata, $pullRequestUpdated);
            return;
        }

        $decisionComment = $this->findComment($metadata, BreakingChangeCommentBuilder::MARKER);
        if ($decisionComment !== null) {
            $this->trace('debug', 'PR {repo}#{pr}: breaking change decision comment already posted — waiting on the user', []);
            $this->recordBreakingChangeDecision($metadata, $pullRequestUpdated, $decisionComment);
            return;
        }

        $body = (new BreakingChangeCommentBuilder())->build((string) $pullRequestUpdated->title, $plan);
        $response = doRequestGitHub($metadata["token"], $metadata["commentsUrl"], ["body" => $body], "POST");
        $status = $response->getStatusCode();
        $this->trace('info', 'PR {repo}#{pr}: posted the breaking change decision comment (HTTP {status})', ["status" => $status]);
        $created = json_decode((string) $response->getBody());
        if ($status < 300 && is_object($created) === true) {
            $this->recordBreakingChangeDecision($metadata, $pullRequestUpdated, $created);
        }

    }//end askForMajorBump()


    /**
     * Adds the breaking changes label, in the style (with or without icon) the repository has it.
     *
     * @param array  $metadata           Metadata for the GitHub API request.
     * @param object $pullRequestUpdated The pull request.
     *
     * @return void
     */
    private function addBreakingChangesLabel(array $metadata, object $pullRequestUpdated): void
    {
        if ($this->breakingChangesLabelsOn($pullRequestUpdated) !== []) {
            return;
        }

        $label = self::BREAKING_CHANGES_LABEL;
        $iconLabelUrl = "repos/{$metadata["owner"]}/{$metadata["repo"]}/labels/" . rawurlencode(self::BREAKING_CHANGES_LABEL_WITH_ICON);
        if (doRequestGitHub($metadata["token"], $iconLabelUrl, null, "GET")->getStatusCode() === 200) {
            $label = self::BREAKING_CHANGES_LABEL_WITH_ICON;
        }

        $status = doRequestGitHub($metadata["token"], $metadata["labelsUrl"], ["labels" => [$label]], "POST")->getStatusCode();
        $level = ($status >= 200 && $status < 300) ? 'info' : 'warning';
        $this->trace($level, 'PR {repo}#{pr}: added label {label} (HTTP {status})', ["label" => $label, "status" => $status]);

    }//end addBreakingChangesLabel()


    /**
     * Removes the breaking changes label once the description says there is no breaking change.
     *
     * @param array  $metadata           Metadata for the GitHub API request.
     * @param object $pullRequestUpdated The pull request.
     *
     * @return void
     */
    private function removeBreakingChangesLabel(array $metadata, object $pullRequestUpdated): void
    {
        foreach ($this->breakingChangesLabelsOn($pullRequestUpdated) as $label) {
            $url = "{$metadata["labelsUrl"]}/" . rawurlencode($label);
            $status = doRequestGitHub($metadata["token"], $url, null, "DELETE")->getStatusCode();
            $this->trace('info', 'PR {repo}#{pr}: removed label {label} — no breaking change (HTTP {status})', ["label" => $label, "status" => $status]);
        }

    }//end removeBreakingChangesLabel()


    /**
     * The breaking changes labels the pull request has, with their exact names.
     *
     * @param object $pullRequestUpdated The pull request.
     *
     * @return string[]
     */
    private function breakingChangesLabelsOn(object $pullRequestUpdated): array
    {
        $wanted = [strtolower(self::BREAKING_CHANGES_LABEL), strtolower(self::BREAKING_CHANGES_LABEL_WITH_ICON)];
        $found = [];
        foreach (array_column(($pullRequestUpdated->labels ?? []), "name") as $name) {
            if (in_array(strtolower($name), $wanted, true) === true) {
                $found[] = $name;
            }
        }

        return $found;

    }//end breakingChangesLabelsOn()


    /**
     * Records the breaking change decision comment as a pending confirmation.
     *
     * @param array       $metadata           Metadata for the GitHub API request.
     * @param object      $pullRequestUpdated The pull request.
     * @param object|null $comment            The decision comment, as GitHub returns it.
     *
     * @return void
     */
    private function recordBreakingChangeDecision(array $metadata, object $pullRequestUpdated, ?object $comment): void
    {
        $this->pendingConfirmations()->record(
            PendingConfirmation::KIND_BREAKING_CHANGE,
            (string) ($metadata["owner"] ?? ""),
            (string) ($metadata["repo"] ?? ""),
            (int) ($metadata["installationId"] ?? 0),
            (int) ($pullRequestUpdated->number ?? $this->prNumber),
            $comment,
            ($pullRequestUpdated->title ?? null),
            ($pullRequestUpdated->user->login ?? null)
        );

    }//end recordBreakingChangeDecision()


    /**
     * Resolves a pending breaking change decision that no longer needs an answer
     * (the description no longer says "Yes", or the major version was bumped by hand).
     *
     * @param array  $metadata           Metadata for the GitHub API request.
     * @param object $pullRequestUpdated The pull request.
     *
     * @return void
     */
    private function supersedeBreakingChangeDecision(array $metadata, object $pullRequestUpdated): void
    {
        $this->pendingConfirmations()->supersede(
            (string) ($metadata["owner"] ?? ""),
            (string) ($metadata["repo"] ?? ""),
            (int) ($pullRequestUpdated->number ?? $this->prNumber),
            PendingConfirmation::KIND_BREAKING_CHANGE
        );

    }//end supersedeBreakingChangeDecision()


    /**
     * Removes the 'awaiting triage' label once a collaborator has approved the current head commit,
     * i.e. approved and no code was pushed after that approval.
     *
     * @param array   $metadata           Metadata for the GitHub API requests.
     * @param object  $pullRequestUpdated The pull request as returned by the GitHub API.
     * @param boolean $approvedOnHead     Whether a collaborator approved the current head commit.
     *
     * @return void
     */
    private function removeAwaitingTriageIfApproved(array $metadata, $pullRequestUpdated, bool $approvedOnHead): void
    {
        global $logStream;

        $currentLabels = array_column($pullRequestUpdated->labels, "name");
        if (in_array(self::AWAITING_TRIAGE_LABEL, $currentLabels, true) === false) {
            $this->trace('debug', 'PR {repo}#{pr}: awaiting triage — label not present, nothing to do', []);
            return;
        }

        if ($approvedOnHead === false) {
            $this->trace('debug', 'PR {repo}#{pr}: awaiting triage — no collaborator approval on the head commit, keeping label', []);
            return;
        }

        $labelToRemove = str_replace(" ", "%20", self::AWAITING_TRIAGE_LABEL);
        $url = "{$metadata["labelsUrl"]}/{$labelToRemove}";
        $response = doRequestGitHub($metadata["token"], $url, null, "DELETE");

        if ($response->getStatusCode() < 300) {
            $logStream?->info(
                'Awaiting triage label removed from {repo}#{pr} — a collaborator approved the head commit',
                (new LogContext(repo: "{$metadata['owner']}/{$metadata['repo']}", pr: $pullRequestUpdated->number))->toArray(),
                "pull_requests"
            );
            return;
        }

        $logStream?->error(
            'Failed to remove the awaiting triage label from {repo}#{pr} (HTTP {status})',
            (new LogContext(repo: "{$metadata['owner']}/{$metadata['repo']}", pr: $pullRequestUpdated->number, status: $response->getStatusCode(), body: $response->getBody()))->toArray(),
            "pull_requests"
        );

    }//end removeAwaitingTriageIfApproved()


    /**
     * Whether a collaborator other than the sender has approved the current head commit.
     * Each reviewer's latest approving or blocking review counts (comments don't change it); bots never
     * count, a dismissed approval or a later "changes requested" doesn't count, and neither does an
     * approval of an older commit, since code was pushed after it.
     *
     * @param array  $reviews             The pull request reviews, oldest first.
     * @param array  $collaboratorsLogins The logins of the repository collaborators.
     * @param string $headSha             The SHA of the pull request head commit.
     * @param string $sender              The login of the pull request sender.
     *
     * @return bool True when the head commit is approved by a collaborator.
     */
    private function isApprovedOnHead(array $reviews, array $collaboratorsLogins, string $headSha, string $sender): bool
    {
        $latestByReviewer = [];
        foreach ($reviews as $review) {
            $state = ($review->state ?? "");
            if ($this->isTriageReviewer($review, $collaboratorsLogins, $sender) === true
                && in_array($state, ["APPROVED", "CHANGES_REQUESTED", "DISMISSED"], true) === true
            ) {
                $latestByReviewer[$review->user->login] = $review;
            }
        }

        foreach ($latestByReviewer as $review) {
            if ($review->state === "APPROVED" && ($review->commit_id ?? null) === $headSha) {
                return true;
            }
        }

        return false;

    }//end isApprovedOnHead()


    /**
     * Whether a review's author can triage the pull request: a human collaborator other than the sender.
     *
     * @param object $review              The review.
     * @param array  $collaboratorsLogins The logins of the repository collaborators.
     * @param string $sender              The login of the pull request sender.
     *
     * @return bool True when the reviewer can triage the pull request.
     */
    private function isTriageReviewer(object $review, array $collaboratorsLogins, string $sender): bool
    {
        $login = ($review->user->login ?? "");
        if ($login === "" || $login === $sender || str_ends_with($login, "[bot]") === true) {
            return false;
        }

        if (strtolower(($review->user->type ?? "")) === "bot") {
            return false;
        }

        return in_array($login, $collaboratorsLogins, true);

    }//end isTriageReviewer()


    /**
     * Whether the pull request's head branch lives in another repository (a fork).
     * A deleted fork leaves `head.repo` null, which still counts as a fork.
     *
     * @param object $pullRequestUpdated The pull request as returned by the GitHub API.
     *
     * @return bool True when the head commit was pushed to a repository other than the base one.
     */
    private function isFromFork(object $pullRequestUpdated): bool
    {
        $baseRepo = $pullRequestUpdated->base->repo->full_name ?? null;
        $headRepo = $pullRequestUpdated->head->repo->full_name ?? null;

        if ($baseRepo === null) {
            return false;
        }

        return $headRepo === null || strcasecmp($headRepo, $baseRepo) !== 0;
    }

    /**
     * Creates the "Commit" check run for the head commit of a pull request opened from a fork.
     *
     * Commits pushed to a fork never raise a `push` webhook on the base repository (the app isn't
     * installed on the fork), so the pushes worker never creates the "Commit" check run for them and
     * a branch protection rule requiring it would block the pull request forever. GitHub copies the
     * fork's head commit into the base repository (`refs/pull/{number}/head`), so the check run is
     * created there, against the head SHA, exactly as the pushes worker does for local branches.
     *
     * Failures are logged and swallowed so they never abort the pull request processing.
     *
     * @param array  $metadata           Metadata for the GitHub API requests (base repository).
     * @param object $pullRequest        The pull request item being processed.
     * @param object $pullRequestUpdated The pull request as returned by the GitHub API.
     *
     * @return void
     */
    private function ensureForkCommitCheckRun(array $metadata, $pullRequest, $pullRequestUpdated): void
    {
        if (!$this->isFromFork($pullRequestUpdated)) {
            return;
        }

        $headSha = $pullRequestUpdated->head->sha;
        $context = [
            "head_repo" => ($pullRequestUpdated->head->repo->full_name ?? "(deleted fork)"),
            "commit" => $headSha,
        ];

        if (findBotCheckRun($metadata, $headSha, "commit") !== null) {
            $this->trace('debug', 'PR {repo}#{pr}: fork head commit {commit} already has a "commit" check run', $context);
            return;
        }

        $config = loadConfig();
        $commitMetadata = $metadata;
        $commitMetadata["dashboardUrl"] = $config->dashboardUrl .
            "commits/?owner=" . $pullRequest->RepositoryOwner .
            "&repo=" . $pullRequest->RepositoryName .
            "&ref=" . urlencode("refs/pull/{$pullRequestUpdated->number}/head");

        $checkRunId = null;
        try {
            $checkRunId = setCheckRunInProgress($commitMetadata, $headSha, "commit");
            setCheckRunSucceeded($commitMetadata, $checkRunId, "commit");
            $this->trace('info', 'PR {repo}#{pr}: created "commit" check run for fork head commit {commit} from {head_repo}', $context);
        } catch (\Throwable $e) {
            $context["error"] = $e->getMessage();
            $this->trace('warning', 'PR {repo}#{pr}: could not create "commit" check run for fork head commit {commit}: {error}', $context);
            if ($checkRunId !== null) {
                failCheckRunOnError($commitMetadata, $checkRunId, "commit", $e);
            }
        }
    }

    /**
     * Finds the users of the pull request's installation who added its author to their trusted senders, by the
     * author's GitHub account id. The built-in senders of the config are not looked up: they are trusted for everyone.
     *
     * @param object $pullRequest        The pull request item being processed.
     * @param object $pullRequestUpdated The pull request as returned by the GitHub API.
     * @param object $config             The bot configuration.
     *
     * @return TrustedSenderMatch
     */
    private function findTrustedSender($pullRequest, $pullRequestUpdated, $config): TrustedSenderMatch
    {
        $sender = (string) $pullRequest->Sender;
        if ($this->trustedSenders->contains($sender, $this->trustedSenders->builtIn($config)) === true) {
            return new TrustedSenderMatch(false, []);
        }

        $senderId = (int) ($pullRequestUpdated->user->id ?? 0);
        $match = $this->trustedSenders->findOnInstallation((int) $pullRequest->InstallationId, $senderId);
        if ($match->trusted === true) {
            $context = ["sender" => $sender, "sender_id" => $senderId, "trusted_by" => implode(", ", $match->trustedBy)];
            $this->trace('info', 'PR {repo}#{pr}: sender {sender} is a trusted sender of {trusted_by}', $context);
        }

        return $match;

    }//end findTrustedSender()


    /**
     * Creates metadata required for performing GitHub API requests.
     *
     * @param string $token The GitHub API token.
     * @param object $pullRequest The pull request object containing details such as RepositoryOwner, RepositoryName, and Number.
     * @param object $config The configuration object containing settings like botName and dashboardUrl.
     *
     * @return array An associative array with API endpoints and tokens for further requests.
     */
    private function createMetadata($token, $pullRequest, $config)
    {
        $owner = (new OwnerTokenResolver(null, null, null))->resolve((int) $pullRequest->InstallationId, (string) $pullRequest->RepositoryOwner);
        $this->trace('debug', 'PR {repo}#{pr}: owner token {source}', ["source" => ($owner?->source ?? "not available"), "owner" => $owner?->login]);

        $prQueryString =
            "pull-requests/?owner=" . $pullRequest->RepositoryOwner .
            "&repo=" . $pullRequest->RepositoryName .
            "&pullRequest=" . $pullRequest->Number;
        $repoPrefix = "repos/" . $pullRequest->RepositoryOwner . "/" . $pullRequest->RepositoryName;

        $metadata = array(
            "token" => $token,
            "userToken" => $owner?->token,
            "ownerLogin" => $owner?->login,
            "ownerSource" => $owner?->source,
            "mergeComment" => "@depfu merge",
            "commentsUrl" => $repoPrefix . ISSUES . $pullRequest->Number . "/comments",
            "pullRequestUrl" => $repoPrefix . PULLS . $pullRequest->Number,
            "pullRequestsUrl" => $repoPrefix . "/pulls",
            "reviewsUrl" => $repoPrefix . PULLS . $pullRequest->Number . "/reviews",
            "assigneesUrl" => $repoPrefix . ISSUES . $pullRequest->Number . "/assignees",
            "collaboratorsUrl" => $repoPrefix . "/collaborators",
            "requestReviewUrl" => $repoPrefix . PULLS . $pullRequest->Number . "/requested_reviewers",
            "checkRunUrl" => $repoPrefix . "/check-runs",
            "issuesUrl" => $repoPrefix . "/issues",
            "labelsUrl" => $repoPrefix . ISSUES . $pullRequest->Number . "/labels",
            "compareUrl" => $repoPrefix . "/compare/",
            "botNameMarkdown" => "[" . $config->botName . "\[bot\]](https://github.com/apps/" . $config->botName . ")",
            "dashboardUrl" => $config->dashboardUrl . $prQueryString,
            "owner" => $pullRequest->RepositoryOwner,
            "repo" => $pullRequest->RepositoryName,
        );

        $metadata["installationId"] = (int) $pullRequest->InstallationId;

        return $metadata;
    }

    /**
     * Retrieves the pull request template content from the repository
     * Looks for PR template files in the current repository and the
     * .github community health repository
     * Follows GitHub's template resolution rules with case-insensitive matching.
     *
     * @param array $metadata An associative array containing metadata about the pull request.
     *                       Must include 'owner', 'repo', and 'token' keys for API access.
     *
     * @return string|null The content of the pull request template if found, null otherwise.
     */
    private function getPullRequestTemplate($metadata)
    {
        $fileNames = [
            'pull_request_template.md',
            'PULL_REQUEST_TEMPLATE.md',
            'Pull_Request_Template.md'
        ];

        $directories = [
            '',                                   // Root level
            'docs/',                              // docs/ directory
            '.github/',                           // .github directory
            '.github/PULL_REQUEST_TEMPLATE/'      // PR template directory
        ];

        $allPaths = [];
        foreach ($directories as $dir) {
            foreach ($fileNames as $fileName) {
                $allPaths[] = $dir . $fileName;
            }
        }

        $template = $this->searchTemplateInRepository($metadata, $metadata['repo'], $allPaths);
        if ($template !== null) {
            return $template;
        }

        $template = $this->searchTemplateInRepository($metadata, '.github', $allPaths);
        if ($template !== null) {
            return $template;
        }

        return null;
    }

    /**
     * Helper function to search for template in a specific repository
     *
     * @param array $metadata Metadata for the GitHub API request, containing 'owner', 'token', etc.
     * @param string $repoName The name of the repository to search in
     * @param array $paths List of possible template file paths to check in the repository. Each entry should be a relative path from the repository root.
     * @return string|null The decoded template content if found, null otherwise.
     */
    private function searchTemplateInRepository($metadata, $repoName, $paths)
    {
        foreach ($paths as $path) {
            try {
                $url = "/repos/{$metadata['owner']}/{$repoName}/contents/{$path}";
                $response = doRequestGitHub($metadata["token"], $url, null, "GET");
                if ($response !== false) {
                    $fileData = json_decode($response->getBody(), true);
                    if (isset($fileData['content']) &&
                        $fileData['encoding'] === 'base64') {
                        return base64_decode($fileData['content']);
                    }
                }
            } catch (\Exception $e) {
                continue;
            }
        }

        return null;
    }

    /**
     * Updates the pull request description and optionally adds a comment
     * Handles both template application and default message scenarios
     *
     * @param array  $metadata Metadata for the GitHub API request
     * @param string $content The content to set as the pull request description
     */
    private function updatePullRequestDescription($metadata, $content)
    {
        $response = doRequestGitHub(
            $metadata["token"],
            $metadata["pullRequestUrl"],
            array("body" => $content),
            "PATCH"
        );
        $this->trace('info', 'PR {repo}#{pr}: description updated ({length} chars, HTTP {status})', ["length" => strlen($content), "status" => $response->getStatusCode()]);

        if (strpos($content, 'Please provide a description') !== false) {
            $comment = array("body" => $content);
            $response = doRequestGitHub($metadata["token"], $metadata["commentsUrl"], $comment, "POST");
            $this->trace('info', 'PR {repo}#{pr}: posted comment asking for a description (HTTP {status})', ["status" => $response->getStatusCode()]);
        }
    }

    /**
     * Checks the pull request description for compliance with the required standards.
     * @return void
     * If the description is missing or too short, it applies
     * a template or default message.
     * Validates the presence of groups and checkboxes in the description.
     *
     * @param array $metadata Metadata for the GitHub API request
     * @param object  $pullRequestUpdated The updated pull request data
     */
    private function checkPullRequestDescription($metadata, $pullRequestUpdated, $sender)
    {
        $type = "pull request description";
        $checkRunId = setCheckRunInProgress($metadata, $pullRequestUpdated->head->sha, $type);
        $this->runSubCheck(
            $metadata,
            $checkRunId,
            $type,
            fn () => $this->evaluatePullRequestDescription($metadata, $pullRequestUpdated, $sender, $checkRunId, $type)
        );
    }

    /**
     * Checks the pull request description, and completes its check run.
     *
     * @param array  $metadata           Metadata for the GitHub API request
     * @param object $pullRequestUpdated The updated pull request data
     * @param string $sender             Who triggered the check
     * @param int    $checkRunId         The check run in progress
     * @param string $type               The check type
     *
     * @return void
     */
    private function evaluatePullRequestDescription(
        $metadata,
        $pullRequestUpdated,
        $sender,
        int $checkRunId,
        string $type
    ): void {
        $dependencyBots = ["dependabot[bot]", "depfu[bot]", "codefactor-io[bot]", "deepsource-autofix[bot]", "net-framework-updater[bot]"];
        if (in_array($sender, $dependencyBots)) {
            setCheckRunSucceeded($metadata, $checkRunId, $type, "Skipped for dependency bot PR");
            $this->trace('debug', 'PR {repo}#{pr}: description check skipped for dependency bot {sender}', ["sender" => $sender, "check_run_id" => $checkRunId]);
            return;
        }

        $bodyLength = isset($pullRequestUpdated->body) ? strlen($pullRequestUpdated->body) : 0;
        if ($bodyLength === 0) {
            $templateContent = $this->getPullRequestTemplate($metadata);
            if ($templateContent) {
                $this->trace('info', 'PR {repo}#{pr}: empty description — applying the pull request template', []);
                $this->updatePullRequestDescription($metadata, $templateContent);
                return;
            }

            $defaultMessage = "Please provide a description for this pull request.";
            $this->trace('info', 'PR {repo}#{pr}: empty description and no template found — asking for a description', []);
            $this->updatePullRequestDescription($metadata, $defaultMessage);
            setCheckRunFailed($metadata, $checkRunId, $type, $defaultMessage);
            return;
        }

        if ($bodyLength <= 250) {
            setCheckRunFailed($metadata, $checkRunId, $type, "Pull request description too short: {$bodyLength} characters (at least 250 characters long required).");
            $this->trace('info', 'PR {repo}#{pr}: description check failed — too short ({length} chars)', ["length" => $bodyLength, "check_run_id" => $checkRunId]);
            return;
        }

        $this->evaluateDescriptionCheckboxes($metadata, $pullRequestUpdated->body, $bodyLength, $checkRunId, $type);
    }

    /**
     * Checks the checkbox groups of a long enough pull request description, and completes its check run.
     *
     * @param array  $metadata   Metadata for the GitHub API request
     * @param string $body       The pull request description
     * @param int    $bodyLength The description's length
     * @param int    $checkRunId The check run in progress
     * @param string $type       The check type
     *
     * @return void
     */
    private function evaluateDescriptionCheckboxes(
        $metadata,
        string $body,
        int $bodyLength,
        int $checkRunId,
        string $type
    ): void {
        $validator = new MarkdownGroupCheckboxValidator();
        $validationResult = $validator->validateCheckboxes($body);
        if (isset($validationResult['errors']) && !empty($validationResult['errors'])) {
            $message = $validator->generateReport($validationResult);
            setCheckRunFailed($metadata, $checkRunId, $type, $message);
            $this->trace('info', 'PR {repo}#{pr}: description check failed — {errors} checkbox group error(s)', ["errors" => count($validationResult['errors']), "check_run_id" => $checkRunId]);
            return;
        } elseif ($validationResult["found"] === false || $validationResult["found"] === 0) {
            setCheckRunSucceeded($metadata, $checkRunId, $type, "No groups or checkboxes found in the PR body.");
            $this->trace('debug', 'PR {repo}#{pr}: description check passed — no checkbox groups found', ["length" => $bodyLength, "check_run_id" => $checkRunId]);
            return;
        }

        setCheckRunSucceeded($metadata, $checkRunId, $type);
        $this->trace('debug', 'PR {repo}#{pr}: description check passed', ["length" => $bodyLength, "check_run_id" => $checkRunId]);
    }

    private function checkPullRequestContent($metadata, $pullRequestUpdated)
    {
        $type = "pull request content";
        $checkRunId = setCheckRunInProgress($metadata, $pullRequestUpdated->head->sha, $type);
        $this->runSubCheck(
            $metadata,
            $checkRunId,
            $type,
            fn () => $this->evaluatePullRequestContent($metadata, $checkRunId, $type)
        );
    }

    /**
     * Scans the pull request diff, and completes its check run.
     *
     * @param array  $metadata   Metadata for the GitHub API request
     * @param int    $checkRunId The check run in progress
     * @param string $type       The check type
     *
     * @return void
     */
    private function evaluatePullRequestContent($metadata, int $checkRunId, string $type): void
    {
        $diffResponse = $this->pullRequestDiff($metadata);
        $diff = $diffResponse->getBody();
        $scanner = new PullRequestCodeScanner();
        $comments = $scanner->scanDiffForKeywords($diff);
        $report = $scanner->generateReport($comments);
        if (!empty($comments)) {
            setCheckRunFailed($metadata, $checkRunId, $type, $report);
            $this->trace('info', 'PR {repo}#{pr}: content check failed — {findings} finding(s) in the diff', ["findings" => count($comments), "diff_bytes" => strlen((string) $diff), "check_run_id" => $checkRunId]);
            return;
        }

        setCheckRunSucceeded($metadata, $checkRunId, $type, $report);
        $this->trace('debug', 'PR {repo}#{pr}: content check passed', ["diff_bytes" => strlen((string) $diff), "check_run_id" => $checkRunId]);
    }

    /**
     * Checks for dependency file changes in a pull request and applies appropriate labels.
     *
     * @param array $metadata Metadata for the GitHub API request
     * @param object $pullRequestUpdated The updated pull request data
     * @return void
     */
    private function checkDependencyChanges($metadata, $pullRequestUpdated): void
    {
        $type = "dependency changes";
        $checkRunId = setCheckRunInProgress($metadata, $pullRequestUpdated->head->sha, $type);
        $this->runSubCheck(
            $metadata,
            $checkRunId,
            $type,
            fn () => $this->evaluateDependencyChanges($metadata, $checkRunId, $type)
        );
    }

    /**
     * Labels the dependency file changes of the pull request, and completes its check run.
     *
     * @param array  $metadata   Metadata for the GitHub API request
     * @param int    $checkRunId The check run in progress
     * @param string $type       The check type
     *
     * @return void
     */
    private function evaluateDependencyChanges($metadata, int $checkRunId, string $type): void
    {
        $diffResponse = $this->pullRequestDiff($metadata);
        $diff = $diffResponse->getBody();

        $dependencyService = new DependencyFileLabelService();
        $detectedDependencies = $dependencyService->detectDependencyChanges($diff);

        if (empty($detectedDependencies)) {
            setCheckRunSucceeded($metadata, $checkRunId, $type, "No dependency file changes detected.");
            $this->trace('debug', 'PR {repo}#{pr}: dependency check — no dependency file changes', ["check_run_id" => $checkRunId]);
            return;
        }

        $labelsToAdd = ["📦 dependencies"];

        foreach (array_keys($detectedDependencies) as $label) {
            $labelsToAdd[] = $label;
        }

        $body = array("labels" => $labelsToAdd);
        $response = doRequestGitHub($metadata["token"], $metadata["labelsUrl"], $body, "POST");

        $report = "Detected dependency changes for package managers: " . implode(", ", array_values($detectedDependencies));
        setCheckRunSucceeded($metadata, $checkRunId, $type, $report);
        $this->trace('info', 'PR {repo}#{pr}: dependency changes detected ({managers}) — labels added (HTTP {status})', ["managers" => implode(", ", array_values($detectedDependencies)), "labels" => implode(", ", $labelsToAdd), "status" => $response->getStatusCode(), "check_run_id" => $checkRunId]);
    }

    /**
     * The diff of the pull request, fetched on first use in this run.
     *
     * @param array $metadata Metadata for the GitHub API request
     *
     * @return Response
     */
    private function pullRequestDiff(array $metadata): Response
    {
        $this->diffResponse ??= getPullRequestDiff($metadata);
        return $this->diffResponse;
    }

    /**
     * Labels the pull request with its size (size/XS to size/XXL).
     *
     * @param array  $metadata           Metadata for the GitHub API request
     * @param object $pullRequestUpdated The pull request as returned by the GitHub API
     *
     * @return void
     */
    private function checkPullRequestSize(array $metadata, object $pullRequestUpdated): void
    {
        $type = "pull request size";
        $checkRunId = setCheckRunInProgress($metadata, $pullRequestUpdated->head->sha, $type);
        $this->runSubCheck(
            $metadata,
            $checkRunId,
            $type,
            fn () => $this->evaluatePullRequestSize($metadata, $pullRequestUpdated, $checkRunId, $type)
        );
    }

    /**
     * Measures the pull request, sets its size label, and completes its check run.
     *
     * The size is counted from the diff, without the generated files. When the
     * diff can't be read (GitHub refuses the diff of very large pull requests),
     * it falls back to the pull request's own additions and deletions.
     *
     * @param array  $metadata           Metadata for the GitHub API request
     * @param object $pullRequestUpdated The pull request as returned by the GitHub API
     * @param int    $checkRunId         The check run in progress
     * @param string $type               The check type
     *
     * @return void
     */
    private function evaluatePullRequestSize(array $metadata, object $pullRequestUpdated, int $checkRunId, string $type): void
    {
        $labeler = new PullRequestSizeLabeler();
        $diffResponse = $this->pullRequestDiff($metadata);
        $fromDiff = $diffResponse->getStatusCode() === 200;
        $size = $fromDiff
            ? $labeler->measureDiff((string) $diffResponse->getBody())
            : $this->sizeFromTotals($pullRequestUpdated);

        $label = $labeler->labelFor($size["changes"]);
        $this->applySizeLabel($metadata, $pullRequestUpdated, $label);

        $report = "Size: **{$label}** — {$size["changes"]} changed line(s) ({$size["additions"]} addition(s), {$size["deletions"]} deletion(s)).";
        $report .= $this->describeIgnoredFiles($size["ignoredFiles"]);
        if ($fromDiff === false) {
            $report .= "\n\nThe diff could not be read (HTTP {$diffResponse->getStatusCode()}), so every file was counted.";
        }

        setCheckRunSucceeded($metadata, $checkRunId, $type, $report);
        $this->trace('info', 'PR {repo}#{pr}: size {label} ({changes} changed lines, from the {source})', ["label" => $label, "changes" => $size["changes"], "source" => ($fromDiff ? "diff" : "pull request totals"), "ignored_files" => count($size["ignoredFiles"]), "check_run_id" => $checkRunId]);
    }

    /**
     * The size from the pull request's own totals, used when the diff can't be read.
     *
     * @param object $pullRequestUpdated The pull request as returned by the GitHub API
     *
     * @return array{additions: int, deletions: int, changes: int, ignoredFiles: string[]}
     */
    private function sizeFromTotals(object $pullRequestUpdated): array
    {
        $additions = (int) ($pullRequestUpdated->additions ?? 0);
        $deletions = (int) ($pullRequestUpdated->deletions ?? 0);

        return ["additions" => $additions, "deletions" => $deletions, "changes" => ($additions + $deletions), "ignoredFiles" => []];
    }

    /**
     * Lists the generated files left out of the size, up to a few, so the check output stays small.
     *
     * @param string[] $ignoredFiles The generated files
     *
     * @return string The paragraph for the check output, empty when there are none
     */
    private function describeIgnoredFiles(array $ignoredFiles): string
    {
        $maxListed = 20;
        $total = count($ignoredFiles);
        if ($total === 0) {
            return "";
        }

        $listed = array_map(static fn ($file) => "`" . mb_substr($file, 0, 200) . "`", array_slice($ignoredFiles, 0, $maxListed));
        $more = $total > $maxListed ? " and " . ($total - $maxListed) . " more" : "";

        return "\n\n{$total} generated file(s) not counted: " . implode(", ", $listed) . "{$more}.";
    }

    /**
     * Sets the size label on the pull request: removes the other size labels, then adds it when missing.
     *
     * @param array  $metadata           Metadata for the GitHub API request
     * @param object $pullRequestUpdated The pull request as returned by the GitHub API
     * @param string $label              The size label the pull request should have
     *
     * @return void
     */
    private function applySizeLabel(array $metadata, object $pullRequestUpdated, string $label): void
    {
        $labeler = new PullRequestSizeLabeler();
        $currentLabels = array_column(($pullRequestUpdated->labels ?? []), "name");

        $this->swapLabel(
            $metadata,
            $label,
            $labeler->staleLabels($currentLabels, $label),
            $labeler->hasLabel($currentLabels, $label),
            "size"
        );
    }

    /**
     * Sets one label of an exclusive family (size, review effort): adds the
     * label when it is missing, then removes the stale labels of the family.
     * Adding first means a refused add never leaves the family without a label.
     *
     * @param array    $metadata    Metadata for the GitHub API request
     * @param string   $label       The label the pull request should have
     * @param string[] $staleLabels The labels of the family to remove
     * @param bool     $hasLabel    Whether the pull request already has the label
     * @param string   $family      The family, for the errors and the logs
     *
     * @return void
     */
    private function swapLabel(array $metadata, string $label, array $staleLabels, bool $hasLabel, string $family): void
    {
        if ($hasLabel === false) {
            $status = doRequestGitHub($metadata["token"], $metadata["labelsUrl"], ["labels" => [$label]], "POST")->getStatusCode();
            if ($status < 200 || $status >= 300) {
                throw new GitHubRequestException("Could not add the {$family} label {$label} (HTTP {$status})");
            }

            $this->trace('debug', 'PR {repo}#{pr}: added {family} label {label} (HTTP {status})', ["family" => $family, "label" => $label, "status" => $status]);
        }

        foreach ($staleLabels as $staleLabel) {
            $url = "{$metadata["labelsUrl"]}/" . rawurlencode($staleLabel);
            $status = doRequestGitHub($metadata["token"], $url, null, "DELETE")->getStatusCode();
            // 404: the label was already removed, which is what we want.
            if (($status < 200 || $status >= 300) && $status !== 404) {
                throw new GitHubRequestException("Could not remove the stale {$family} label {$staleLabel} (HTTP {$status})");
            }

            $this->trace('debug', 'PR {repo}#{pr}: removed stale {family} label {label} (HTTP {status})', ["family" => $family, "label" => $staleLabel, "status" => $status]);
        }
    }

    /**
     * Estimates the effort of reviewing the pull request, in its own check run.
     *
     * @param array  $metadata           Metadata for the GitHub API request
     * @param object $pullRequestUpdated The pull request as returned by the GitHub API
     *
     * @return void
     */
    private function checkReviewEffort(array $metadata, object $pullRequestUpdated): void
    {
        $type = "review effort";
        $checkRunId = setCheckRunInProgress($metadata, $pullRequestUpdated->head->sha, $type);
        $this->runSubCheck(
            $metadata,
            $checkRunId,
            $type,
            fn () => $this->evaluateReviewEffort($metadata, $pullRequestUpdated, $checkRunId, $type)
        );
    }

    /**
     * Estimates the review effort from the diff, labels the pull request with
     * its level (review-effort/trivial to review-effort/very-heavy), keeps the
     * review effort comment up to date, and completes its check run.
     *
     * The check is informational: it always succeeds. When the diff can't be read
     * (GitHub refuses the diff of very large pull requests), a rough estimate is
     * made from the pull request's own totals.
     *
     * @param array  $metadata           Metadata for the GitHub API request
     * @param object $pullRequestUpdated The pull request as returned by the GitHub API
     * @param int    $checkRunId         The check run in progress
     * @param string $type               The check type
     *
     * @return void
     */
    private function evaluateReviewEffort(array $metadata, object $pullRequestUpdated, int $checkRunId, string $type): void
    {
        $estimator = new ReviewEffortEstimator();
        $comments = new ReviewEffortCommentBuilder();
        $diffResponse = $this->pullRequestDiff($metadata);
        $checkUrl = "{$pullRequestUpdated->html_url}/checks?check_run_id={$checkRunId}";
        $headSha = $pullRequestUpdated->head->sha;

        if ($diffResponse->getStatusCode() !== 200) {
            $estimate = $estimator->estimateTotals(
                (int) ($pullRequestUpdated->changed_files ?? 0),
                (int) ($pullRequestUpdated->additions ?? 0),
                (int) ($pullRequestUpdated->deletions ?? 0)
            );
            $this->publishReviewEffort($metadata, $pullRequestUpdated, $estimate["level"], $comments->buildRough($estimate, $checkUrl, $headSha));
            setCheckRunSucceeded($metadata, $checkRunId, $type, (new ReviewEffortReportBuilder())->buildRough($estimate, $diffResponse->getStatusCode()));
            $this->trace('info', 'PR {repo}#{pr}: review effort {bucket} (score {score}, from the pull request totals)', ["bucket" => $estimate["bucket"], "score" => $estimate["score"], "check_run_id" => $checkRunId]);
            return;
        }

        $estimate = $estimator->estimateDiff((string) $diffResponse->getBody());
        $this->publishReviewEffort($metadata, $pullRequestUpdated, $estimate["level"], $comments->build($estimate, $checkUrl, $headSha));
        setCheckRunSucceeded($metadata, $checkRunId, $type, (new ReviewEffortReportBuilder())->build($estimate));
        $this->trace('info', 'PR {repo}#{pr}: review effort {bucket} (score {score})', ["bucket" => $estimate["bucket"], "score" => $estimate["score"], "files" => count($estimate["files"]), "hunks" => $estimate["hunks"], "modules" => count($estimate["modules"]), "risky_files" => count($estimate["riskyFiles"]), "check_run_id" => $checkRunId]);
    }

    /**
     * Labels the pull request with its review effort level and keeps its review effort comment up to date.
     *
     * @param array  $metadata           Metadata for the GitHub API request
     * @param object $pullRequestUpdated The pull request as returned by the GitHub API
     * @param string $level              The review effort level (ReviewEffortLevels constants)
     * @param string $comment            The review effort comment
     *
     * @return void
     */
    private function publishReviewEffort(array $metadata, object $pullRequestUpdated, string $level, string $comment): void
    {
        $levels = new ReviewEffortLevels();
        $currentLabels = array_column(($pullRequestUpdated->labels ?? []), "name");
        $label = $this->reviewEffortLabelName($metadata, $currentLabels, $levels, $level);

        $this->swapLabel(
            $metadata,
            $label,
            $levels->staleLabels($currentLabels, $label),
            $levels->hasLabel($currentLabels, $label),
            "review effort"
        );
        $this->upsertComment($metadata, ReviewEffortCommentBuilder::MARKER, $comment);
    }

    /**
     * The name of the review effort label to apply, in the style (with or
     * without icon) the pull request or, failing that, the repository has it.
     * The repository is only asked when the pull request has neither form.
     *
     * @param array              $metadata      Metadata for the GitHub API request
     * @param string[]           $currentLabels The names of the labels the pull request has
     * @param ReviewEffortLevels $levels        The review effort levels
     * @param string             $level         The review effort level
     *
     * @return string
     */
    private function reviewEffortLabelName(array $metadata, array $currentLabels, ReviewEffortLevels $levels, string $level): string
    {
        $plain = $levels->labelFor($level);
        $withIcon = $levels->labelWithIconFor($level);
        $iconLabelUrl = sprintf("repos/%s/%s/labels/%s", $metadata["owner"], $metadata["repo"], rawurlencode($withIcon));

        $useIcon = $levels->hasLabel($currentLabels, $withIcon)
            || ($levels->hasLabel($currentLabels, $plain) === false
                && doRequestGitHub($metadata["token"], $iconLabelUrl, null, "GET")->getStatusCode() === 200);
        if ($useIcon === true) {
            return $withIcon;
        }

        return $plain;
    }

    /**
     * Keeps one bot comment per marker on the pull request: posts it when it is
     * missing, edits it when its body changed, and leaves it alone otherwise.
     *
     * @param array  $metadata Metadata for the GitHub API request
     * @param string $marker   The marker that identifies the comment
     * @param string $body     The comment body, which includes the marker
     *
     * @return void
     */
    private function upsertComment(array $metadata, string $marker, string $body): void
    {
        $existing = $this->findBotComment($metadata, $marker);
        if ($existing === null) {
            $status = doRequestGitHub($metadata["token"], $metadata["commentsUrl"], ["body" => $body], "POST")->getStatusCode();
            if ($status < 200 || $status >= 300) {
                throw new GitHubRequestException("Could not post the comment {$marker} (HTTP {$status})");
            }

            $this->trace('debug', 'PR {repo}#{pr}: posted comment {marker} (HTTP {status})', ["marker" => $marker, "status" => $status]);
            return;
        }

        if (trim($existing->body) === trim($body)) {
            return;
        }

        // The API answers with absolute URLs, while requests take paths relative to the API root.
        $url = "{$metadata["issuesUrl"]}/comments/{$existing->id}";
        $status = doRequestGitHub($metadata["token"], $url, ["body" => $body], "PATCH")->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw new GitHubRequestException("Could not update the comment {$marker} (HTTP {$status})");
        }

        $this->trace('debug', 'PR {repo}#{pr}: updated comment {marker} (HTTP {status})', ["marker" => $marker, "comment_id" => $existing->id, "status" => $status]);
    }

    /**
     * Returns the first comment posted by a bot whose body holds the marker,
     * looking through up to 1,000 comments (10 pages of 100).
     *
     * Comments by people are skipped: the bot can't edit them, and one that
     * quotes the marker must not stand in for the bot's own comment.
     *
     * @param array  $metadata Metadata for the GitHub API request ('commentsUrl', 'token')
     * @param string $marker   The marker that identifies the comment
     *
     * @return object|null The comment, as GitHub returns it, or null when there is none
     */
    private function findBotComment(array $metadata, string $marker): ?object
    {
        $perPage = 100;
        $maxPages = 10;
        for ($page = 1; $page <= $maxPages; $page++) {
            $response = doRequestGitHub($metadata["token"], "{$metadata["commentsUrl"]}?per_page={$perPage}&page={$page}", null, "GET");
            $response->ensureSuccessStatus();
            $comments = json_decode($response->getBody());

            foreach ($comments as $comment) {
                if (strtolower(($comment->user->type ?? "")) === "bot" && str_contains(($comment->body ?? ""), $marker) === true) {
                    return $comment;
                }
            }

            if (count($comments) < $perPage) {
                return null;
            }
        }

        return null;
    }

    /**
     * Runs a sub-check whose check run is already in progress. When the check
     * throws (a refused check run update, for one), its own check run is marked
     * as failed before the error goes on to fail the pull request check.
     *
     * @param array    $metadata   Metadata for the GitHub API request
     * @param int      $checkRunId The sub-check's check run
     * @param string   $type       The sub-check's type
     * @param callable $check      The sub-check, which completes its check run
     *
     * @return void
     */
    private function runSubCheck(array $metadata, int $checkRunId, string $type, callable $check): void
    {
        try {
            $check();
        } catch (\Throwable $e) {
            failCheckRunOnError($metadata, $checkRunId, $type, $e);
            throw $e;
        }
    }

    private function removeLabels($metadata, $pullRequestUpdated)
    {
        $labelsLookup = [
            "🚦 awaiting triage",
            "⏳ awaiting response",
            "🛠 WIP"
        ];

        $labels = array_column($pullRequestUpdated->labels, "name");
        $intersect = array_intersect($labelsLookup, $labels);

        foreach ($intersect as $label) {
            $encoded = str_replace(" ", "%20", $label);
            $url = "{$metadata["labelsUrl"]}/{$encoded}";
            $response = doRequestGitHub($metadata["token"], $url, null, "DELETE");
            $this->trace('info', 'PR {repo}#{pr}: removed label {label} from closed pull request (HTTP {status})', ["label" => $label, "status" => $response->getStatusCode()]);
        }
    }

    private function checkForOtherPullRequests($metadata, $pullRequest)
    {
        global $logStream;

        $pullRequestsOpenResponse = doRequestGitHub($metadata["token"], $metadata["pullRequestsUrl"] . "?state=open&sort=created", null, "GET");
        $pullRequestsOpen = json_decode($pullRequestsOpenResponse->getBody());
        $any = false;

        if (count($pullRequestsOpen) === 0) {
            $logStream?->debug(
                'No other open pull requests to review in {repo}',
                (new LogContext(repo: "{$pullRequest->RepositoryOwner}/{$pullRequest->RepositoryName}", pr: $pullRequest->Number))->toArray(),
                "pull_requests",
                $pullRequest->DeliveryIdText
            );
            return;
        }

        $this->trace('debug', 'PR {repo}#{pr}: {open} open pull request(s) — looking for one to trigger', ["open" => count($pullRequestsOpen)]);

        foreach ($pullRequestsOpen as $pullRequestPending) {
            if ($pullRequest->Number === $pullRequestPending->number) {
                continue;
            }
            if ($pullRequestPending->auto_merge !== null) {
                $this->triggerReview($pullRequest, $pullRequestPending);
                $any = true;
                break;
            }
        }

        if ($any) {
            return;
        }

        foreach ($pullRequestsOpen as $pullRequestPending) {
            if ($pullRequest->Number === $pullRequestPending->number) {
                continue;
            }

            $this->triggerReview($pullRequest, $pullRequestPending);
            break;
        }
    }

    private function triggerReview($pullRequest, $pullRequestPending)
    {
        global $logStream;

        $prUpsert = new \stdClass();
        $prUpsert->DeliveryId = $pullRequest->DeliveryIdText;
        $prUpsert->HookId = $pullRequest->HookId;
        $prUpsert->TargetId = $pullRequest->TargetId;
        $prUpsert->TargetType = $pullRequest->TargetType;
        $prUpsert->RepositoryOwner = $pullRequest->RepositoryOwner;
        $prUpsert->RepositoryName = $pullRequest->RepositoryName;
        $prUpsert->Id = $pullRequestPending->id;
        $prUpsert->Sender = $pullRequestPending->user->login;
        $prUpsert->Number = $pullRequestPending->number;
        $prUpsert->NodeId = $pullRequestPending->node_id;
        $prUpsert->Title = $pullRequestPending->title;
        $prUpsert->Ref = $pullRequestPending->head->ref;
        $prUpsert->InstallationId = $pullRequest->InstallationId;
        $logStream?->info(
            'Triggering review of {repo}#{pending}',
            (new LogContext(repo: "{$pullRequest->RepositoryOwner}/{$pullRequest->RepositoryName}", pr: $pullRequest->Number, pending: $pullRequestPending->number, sender: $pullRequest->Sender))->toArray(),
            "pull_requests",
            $pullRequest->DeliveryIdText
        );
        upsertPullRequest($prUpsert);
    }

    private function handleCommentToMerge($metadata, $pullRequest, $collaboratorsLogins)
    {
        $this->commentToMerge($metadata, $pullRequest, $collaboratorsLogins, $metadata["mergeComment"], "depfu[bot]");
    }

    private function commentToMerge($metadata, $pullRequest, $collaboratorsLogins, $commentToLookup, $senderToLookup)
    {
        if ($pullRequest->Sender != $senderToLookup) {
            return;
        }

        $commentsRequest = doRequestGitHub($metadata["token"], $metadata["commentsUrl"], null, "GET");
        $comments = json_decode($commentsRequest->getBody());

        $found = false;

        foreach ($comments as $comment) {
            if (
                stripos($comment->body, $commentToLookup) !== false &&
                in_array($comment->user->login, $collaboratorsLogins)
            ) {
                $found = true;
                break;
            }
        }

        if ($found === true) {
            $this->trace('debug', 'PR {repo}#{pr}: "{comment}" already posted by a collaborator', ["comment" => $commentToLookup]);
            return;
        }

        $comment = ["body" => $commentToLookup];
        $commentResponse = doRequestGitHub($metadata["userToken"], $metadata["commentsUrl"], $comment, "POST");

        $label = ["labels" => ["☑️ auto-merge"]];
        $labelResponse = doRequestGitHub($metadata["token"], $metadata["labelsUrl"], $label, "POST");
        $posted = [];
        $posted["comment"] = $commentToLookup;
        $posted["sender"] = $senderToLookup;
        $posted["comment_status"] = $commentResponse->getStatusCode();
        $posted["label_status"] = $labelResponse->getStatusCode();
        $this->trace('info', 'PR {repo}#{pr}: posted "{comment}" for {sender} (comment HTTP {comment_status}, label HTTP {label_status})', $posted);
    }

    private function removeIssueWipLabel($metadata, $pullRequest)
    {
        $referencedIssue = $this->getReferencedIssue($metadata, $pullRequest);

        if (
            !isset($referencedIssue->data->repository) ||
            count($referencedIssue->data->repository->pullRequest->closingIssuesReferences->nodes) == 0
        ) {
            $this->trace('debug', 'PR {repo}#{pr}: no linked issues — no labels to copy', []);
            return;
        }

        foreach ($referencedIssue->data->repository->pullRequest->closingIssuesReferences->nodes as $node) {
            $issueNumber = $node->number;
            $issueResponse = doRequestGitHub($metadata["token"], $metadata["issuesUrl"] . "/" . $issueNumber, null, "GET");

            $issueData = json_decode($issueResponse->getBody());
            $labels = array_column($issueData->labels ?? [], "name");

            if (in_array("🛠 WIP", $labels)) {
                $url = $metadata["issuesUrl"] . "/" . $issueNumber . "/labels/🛠%20WIP";
                $response = doRequestGitHub($metadata["token"], $url, null, "DELETE");
                $this->trace('info', 'PR {repo}#{pr}: removed WIP label from linked issue #{issue} (HTTP {status})', ["issue" => $issueNumber, "status" => $response->getStatusCode()]);
            }
        }
    }

    /**
     * The logins of every user who reviewed the pull request, across all pages.
     *
     * Reading only the first page (30 reviews by default) made the bot miss its own
     * approval on pull requests flooded by other review bots, so it approved again on
     * every run. A failed page throws instead of returning a partial list, so the bot
     * never approves because it could not see the existing reviews.
     *
     * @param array $metadata Metadata for the GitHub API requests.
     *
     * @return string[] The reviewers' logins.
     */
    /**
     * Lists every review of the pull request, oldest first, reading all pages.
     *
     * @param array $metadata Metadata for the GitHub API requests.
     *
     * @return object[] The reviews.
     */
    private function getReviews($metadata): array
    {
        $reviews = [];
        $page = 1;
        do {
            $url = "{$metadata["reviewsUrl"]}?per_page=100&page={$page}";
            $response = doRequestGitHub($metadata["token"], $url, null, "GET");
            if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
                throw new RuntimeException("Could not list the reviews at '{$url}': HTTP status {$response->getStatusCode()}");
            }

            $pageReviews = json_decode($response->getBody());
            if (!is_array($pageReviews)) {
                throw new RuntimeException("Could not list the reviews at '{$url}': unexpected body");
            }

            array_push($reviews, ...$pageReviews);
            $page++;
            $hasMorePages = count($pageReviews) === 100;
        } while ($hasMorePages);

        return $reviews;
    }

    private function getReferencedIssue($metadata, $pullRequest)
    {
        $referencedIssueQuery = array(
            "query" => "query {
            repository(owner: \"" . $pullRequest->RepositoryOwner . "\", name: \"" . $pullRequest->RepositoryName . "\") {
              pullRequest(number: " . $pullRequest->Number . ") {
                closingIssuesReferences(first: 10) {
                  nodes {
                      number
                  }
                }
              }
            }
          }"
        );

        $referencedIssueResponse = doRequestGitHub($metadata["token"], "graphql", $referencedIssueQuery, "POST");
        if ($referencedIssueResponse->getStatusCode() >= 300) {
            $this->trace('warning', 'PR {repo}#{pr}: failed to query linked issues (HTTP {status})', ["status" => $referencedIssueResponse->getStatusCode()]);
            return null;
        }
        return json_decode($referencedIssueResponse->getBody());
    }

    private function addLabelsFromIssue($metadata, $pullRequest, $pullRequestUpdated)
    {
        $referencedIssue = $this->getReferencedIssue($metadata, $pullRequest);

        if (
            !isset($referencedIssue->data->repository) ||
            count($referencedIssue->data->repository->pullRequest->closingIssuesReferences->nodes) == 0
        ) {
            return;
        }

        $labels = array();
        foreach ($referencedIssue->data->repository->pullRequest->closingIssuesReferences->nodes as $node) {
            $issueNumber = $node->number;
            $issueResponse = doRequestGitHub($metadata["token"], $metadata["issuesUrl"] . "/" . $issueNumber, null, "GET");
            $issue = json_decode($issueResponse->getBody());

            $labelsIssue = array_column($issue->labels ?? [], "name");
            $position = array_search("🛠 WIP", $labelsIssue);

            if ($position !== false) {
                unset($labelsIssue[$position]);
            } else {
                $body = array("labels" => array("🛠 WIP"));
                $response = doRequestGitHub($metadata["token"], "{$metadata["issuesUrl"]}/{$issueNumber}/labels", $body, "POST");
                $this->trace('info', 'PR {repo}#{pr}: added WIP label to linked issue #{issue} (HTTP {status})', ["issue" => $issueNumber, "status" => $response->getStatusCode()]);
            }

            // The triage state belongs to each item: a linked issue awaiting triage doesn't make the pull request await it.
            $position = array_search(self::AWAITING_TRIAGE_LABEL, $labelsIssue, true);
            if ($position !== false) {
                unset($labelsIssue[$position]);
            }

            $labelsToNotCopy = ["🤖 bot", "good first issue", "help wanted"];

            foreach ($labelsToNotCopy as $label) {
                $position = array_search($label, $labelsIssue);

                if ($position !== false && strtolower($pullRequestUpdated->user->type) !== "bot") {
                    unset($labelsIssue[$position]);
                }
            }

            // The size and the review effort are the pull request's own, set by their checks.
            $labelsIssue = array_filter($labelsIssue, static fn ($label) => (new PullRequestSizeLabeler())->isSizeLabel($label) === false);
            $labelsIssue = array_filter($labelsIssue, static fn ($label) => (new ReviewEffortLevels())->isEffortLabel($label) === false);

            $labels = array_merge($labels, $labelsIssue);
        }

        $labels = array_values(array_unique($labels));

        if (count($labels) === 0) {
            $this->trace('debug', 'PR {repo}#{pr}: linked issues have no labels to copy', []);
            return;
        }

        $body = array("labels" => $labels);
        $response = doRequestGitHub($metadata["token"], $metadata["labelsUrl"], $body, "POST");
        $this->trace('info', 'PR {repo}#{pr}: copied labels {labels} from linked issues (HTTP {status})', ["labels" => implode(", ", $labels), "status" => $response->getStatusCode()]);
    }

    private function enableAutoMerge($metadata, $pullRequest, $pullRequestUpdated, $config)
    {
        global $logStream;

        $userTrusted = (($metadata["trustedSender"] ?? null)?->trusted === true);
        $isSenderAutoMerge = (in_array($pullRequest->Sender, $config->pullRequests->autoMergeSubmitters) || $userTrusted);
        if ($pullRequestUpdated->auto_merge !== null || $isSenderAutoMerge === false) {
            $skipped = [];
            $skipped["already_enabled"] = ($pullRequestUpdated->auto_merge !== null);
            $skipped["auto_merge_submitter"] = $isSenderAutoMerge;
            $this->trace('debug', 'PR {repo}#{pr}: auto-merge not enabled — already on {already_enabled}, auto-merge submitter {auto_merge_submitter}', $skipped);
        }

        if (
            $pullRequestUpdated->auto_merge == null &&
            $isSenderAutoMerge
        ) {
            $body = array(
                "query" => "mutation MyMutation {
                enablePullRequestAutoMerge(input: {pullRequestId: \"" . $pullRequest->NodeId . "\", mergeMethod: SQUASH}) {
                    clientMutationId
                     }
            }"
            );
            $autoMergeResponse = doRequestGitHub($metadata["token"], "graphql", $body, "POST");
            // GraphQL reports a failed mutation (e.g. a missing permission) with HTTP 200 and an `errors` array.
            $autoMergeBody = json_decode((string) $autoMergeResponse->getBody(), true);
            $autoMergeErrors = (is_array($autoMergeBody) && empty($autoMergeBody["errors"]) === false);
            $autoMergeFailed = ($autoMergeResponse->getStatusCode() >= 300 || $autoMergeErrors);
            if ($autoMergeFailed === false) {
                markPullRequestAutoMergeEnabled($pullRequest->Sequence);
                $this->trace('info', 'PR {repo}#{pr}: auto-merge (squash) enabled for submitter {sender}', ["sender" => $pullRequest->Sender]);
            }

            $errorMessages = "";
            if ($autoMergeErrors === true) {
                $errorMessages = implode("; ", array_column($autoMergeBody["errors"], "message"));
            }

            if ($autoMergeFailed === true) {
                $this->trace('warning', 'PR {repo}#{pr}: failed to enable auto-merge (HTTP {status}) {errors}', ["status" => $autoMergeResponse->getStatusCode(), "errors" => $errorMessages, "sender" => $pullRequest->Sender]);
            }

            $label = array("labels" => array("☑️ auto-merge"));
            doRequestGitHub($metadata["token"], $metadata["labelsUrl"], $label, "POST");
        }

        if ($pullRequestUpdated->mergeable_state === "clean" && $pullRequestUpdated->mergeable) {
            $logStream?->info(
                'PR {repo}#{pr} is mergeable — recording ready-to-merge action',
                (new LogContext(repo: "{$metadata['owner']}/{$metadata['repo']}", pr: $pullRequest->Number, mergeable_state: $pullRequestUpdated->mergeable_state, auto_merge_submitter: $isSenderAutoMerge))->toArray(),
                "pull_requests",
                $pullRequest->DeliveryIdText
            );
            createReadyToMergeAction($pullRequest, $pullRequestUpdated);
        } else {
            $logStream?->warning(
                'PR {repo}#{pr} is not mergeable ({mergeable_state})',
                (new LogContext(repo: "{$metadata['owner']}/{$metadata['repo']}", pr: $pullRequest->Number, mergeable_state: $pullRequestUpdated->mergeable_state, sender: $pullRequest->Sender))->toArray(),
                "pull_requests",
                $pullRequest->DeliveryIdText
            );
        }
    }

    /**
     * Logs (or withdraws) the pending action of a conflicting pull request, depending on whether
     * someone has to resolve its conflicts (see MergeConflictTracker).
     *
     * @param array                      $metadata           The repository's metadata (owner, repo).
     * @param object                     $pullRequest        The pull request as stored (Sender, Number, InstallationId).
     * @param object                     $pullRequestUpdated The pull request as GitHub returns it.
     * @param RecreateRequestStatus|null $recreate           Where the recreate request stood (dependency bots only).
     *
     * @return void
     */
    private function trackMergeConflict(array $metadata, object $pullRequest, object $pullRequestUpdated, ?RecreateRequestStatus $recreate): void
    {
        global $logStream;

        $reason = $this->mergeConflicts()->track(
            $metadata["owner"],
            $metadata["repo"],
            (int) $pullRequest->InstallationId,
            $pullRequestUpdated,
            (string) $pullRequest->Sender,
            $recreate,
            new DateTimeImmutable()
        );

        if ($reason !== null) {
            $logStream?->notice(
                'PR {repo}#{pr} has merge conflicts that need manual resolution ({reason}) — pending action logged',
                (new LogContext(repo: "{$metadata['owner']}/{$metadata['repo']}", pr: $pullRequest->Number, reason: $reason, sender: $pullRequest->Sender))->toArray(),
                "pull_requests",
                $pullRequest->DeliveryIdText
            );
        }

    }//end trackMergeConflict()


    private function resolveConflicts($metadata, $pullRequest, $pullRequestUpdated)
    {
        global $logStream;

        if ($pullRequestUpdated->mergeable_state !== "clean" && $pullRequestUpdated->mergeable === false) {
            if ($pullRequest->Sender !== "dependabot[bot]" && $pullRequest->Sender !== "depfu[bot]") {
                $logStream?->warning(
                    'PR {repo}#{pr} has conflicts',
                    (new LogContext(repo: "{$metadata['owner']}/{$metadata['repo']}", pr: $pullRequest->Number, sender: $pullRequest->Sender, mergeable_state: $pullRequestUpdated->mergeable_state))->toArray(),
                    "pull_requests",
                    $pullRequest->DeliveryIdText
                );
                $this->trackMergeConflict($metadata, $pullRequest, $pullRequestUpdated, null);
                return;
            }
            $logStream?->notice(
                'PR {repo}#{pr} has conflicts — asking {sender} to recreate it',
                (new LogContext(repo: "{$metadata['owner']}/{$metadata['repo']}", pr: $pullRequest->Number, sender: $pullRequest->Sender, mergeable_state: $pullRequestUpdated->mergeable_state))->toArray(),
                "pull_requests",
                $pullRequest->DeliveryIdText
            );

            // The marker comment being there doesn't mean the request was received: Dependabot and Depfu
            // react to a command they picked up, so one left without their reaction is posted again.
            $recreate = (new RecreateRequester())->request($metadata, $pullRequestUpdated->head->sha, $pullRequest->Sender, new DateTimeImmutable());
            if ($recreate->summary() !== "") {
                $logStream?->info(
                    'PR {repo}#{pr} recreate request: {summary}',
                    (new LogContext(repo: "{$metadata['owner']}/{$metadata['repo']}", pr: $pullRequest->Number, summary: $recreate->summary(), sender: $pullRequest->Sender, mergeable_state: $pullRequestUpdated->mergeable_state))->toArray(),
                    "pull_requests",
                    $pullRequest->DeliveryIdText
                );
            }

            if ($recreate->warning() !== "") {
                $context = $recreate->context();
                $context["repo"] = "{$metadata['owner']}/{$metadata['repo']}";
                $context["sender"] = $pullRequest->Sender;
                $context["head_sha"] = $pullRequestUpdated->head->sha;
                $context["pr"] = $pullRequest->Number;
                $logStream?->warning(sprintf('PR {repo}#{pr} %s', $recreate->warning()), $context, "pull_requests", $pullRequest->DeliveryIdText);
            }

            $this->trackMergeConflict($metadata, $pullRequest, $pullRequestUpdated, $recreate);
        } else {
            if ($pullRequestUpdated->mergeable === true) {
                // Only a known-clean state withdraws the item: an `unknown` one may still conflict.
                $this->mergeConflicts()->resolve($metadata["owner"], $metadata["repo"], $pullRequestUpdated);
            }

            $logStream?->debug(
                'PR {repo}#{pr} has no conflicts',
                (new LogContext(repo: "{$metadata['owner']}/{$metadata['repo']}", pr: $pullRequest->Number, mergeable_state: $pullRequestUpdated->mergeable_state))->toArray(),
                "pull_requests",
                $pullRequest->DeliveryIdText
            );
        }
    }

    /**
     * Checks if a comment containing a specific prefix exists in a pull request.
     *
     * This function fetches the first page of comments from a given pull request's
     * `commentsUrl` and searches through each comment to determine whether any
     * contains the specified prefix in its body.
     *
     * @param array  $metadata            An associative array containing metadata about the pull request.
     *                                    Must include:
     *                                    - 'commentsUrl' (string): The GitHub API URL to fetch comments.
     *                                    - 'token' (string): The GitHub API token used for authentication.
     * @param bool   $pullRequestUpdated  A boolean indicating if the pull request was updated. *(Currently unused in logic.)*
     * @param string $prefix              The string prefix to search for within the comment bodies.
     *
     * @return bool  Returns `true` if a comment containing the prefix is found, `false` otherwise.
     *
     * @throws SomeException              If the `doRequestGitHub` function or response status fails (based on actual implementation).
     */
    private function findCommentByContent($metadata, $pullRequestUpdated, $prefix): bool
    {
        return $this->findComment($metadata, $prefix) !== null;

    }//end findCommentByContent()


    /**
     * Returns the first of the pull request's first 100 comments whose body contains a given text.
     *
     * @param array  $metadata Metadata for the GitHub API request ('commentsUrl', 'token').
     * @param string $prefix   The text to look for.
     *
     * @return object|null The comment, as GitHub returns it, or null when none has it.
     */
    private function findComment(array $metadata, string $prefix): ?object
    {
        $url = "{$metadata["commentsUrl"]}?per_page=100&page=1";
        $commentsResponse = doRequestGitHub($metadata["token"], $url, null, "GET");
        $commentsResponse->ensureSuccessStatus();
        $comments = json_decode($commentsResponse->getBody());

        foreach ($comments as $comment) {
            if (strpos($comment->body, $prefix) !== false) {
                return $comment;
            }
        }

        return null;
    }

    /**
     * Updates a pull request branch if it is behind the base branch.
     *
     * This function compares the base and head references of a pull request to determine
     * how many commits the head is behind. If the branch is behind, it sends a request
     * to update the pull request branch using the GitHub API.
     *
     * Diagnostic output is printed to indicate whether an update was needed and performed,
     * including mergeable state, number of commits behind, and sender info.
     *
     * @param array $metadata An associative array containing metadata required to perform the update.
     *                        Must include:
     *                        - 'token' (string): The GitHub API token.
     *                        - 'compareUrl' (string): The API base URL for comparing refs.
     *                        - 'pullRequestUrl' (string): The API URL for the pull request being updated.
     * @param object $pullRequest The queued `github_pull_requests` row, re-queued after a
     *                            successful update so the checks run on the new head commit.
     * @param object $pullRequestUpdated An object representing the updated pull request data.
     *                                   Required properties:
     *                                   - base->ref (string): The base branch name.
     *                                   - head->ref (string): The head branch name.
     *                                   - head->sha (string): The SHA of the head commit.
     *                                   - mergeable_state (string): The pull request's mergeable state.
     *                                   - user->login (string): The GitHub username of the sender.
     *
     * @return void
     *
     * @throws SomeException If the `doRequestGitHub` function fails or returns an unexpected response.
     */
    private function updateBranch($metadata, $pullRequest, $pullRequestUpdated)
    {
        global $logStream;

        if (($pullRequestUpdated->draft ?? false) === true) {
            $this->trace('debug', 'PR {repo}#{pr}: draft — branch not updated', []);
            return;
        }

        $baseRef = urlencode($pullRequestUpdated->base->ref);
        $headRef = urlencode($pullRequestUpdated->head->ref);

        $compareResponse = doRequestGitHub($metadata["token"], "{$metadata["compareUrl"]}{$baseRef}...{$headRef}", null, "GET");
        if ($compareResponse->getStatusCode() >= 300) {
            $this->trace('warning', 'PR {repo}#{pr}: failed to compare {base}...{head} (HTTP {status})', ["base" => $pullRequestUpdated->base->ref, "head" => $pullRequestUpdated->head->ref, "status" => $compareResponse->getStatusCode()]);
            return;
        }
        $compare = json_decode($compareResponse->getBody());

        if ($compare->behind_by === 0) {
            $logStream?->debug(
                'PR {repo}#{pr} is up to date with its base branch',
                (new LogContext(repo: "{$pullRequest->RepositoryOwner}/{$pullRequest->RepositoryName}", pr: $pullRequest->Number, mergeable_state: $pullRequestUpdated->mergeable_state))->toArray(),
                "pull_requests",
                $pullRequest->DeliveryIdText
            );
            return;
        }

        $headRepo = ($pullRequestUpdated->head->repo->full_name ?? null);
        if ($headRepo === null) {
            $this->trace('info', 'PR {repo}#{pr}: head repository no longer exists — branch not updated', ["behind_by" => $compare->behind_by]);
            return;
        }

        $gate = new BranchUpdateGate();
        if ($gate->hasConflicts($pullRequestUpdated) === true) {
            $conflicts = [];
            $conflicts["behind_by"] = $compare->behind_by;
            $conflicts["base"] = $pullRequestUpdated->base->ref;
            $conflicts["mergeable_state"] = $pullRequestUpdated->mergeable_state;
            $conflictsMessage = 'PR {repo}#{pr}: branch {behind_by} commit(s) behind {base} '
                . 'but conflicts with it ({mergeable_state}) — branch not updated';
            $this->trace('debug', $conflictsMessage, $conflicts);
            return;
        }

        $blockingRules = $gate->blockingRules($metadata["token"], $headRepo, $pullRequestUpdated->head->ref);
        if (empty($blockingRules) === false) {
            $blocked = [];
            $blocked["behind_by"] = $compare->behind_by;
            $blocked["head_repo"] = $headRepo;
            $blocked["head"] = $pullRequestUpdated->head->ref;
            $blocked["rules"] = implode(", ", $blockingRules);
            $this->trace('info', 'PR {repo}#{pr}: branch {behind_by} commit(s) behind but {head_repo}:{head} rules forbid updating it ({rules}) — branch not updated', $blocked);
            return;
        }

        $logStream?->info(
            'PR {repo}#{pr} is {behind} commit(s) behind its base branch — updating the branch',
            (new LogContext(repo: "{$pullRequest->RepositoryOwner}/{$pullRequest->RepositoryName}", pr: $pullRequest->Number, behind: $compare->behind_by, mergeable_state: $pullRequestUpdated->mergeable_state))->toArray(),
            "pull_requests",
            $pullRequest->DeliveryIdText
        );
        $url = $metadata["pullRequestUrl"] . "/update-branch";
        $body = array("expected_head_sha" => $pullRequestUpdated->head->sha);
        // The pull request can change between reading it and this call (new conflicts, a new
        // head commit): those 422s are expected, so they're logged at debug level, not as errors.
        $handled = [BranchUpdateGate::UNPROCESSABLE];
        $updateResponse = doRequestGitHubExpecting($metadata["token"], $url, "PUT", $handled, $body);
        $updateStatus = $updateResponse->getStatusCode();
        $updateLevel = 'warning';
        if ($updateStatus === 202) {
            $updateLevel = 'info';
        } elseif ($gate->isExpectedRefusal($updateStatus, $updateResponse->getBody()) === true) {
            $updateLevel = 'debug';
        }

        $update = [];
        $update["behind_by"] = $compare->behind_by;
        $update["base"] = $pullRequestUpdated->base->ref;
        $update["head_sha"] = $pullRequestUpdated->head->sha;
        $update["status"] = $updateStatus;
        $update["reason"] = (json_decode((string) $updateResponse->getBody())->message ?? "");
        $updateMessage = 'PR {repo}#{pr}: branch {behind_by} commit(s) behind {base} '
            . '— update requested (HTTP {status}) {reason}';
        $this->trace($updateLevel, $updateMessage, $update);
        if ($updateResponse->getStatusCode() === 202) {
            $this->requeueAfterBranchUpdate($metadata, $pullRequest, $pullRequestUpdated);
        }
    }

    /**
     * Re-queues the pull request once its branch was updated. The merge commit created
     * by update-branch is authored by the bot, and the synchronize event for it isn't
     * processed, so the bot re-queues the pull request itself to get the checks running
     * on the new head commit. update-branch is asynchronous, so it waits for the new head
     * first: otherwise the worker could pick the pull request up on the old head and
     * update the branch again.
     *
     * @param array  $metadata           Metadata for the GitHub API request.
     * @param object $pullRequest        The queued `github_pull_requests` row.
     * @param object $pullRequestUpdated The pull request as fetched before the update.
     *
     * @return void
     */
    private function requeueAfterBranchUpdate(array $metadata, object $pullRequest, object $pullRequestUpdated): void
    {
        global $logStream;

        $watcher = new PullRequestHeadWatcher(sleep(...));
        $newHead = $watcher->waitForNewHead($metadata["token"], $metadata["pullRequestUrl"], $pullRequestUpdated->head->sha);
        if ($newHead === null) {
            $logStream?->warning(
                'Branch update of {repo}#{pr} requested but head still at {head} — not re-queuing',
                (new LogContext(repo: "{$pullRequest->RepositoryOwner}/{$pullRequest->RepositoryName}", pr: $pullRequest->Number, head: $pullRequestUpdated->head->sha))->toArray(),
                "pull_requests",
                $pullRequest->DeliveryIdText
            );
            return;
        }

        upsertPullRequest($pullRequest);
        $logStream?->info(
            'Branch of {repo}#{pr} updated — new head {head}, re-queued for checks',
            (new LogContext(repo: "{$pullRequest->RepositoryOwner}/{$pullRequest->RepositoryName}", pr: $pullRequest->Number, head: $newHead))->toArray(),
            "pull_requests",
            $pullRequest->DeliveryIdText
        );
    }
}
