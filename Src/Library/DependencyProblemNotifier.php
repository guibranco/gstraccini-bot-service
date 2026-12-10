<?php

namespace GuiBranco\GStracciniBot\Library;

use Throwable;

/**
 * Logs a "📦 Dependency problem" notification for a pull request whose workflow run
 * failed because of a dependency, for the website/portal to show, and withdraws it when
 * a later failure of that workflow isn't a dependency problem. The notification is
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
                    $pullRequest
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


    /**
     * Withdraws the unread notification of a pull request with that title: its workflow failed again,
     * for another reason than a dependency.
     *
     * @param string $owner       Repository owner.
     * @param string $repo        Repository name.
     * @param object $pullRequest The pull request as GitHub returns it (number, node_id).
     * @param string $title       The notification's title.
     *
     * @return bool Whether the store was updated (there may have been nothing to withdraw).
     */
    public function withdraw(string $owner, string $repo, object $pullRequest, string $title): bool
    {
        try {
            $type = PullRequestNotification::TYPE_DEPENDENCY_PROBLEM;
            $this->store->deleteUnread((string) ($pullRequest->node_id ?? ""), $type, $title);

            return true;
        } catch (Throwable $e) {
            $context          = [];
            $context['repo']  = "{$owner}/{$repo}";
            $context['pr']    = (int) ($pullRequest->number ?? 0);
            $context['error'] = $e->getMessage();
            $message          = 'Could not withdraw the dependency problem notification of {repo}#{pr}: {error}';
            $this->logToStream('warning', $message, $context);

            return false;
        }

    }//end withdraw()


}//end class
