<?php

namespace GuiBranco\GStracciniBot\Library;

use Throwable;

/**
 * Logs a "📦 Dependency problem" notification for a pull request whose workflow run
 * failed because of a dependency, for the website/portal to show. The notification is
 * bookkeeping next to the pull request comment: a database failure is logged, never
 * thrown, so the comment flow carries on regardless.
 */
class DependencyProblemNotifier
{
    use LogsToStream;

    private const LOG_CHANNEL = 'workflow_runs';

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
     * Logs the notification of a pull request.
     *
     * @param string $owner          Repository owner.
     * @param string $repo           Repository name.
     * @param int    $installationId The GitHub App installation.
     * @param object $pullRequest    The pull request as GitHub returns it (id, number, node_id, html_url).
     * @param string $title          The notification's title.
     * @param string $message        The notification's message, in Markdown.
     *
     * @return bool Whether it was logged.
     */
    public function notify(string $owner, string $repo, int $installationId, object $pullRequest, string $title, string $message): bool
    {
        $number = (int) ($pullRequest->number ?? 0);

        try {
            $this->store->upsertUnread(
                new PullRequestNotification(
                    $owner,
                    $repo,
                    $installationId,
                    PullRequestNotification::TYPE_DEPENDENCY_PROBLEM,
                    $title,
                    $message,
                    (string) ($pullRequest->html_url ?? "https://github.com/{$owner}/{$repo}/pull/{$number}"),
                    (int) ($pullRequest->id ?? 0),
                    $number,
                    (string) ($pullRequest->node_id ?? "")
                )
            );

            return true;
        } catch (Throwable $e) {
            $context          = [];
            $context['repo']  = "{$owner}/{$repo}";
            $context['pr']    = $number;
            $context['error'] = $e->getMessage();
            $this->logToStream('warning', 'Could not log the dependency problem notification of {repo}#{pr}: {error}', $context);

            return false;
        }

    }//end notify()


}//end class
