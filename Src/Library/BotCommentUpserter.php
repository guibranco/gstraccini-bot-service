<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * Keeps one bot comment per marker on an issue or pull request: posts it the
 * first time, edits it when its body changes, and leaves it alone otherwise.
 */
class BotCommentUpserter
{
    /** Comments asked for per page, the most GitHub returns. */
    private const PER_PAGE = 100;

    /** Pages looked through for the existing comment (1,000 comments). */
    private const MAX_PAGES = 10;

    public const CREATED   = "created";
    public const UPDATED   = "updated";
    public const UNCHANGED = "unchanged";


    /**
     * Posts or updates the comment holding the marker.
     *
     * @param string $token       The installation token.
     * @param string $commentsUrl The comments endpoint, `repos/{owner}/{repo}/issues/{number}/comments`.
     * @param string $repoPrefix  The repository's API path, `repos/{owner}/{repo}`.
     * @param string $marker      The marker that identifies the comment; the body must hold it.
     * @param string $body        The comment.
     *
     * @return string One of CREATED, UPDATED or UNCHANGED.
     *
     * @throws GitHubRequestException When GitHub refuses the comment.
     */
    public function upsert(string $token, string $commentsUrl, string $repoPrefix, string $marker, string $body): string
    {
        $existing = $this->find($token, $commentsUrl, $marker);
        if ($existing === null) {
            $status = doRequestGitHub($token, $commentsUrl, ["body" => $body], "POST")->getStatusCode();
            if ($status < 200 || $status >= 300) {
                throw new GitHubRequestException("Could not post the comment {$marker} (HTTP {$status})");
            }

            return self::CREATED;
        }

        if (trim((string) $existing->body) === trim($body)) {
            return self::UNCHANGED;
        }

        $status = doRequestGitHub($token, "{$repoPrefix}/issues/comments/{$existing->id}", ["body" => $body], "PATCH")->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw new GitHubRequestException("Could not update the comment {$marker} (HTTP {$status})");
        }

        return self::UPDATED;

    }//end upsert()


    /**
     * The first comment posted by a bot whose body holds the marker. Comments by people are
     * skipped: the bot can't edit them, and one quoting the marker mustn't stand in for the bot's.
     *
     * @param string $token       The installation token.
     * @param string $commentsUrl The comments endpoint.
     * @param string $marker      The marker.
     *
     * @return object|null
     */
    private function find(string $token, string $commentsUrl, string $marker): ?object
    {
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $response = doRequestGitHub($token, sprintf("%s?per_page=%d&page=%d", $commentsUrl, self::PER_PAGE, $page), null, "GET");
            $response->ensureSuccessStatus();
            $comments = json_decode($response->getBody());
            if (is_array($comments) === false) {
                return null;
            }

            foreach ($comments as $comment) {
                if (strtolower(($comment->user->type ?? "")) === "bot" && str_contains(($comment->body ?? ""), $marker) === true) {
                    return $comment;
                }
            }

            if (count($comments) < self::PER_PAGE) {
                return null;
            }
        }

        return null;

    }//end find()


}//end class
