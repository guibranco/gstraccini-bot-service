<?php

namespace GuiBranco\GStracciniBot\Library;

use DateTimeImmutable;
use Throwable;

/**
 * Keeps a "⚔️ Merge conflict needs manual resolution" pending action (and its
 * notification) for the pull requests whose conflicts won't clear on their own:
 *
 * - a pull request of anyone other than Dependabot or Depfu: nobody but a person
 *   can resolve it;
 * - a Dependabot or Depfu pull request whose recreate requests were never
 *   acknowledged, so the bot stopped asking (RecreateRequestStatus::GAVE_UP);
 * - a Dependabot or Depfu pull request that acknowledged a recreate request but
 *   still conflicts on the same head commit a day later (a recreate replaces the
 *   head commit, so the request went nowhere).
 *
 * A Dependabot or Depfu pull request whose recreate request is still in flight
 * gets no item: the bot is handling it. The item is withdrawn once the pull
 * request no longer conflicts, when the recreate machinery takes over again
 * (e.g. a new head commit), and, through the existing clean-up, when it closes.
 */
class MergeConflictTracker
{
    use LogsToStream;

    private const LOG_CHANNEL = 'pull_requests';

    /** Seconds after an acknowledged recreate request a pull request still conflicting on the same commit counts as stalled. */
    public const STALLED_AFTER_SECONDS = 86400;

    /**
     * Where the notifications and pending actions are kept.
     *
     * @var NotificationStore
     */
    private NotificationStore $store;


    /**
     * Sets up the tracker.
     *
     * @param NotificationStore|null $store Where the items are kept (default: the database).
     */
    public function __construct(?NotificationStore $store=null)
    {
        $this->store = ($store ?? new NotificationStore());

    }//end __construct()


    /**
     * Whether a login is one of the dependency bots asked to recreate their pull requests.
     *
     * @param string $login The pull request's author.
     *
     * @return bool
     */
    public function isDependencyBot(string $login): bool
    {
        return $this->dependencyBotName($login) !== null;

    }//end isDependencyBot()


    /**
     * The display name of a dependency bot asked to recreate its own pull requests.
     *
     * @param string $login The pull request's author.
     *
     * @return string|null Null when the login is not one of them.
     */
    private function dependencyBotName(string $login): ?string
    {
        return match ($login) {
            "dependabot[bot]" => "Dependabot",
            "depfu[bot]" => "Depfu",
            default => null,
        };

    }//end dependencyBotName()


    /**
     * Why a conflicting pull request needs someone, or null while the dependency bot is handling it.
     *
     * @param string                     $author   The pull request's author.
     * @param RecreateRequestStatus|null $recreate Where the recreate request stood (dependency bots only).
     * @param DateTimeImmutable          $now      The moment it is evaluated at.
     *
     * @return string|null One of the MergeConflictNotification::REASON_* constants.
     */
    public function reason(string $author, ?RecreateRequestStatus $recreate, DateTimeImmutable $now): ?string
    {
        if ($this->isDependencyBot($author) === false) {
            return MergeConflictNotification::REASON_AUTHOR;
        }

        $status  = $recreate?->status();
        $stalled = ($status === RecreateRequestStatus::ACKNOWLEDGED && $this->isStalled($recreate->lastRequestedAt(), $now) === true);

        return match (true) {
            $status === RecreateRequestStatus::GAVE_UP => MergeConflictNotification::REASON_RECREATE_UNANSWERED,
            $stalled => MergeConflictNotification::REASON_RECREATE_STALLED,
            default => null,
        };

    }//end reason()


    /**
     * Logs (or refreshes) the pending action of a conflicting pull request, or withdraws it while the
     * dependency bot is handling the conflict. A database failure is logged, not thrown: the pull
     * request's other handling carries on.
     *
     * @param string                     $owner          Repository owner.
     * @param string                     $repo           Repository name.
     * @param int                        $installationId The GitHub App installation.
     * @param object                     $pullRequest    The pull request as GitHub returns it (id, number, node_id,
     *                                                   html_url, title, base).
     * @param string                     $author         Its author (`dependabot[bot]`, `depfu[bot]` or anyone else).
     * @param RecreateRequestStatus|null $recreate       Where the recreate request stood (dependency bots only).
     * @param DateTimeImmutable          $now            The moment it is evaluated at.
     *
     * @return string|null The reason the item was logged for, null when there is none.
     */
    public function track(string $owner, string $repo, int $installationId, object $pullRequest, string $author, ?RecreateRequestStatus $recreate, DateTimeImmutable $now): ?string
    {
        $reason = $this->reason($author, $recreate, $now);
        if ($reason === null) {
            $this->resolve($owner, $repo, $pullRequest);
            return null;
        }

        $number       = (int) ($pullRequest->number ?? 0);
        $notification = new MergeConflictNotification(
            $owner,
            $repo,
            $installationId,
            $this->url($owner, $repo, $pullRequest),
            "#{$number} has merge conflicts that need manual resolution",
            $this->message($pullRequest, $author, $reason, $recreate),
            (int) ($pullRequest->id ?? 0),
            $number,
            (string) ($pullRequest->node_id ?? "")
        );

        try {
            $this->store->upsertUnreadPendingAction($notification);
        } catch (Throwable $e) {
            $context = (new LogContext(repo: "{$owner}/{$repo}", pr: $number))->withError($e);
            $this->logToStream('warning', 'Could not log the merge conflict pending action of {repo}#{pr}: {error}', $context->toArray());

            return null;
        }

        return $reason;

    }//end track()


