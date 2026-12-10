<?php

namespace GuiBranco\GStracciniBot\Library;

use RuntimeException;

/**
 * Looks a GitHub login up (`GET /users/{login}`) to get its immutable account id.
 *
 * Used by the API when a user adds a trusted sender. The public endpoint needs no token; the accounts found are
 * cached in APCu, when available, since an id never changes and the unauthenticated rate limit is low.
 */
class GitHubAccountLookup
{
    /**
     * How long a found account stays cached, in seconds (a login can be renamed, so not forever).
     */
    private const CACHE_TTL = 86400;

    /**
     * The APCu key prefix.
     */
    private const CACHE_PREFIX = "gstraccini:github-account:";


    /**
     * Finds the account of a login.
     *
     * @param string $login The login, e.g. `renovate[bot]`.
     *
     * @return GitHubAccount|null Null when GitHub has no such account.
     *
     * @throws RuntimeException When GitHub can't be reached or refuses the request (e.g. rate limited).
     */
    public function find(string $login): ?GitHubAccount
    {
        $cacheKey = self::CACHE_PREFIX.strtolower($login);
        $cached = $this->cacheFetch($cacheKey);
        if ($cached instanceof GitHubAccount) {
            return $cached;
        }

        [$status, $body] = $this->fetch("https://api.github.com/users/".rawurlencode($login));
        if ($status === 404) {
            return null;
        }

        if ($status !== 200) {
            throw new RuntimeException("GitHub answered HTTP {$status} looking up {$login}");
        }

        $data = json_decode($body, true);
        if (is_array($data) === false || isset($data["id"], $data["login"]) === false) {
            throw new RuntimeException("GitHub returned an unexpected body looking up {$login}");
        }

        $account = new GitHubAccount((int) $data["id"], (string) $data["login"], (string) ($data["type"] ?? "User"));
        $this->cacheStore($cacheKey, $account);

        return $account;

    }//end find()


    /**
     * Sends the GET request.
     *
     * @param string $url The URL.
     *
     * @return array{0: int, 1: string} The HTTP status (0 when the request failed) and the body.
     */
    protected function fetch(string $url): array
    {
        $curl = curl_init($url);
        curl_setopt_array(
            $curl,
            [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 10,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_HTTPHEADER     => [
                    "Accept: application/vnd.github+json",
                    "User-Agent: gstraccini-bot-service (+https://github.com/guibranco/gstraccini-bot-service/)",
                ],
            ]
        );
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        return [$status, is_string($body) ? $body : ""];

    }//end fetch()


    /**
     * Reads a cached account.
     *
     * @param string $key The cache key.
     *
     * @return GitHubAccount|null
     */
    protected function cacheFetch(string $key): ?GitHubAccount
    {
        if (function_exists("apcu_enabled") === false || apcu_enabled() === false) {
            return null;
        }

        $success = false;
        $value = apcu_fetch($key, $success);
        if ($success === true && $value instanceof GitHubAccount) {
            return $value;
        }

        return null;

    }//end cacheFetch()


    /**
     * Caches an account.
     *
     * @param string        $key     The cache key.
     * @param GitHubAccount $account The account.
     *
     * @return void
     */
    protected function cacheStore(string $key, GitHubAccount $account): void
    {
        if (function_exists("apcu_enabled") === true && apcu_enabled() === true) {
            apcu_store($key, $account, self::CACHE_TTL);
        }

    }//end cacheStore()


}//end class
