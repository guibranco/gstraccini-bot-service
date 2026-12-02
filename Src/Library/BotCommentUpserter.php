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

    /** Pages looked through for the existing comment (3,000 comments). */
    private const MAX_PAGES = 30;

    public const CREATED   = "created";
    public const UPDATED   = "updated";
    public const UNCHANGED = "unchanged";

    /**
     * The login of the bot whose comment is kept, e.g. `gstraccini[bot]`; null for any bot.
     *
     * @var string|null
     */
    private ?string $botLogin;


    /**
     * Sets up the upserter.
     *
     * @param string|null $botLogin The login of the bot whose comment is kept, e.g. `gstraccini[bot]`.
     *                              Without one, a comment by any bot holding the marker is kept.
     */
    public function __construct(?string $botLogin = null)
    {
        $this->botLogin = $botLogin;

    }//end __construct()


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
     * @throws GitHubRequestException When GitHub refuses the comment, or the comments are too many to look through.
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
     * The first comment posted by this bot whose body holds the marker. Comments by people and by
     * other bots are skipped: the bot can't edit them, and one quoting the marker mustn't stand in
     * for the bot's own.
     *
     * @param string $token       The installation token.
     * @param string $commentsUrl The comments endpoint.
     * @param string $marker      The marker.
     *
     * @return object|null Null when the last page was reached without finding it.
     *
     * @throws GitHubRequestException When the comments run past MAX_PAGES: posting then could duplicate it.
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
                if ($this->isOwnComment($comment) === true && str_contains(($comment->body ?? ""), $marker) === true) {
                    return $comment;
                }
            }

            if (count($comments) < self::PER_PAGE) {
                return null;
            }
        }

        throw new GitHubRequestException("Looked through ".(self::MAX_PAGES * self::PER_PAGE)." comments without reaching the last one: not posting {$marker}, it could already be there");

    }//end find()


    /**
     * Whether a comment was posted by this bot (or, without a login, by any bot).
     *
     * @param object $comment The comment, as GitHub lists it.
     *
     * @return bool
     */
    private function isOwnComment(object $comment): bool
    {
        if (strtolower(($comment->user->type ?? "")) !== "bot") {
            return false;
        }

        if ($this->botLogin === null) {
            return true;
        }

        return strcasecmp(($comment->user->login ?? ""), $this->botLogin) === 0;

    }//end isOwnComment()


}//end class
