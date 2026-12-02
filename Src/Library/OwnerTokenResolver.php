<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * Finds the user token to act as a person on an installation's repositories.
 *
 * The token comes from the database: the `GitHub` integration (stored
 * encrypted in `user_integrations`, added through the integrations API) of a
 * user mapped to the installation in `user_installations`. When several users
 * of the installation have one, the user whose login is the repository owner
 * wins, then the most recently updated integration.
 *
 * While no user of the installation has stored a token, the service-wide
 * `$gitHubUserToken` secret (with `ownerHandler` from the config as its login)
 * is used instead, so nothing changes until a token is stored. Once every
 * owner has stored theirs, the USER_TOKEN secret can be removed.
 */
class OwnerTokenResolver extends IntegrationKeyResolver
{
    /**
     * The `user_integrations.Provider` value holding a user's GitHub token.
     */
    public const PROVIDER = "GitHub";

    /**
     * The stored tokens handed out by resolve() in this process, keyed by
     * their SHA-256, so a GitHub error on one can be recorded on its
     * integration whatever request it was used for.
     *
     * @var array<string, IntegrationKey>
     */
    private static array $issued = [];

    /**
     * The stored (encrypted) values of the tokens in $issued, by the same keys.
     *
     * @var array<string, string>
     */
    private static array $issuedEncrypted = [];

    /**
     * The service-wide token; the global `$gitHubUserToken` when null.
     *
     * @var string|null
     */
    private ?string $fallbackToken;

    /**
     * The login of the fallback token; `ownerHandler` from the config when null.
     *
     * @var string|null
     */
    private ?string $fallbackLogin;


    /**
     * Sets up the resolver. Pass nulls to use the configured key, secret and owner.
     *
     * @param CryptoHelper|null $crypto        Decrypts stored tokens.
     * @param string|null       $fallbackToken The service-wide token.
     * @param string|null       $fallbackLogin The login of the service-wide token.
     *
     * @return void
     */
    public function __construct(?CryptoHelper $crypto, ?string $fallbackToken, ?string $fallbackLogin)
    {
        parent::__construct(self::PROVIDER, $crypto, "owner_token");
        $this->fallbackToken = $fallbackToken;
        $this->fallbackLogin = $fallbackLogin;

    }//end __construct()


    /**
     * Resolves the owner credentials for an installation.
     *
     * @param int    $installationId  The installation the repository belongs to.
     * @param string $repositoryOwner The login owning the repository, preferred among the installation's users.
     *
     * @return OwnerCredentials|null Null when neither a stored token nor the fallback is available.
     */
    public function resolve(int $installationId, string $repositoryOwner): ?OwnerCredentials
    {
        // A database failure must not stop the pull request: find() returns null and the fallback is tried instead.
        $stored = $this->find($installationId, $repositoryOwner);
        if ($stored !== null) {
            $hash = hash("sha256", $stored->key);
            self::$issued[$hash] = $stored;
            self::$issuedEncrypted[$hash] = $this->lastEncryptedKey;
            return new OwnerCredentials($stored->key, $stored->login, OwnerCredentials::SOURCE_DATABASE);
        }

        return $this->fallback();

    }//end resolve()


    /**
     * Records a GitHub error answered to a request made with a stored token,
     * on the integration the token came from, so the portal shows the error
     * and its date. Nothing is recorded for other tokens (the installation
     * token, the fallback secret) nor for errors that don't concern the token.
     *
     * * HTTP 401: the token was revoked or expired — marked as an error and no longer used.
     * * HTTP 403 (not a rate limit): the token lacks a permission — the error is recorded, the token is kept.
     *
     * @param string $token      The token the request was made with.
     * @param int    $statusCode The HTTP status GitHub answered.
     * @param string $error      The GitHub error message.
     *
     * @return bool Whether the error was recorded on a stored integration.
     */
    public function recordGitHubError(string $token, int $statusCode, string $error): bool
    {
        if ($statusCode !== 401 && $statusCode !== 403) {
            return false;
        }

        if ($statusCode === 403 && stripos($error, "rate limit") !== false) {
            return false;
        }

        $hash = hash("sha256", $token);
        $stored = (self::$issued[$hash] ?? null);
        if ($stored === null) {
            return false;
        }

        $encryptedKey = self::$issuedEncrypted[$hash];
        $disable = ($statusCode === 401);
        if ($disable === true) {
            // A rejected token is not handed out again: the next resolve() reads the database.
            unset(self::$issued[$hash], self::$issuedEncrypted[$hash]);
        }

        $this->recordRequestFailure($stored, $encryptedKey, $error, $disable);
        return true;

    }//end recordGitHubError()


    /**
     * Forgets the stored tokens handed out so far (for tests).
     *
     * @return void
     */
    public function forgetIssuedTokens(): void
    {
        self::$issued = [];
        self::$issuedEncrypted = [];

    }//end forgetIssuedTokens()


    /**
     * The service-wide token, while no user of the installation has stored one.
     *
     * @return OwnerCredentials|null Null when the secret or the owner login isn't configured.
     */
    private function fallback(): ?OwnerCredentials
    {
        global $gitHubUserToken;

        $token = ($this->fallbackToken ?? $gitHubUserToken ?? "");
        $login = $this->fallbackLogin;
        if ($login === null) {
            $login = (loadConfig()->ownerHandler ?? "");
        }

        if (empty($token) === true || empty($login) === true) {
            return null;
        }

        return new OwnerCredentials($token, $login, OwnerCredentials::SOURCE_FALLBACK);

    }//end fallback()


}//end class
