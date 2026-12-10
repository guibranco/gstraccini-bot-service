<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * Whether the users of an installation trusted a pull request sender, and which ones.
 */
final class TrustedSenderMatch
{


    /**
     * Holds the match.
     *
     * @param boolean  $trusted   Whether at least one active user of the installation trusted the sender.
     * @param string[] $trustedBy The logins of those users (users without a known login are left out).
     *
     * @return void
     */
    public function __construct(
        public readonly bool $trusted,
        public readonly array $trustedBy
    ) {

    }//end __construct()


    /**
     * Whether the given login is one of the users who trusted the sender, ignoring case.
     *
     * @param string|null $login The login, e.g. the owner of the token about to approve.
     *
     * @return boolean
     */
    public function isTrustedBy(?string $login): bool
    {
        if ($login === null || $login === "") {
            return false;
        }

        foreach ($this->trustedBy as $candidate) {
            if (strcasecmp($candidate, $login) === 0) {
                return true;
            }
        }

        return false;

    }//end isTrustedBy()


}//end class
