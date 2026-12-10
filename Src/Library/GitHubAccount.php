<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * A GitHub account (user, bot or organization) as GitHub reports it.
 */
final class GitHubAccount
{


    /**
     * Holds the account.
     *
     * @param int    $accountId The immutable account id.
     * @param string $login     The current login, as GitHub spells it.
     * @param string $type      `User`, `Bot` or `Organization`.
     *
     * @return void
     */
    public function __construct(
        public readonly int $accountId,
        public readonly string $login,
        public readonly string $type
    ) {

    }//end __construct()


    /**
     * The account's avatar, by id: works for users and `[bot]` accounts alike, whatever the login.
     *
     * @param int $size The size in pixels.
     *
     * @return string
     */
    public function avatarUrl(int $size = 64): string
    {
        return "https://avatars.githubusercontent.com/u/{$this->accountId}?v=4&s={$size}";

    }//end avatarUrl()


}//end class