    /**
     * Withdraws the pending action of a pull request that no longer needs someone for its conflicts.
     * A database failure is logged, not thrown.
     *
     * @param string $owner       Repository owner.
     * @param string $repo        Repository name.
     * @param object $pullRequest The pull request as GitHub returns it (number, html_url).
     *
     * @return bool Whether the store was updated (there may have been nothing to withdraw).
     */
    public function resolve(string $owner, string $repo, object $pullRequest): bool
    {
        try {
            $this->store->deleteUnreadPendingAction($this->url($owner, $repo, $pullRequest), MergeConflictNotification::TYPE);

            return true;
        } catch (Throwable $e) {
            $context = (new LogContext(repo: "{$owner}/{$repo}", pr: (int) ($pullRequest->number ?? 0)))->withError($e);
            $this->logToStream('warning', 'Could not withdraw the merge conflict pending action of {repo}#{pr}: {error}', $context->toArray());

            return false;
        }

    }//end resolve()


    /**
     * Whether an acknowledged request is old enough for the recreate to have happened.
     * A request whose date can't be read is never stalled.
     *
     * @param string|null       $lastRequestedAt When the last request was posted.
     * @param DateTimeImmutable $now             The moment it is evaluated at.
     *
     * @return bool
     */
    private function isStalled(?string $lastRequestedAt, DateTimeImmutable $now): bool
    {
        if ($lastRequestedAt === null) {
            return false;
        }

        $requestedAt = strtotime($lastRequestedAt);
        if ($requestedAt === false) {
            return false;
        }

        return ($now->getTimestamp() - $requestedAt) >= self::STALLED_AFTER_SECONDS;

    }//end isStalled()


    /**
     * The pull request's link, which identifies its item.
     *
     * @param string $owner       Repository owner.
     * @param string $repo        Repository name.
     * @param object $pullRequest The pull request.
     *
     * @return string
     */
    private function url(string $owner, string $repo, object $pullRequest): string
    {
        $number = (int) ($pullRequest->number ?? 0);

        return (string) ($pullRequest->html_url ?? "https://github.com/{$owner}/{$repo}/pull/{$number}");

    }//end url()


    /**
     * The item's message, in Markdown.
     *
     * @param object                     $pullRequest The pull request.
     * @param string                     $author      Its author.
     * @param string                     $reason      Why it needs someone.
     * @param RecreateRequestStatus|null $recreate    Where the recreate request stood.
     *
     * @return string
     */
    private function message(object $pullRequest, string $author, string $reason, ?RecreateRequestStatus $recreate): string
    {
        $number = (int) ($pullRequest->number ?? 0);
        $about  = "Pull request #{$number}";
        if (empty($pullRequest->title) === false) {
            $about .= " ({$pullRequest->title})";
        }

        $base = (string) ($pullRequest->base->ref ?? "");
        $with = "";
        if ($base !== "") {
            $with = " with `{$base}`";
        }

        if ($reason === MergeConflictNotification::REASON_AUTHOR) {
            $byAuthor = "";
            if ($author !== "") {
                $byAuthor = " by @{$author}";
            }

            return "{$about}{$byAuthor} has merge conflicts{$with}. Resolve them locally or in GitHub's conflict editor, or ask the author to.";
        }

        $bot      = ($this->dependencyBotName($author) ?? "The dependency bot");
        $command  = "@".strtolower($bot)." recreate";
        $since    = "";
        $lastAt   = $recreate?->lastRequestedAt();
        $requests = ($recreate?->requests() ?? 0);
        if ($lastAt !== null) {
            $since = " (last on {$lastAt})";
        }

        if ($reason === MergeConflictNotification::REASON_RECREATE_STALLED) {
            return "{$about} has merge conflicts{$with}. {$bot} acknowledged the `{$command}` request{$since} but never recreated it. Resolve the conflicts by hand, or close it so {$bot} opens a new one.";
        }

        return "{$about} has merge conflicts{$with}. {$bot} never acknowledged the {$requests} `{$command}` requests{$since}, so GStraccini stopped asking. Resolve the conflicts by hand, or close it so {$bot} opens a new one.";

    }//end message()


}//end class
