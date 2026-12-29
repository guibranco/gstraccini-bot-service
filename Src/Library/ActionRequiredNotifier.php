<?php

namespace GuiBranco\GStracciniBot\Library;

use Throwable;

/**
 * Logs a pending actions notification for a pull request that is waiting on
 * the user, currently the version bump decision that keeps the "pull
 * request" check run `action_required`, for the website/portal to show in
 * its pending actions inbox, and withdraws it once the decision is made or
 * no longer needed. The notification is bookkeeping next to the decision
 * comment: a database failure is logged, never thrown, so the flow it
 * follows carries on regardless.
 */
class ActionRequiredNotifier
{
    use LogsToStream;

    private const LOG_CHANNEL = 'pull_requests';

    /** The title of the version bump pending action; one per pull request. */
    public const TITLE_VERSION_BUMP = "Action required: select a version bump";

    /**
     * Where the notifications are kept.
     *
     * @var NotificationStore
     */
    private NotificationStore $store;


    /**
     * Sets up the notifier.
     *
     * @param NotificationStore|null $store Where the notifications are kept (default: the database).
     */
    public function __construct(?NotificationStore $store = null)
    {
        $this->store = ($store ?? new NotificationStore());

    }//end __construct()


    /**
     * Logs the pending action of a pull request waiting on a version bump decision.
     *
     * @param string $owner          Repository owner.
     * @param string $repo           Repository name.
     * @param int    $installationId The GitHub App installation; without it, nothing is logged.
     * @param object $pullRequest    The pull request as GitHub returns it (id, number, node_id, html_url, title).
     *
     * @return bool Whether the pending action was logged.
     */
    public function notifyVersionBumpRequired(string $owner, string $repo, int $installationId, object $pullRequest): bool
    {
        $number = (int) ($pullRequest->number ?? 0);
        if ($installationId <= 0 || (string) ($pullRequest->node_id ?? "") === "") {
            return false;
        }

        try {
            $this->store->upsertUnreadPendingAction(
                new PullRequestNotification(
                    $owner,
                    $repo,
                    $installationId,
                    PullRequestNotification::TYPE_ACTION_REQUIRED,
                    self::TITLE_VERSION_BUMP,
                    $this->versionBumpMessage($pullRequest, $number),
                    $pullRequest
                )
            );

            return true;
        } catch (Throwable $e) {
            $context          = [];
            $context['repo']  = "{$owner}/{$repo}";
            $context['pr']    = $number;
            $context['error'] = $e->getMessage();
            $message          = 'Could not log the version bump pending action of {repo}#{pr}: {error}';
            $this->logToStream('warning', $message, $context);

            return false;
        }

    }//end notifyVersionBumpRequired()


    /**
     * Withdraws the version bump pending action of a pull request: its decision
     * was made, or is no longer needed. Removing the unread notification takes
     * its pending action with it.
     *
     * @param string $owner       Repository owner.
     * @param string $repo        Repository name.
     * @param object $pullRequest The pull request as GitHub returns it (number, node_id).
     *
     * @return bool Whether the store was updated (there may have been nothing to withdraw).
     */
    public function withdrawVersionBumpRequired(string $owner, string $repo, object $pullRequest): bool
    {
        $nodeId = (string) ($pullRequest->node_id ?? "");
        if ($nodeId === "") {
            return false;
        }

        try {
            $type = PullRequestNotification::TYPE_ACTION_REQUIRED;
            $this->store->deleteUnread($nodeId, $type, self::TITLE_VERSION_BUMP);

            return true;
        } catch (Throwable $e) {
            $context          = [];
            $context['repo']  = "{$owner}/{$repo}";
            $context['pr']    = (int) ($pullRequest->number ?? 0);
            $context['error'] = $e->getMessage();
            $message          = 'Could not withdraw the version bump pending action of {repo}#{pr}: {error}';
            $this->logToStream('warning', $message, $context);

            return false;
        }

    }//end withdrawVersionBumpRequired()


    /**
     * The pending action's message: the pull request and what is waiting on the user.
     *
     * @param object $pullRequest The pull request as GitHub returns it (number, title).
     * @param int    $number      The pull request's number.
     *
     * @return string
     */
    private function versionBumpMessage(object $pullRequest, int $number): string
    {
        $title   = self::escapeMarkdown(trim((string) ($pullRequest->title ?? "")));
        $subject = ($title === "") ? "Pull request #{$number}" : "\"{$title}\" (#{$number})";

        return "{$subject} is waiting on a version bump decision. "
            . "Check one of the boxes on the bot's comment to continue.";

    }//end versionBumpMessage()


    /**
     * Neutralizes Markdown image/link syntax in an untrusted pull request title
     * before it is embedded in a Markdown message, so a title cannot embed a
     * remote image that would leak a reader's address when the inbox renders it.
     *
     * @param string $title The pull request title.
     *
     * @return string The title with Markdown punctuation escaped.
     */
    private static function escapeMarkdown(string $title): string
    {
        return str_replace(
            ['\\', '!', '[', ']', '(', ')'],
            ['\\\\', '\\!', '\\[', '\\]', '\\(', '\\)'],
            $title
        );

    }//end escapeMarkdown()


}//end class
