<?php

namespace GuiBranco\GStracciniBot\Library;

use RuntimeException;

/**
 * Looks a GitHub login up (`GET /users/{login}`) to get its immutable account id.
 *
 * Used by the API when a user adds a trusted sender, and to show the built-in senders' avatars. The public endpoint
 * needs no token; since its rate limit is low, the accounts found are cached for a day (in APCu, or in a file in the
 * system temporary directory when APCu isn't available) for display. Adding a sender always looks the login up
 * afresh, so a login renamed and claimed by another account since it was cached is never stored with the old id.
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
     * Finds the account of a login, from the cache when it's there: for display only.
     *
     * @param string $login The login, e.g. `renovate[bot]`.
     *
     * @return GitHubAccount|null Null when GitHub has no such account.
     *
     * @throws RuntimeException When GitHub can't be reached or refuses the request (e.g. rate limited).
     */
    public function find(string $login): ?GitHubAccount
    {
        $cached = $this->cacheFetch(self::CACHE_PREFIX.strtolower($login));
        if ($cached instanceof GitHubAccount) {
            return $cached;
        }

        return $this->findFresh($login);

    }//end find()


    /**
     * Looks the account of a login up on GitHub now, ignoring the cache: the account that owns the login today.
     *
     * @param string $login The login, e.g. `renovate[bot]`.
     *
     * @return GitHubAccount|null Null when GitHub has no such account.
     *
     * @throws RuntimeException When GitHub can't be reached or refuses the request (e.g. rate limited).
     */
    public function findFresh(string $login): ?GitHubAccount
    {
        $cacheKey = self::CACHE_PREFIX.strtolower($login);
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

    }//end findFresh()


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
        if ($this->apcuAvailable() === true) {
            $success = false;
            $value = apcu_fetch($key, $success);
            if ($success === true && $value instanceof GitHubAccount) {
                return $value;
            }

            return null;
        }

        $entry = ($this->readFileCache()[$key] ?? null);
        if (is_array($entry) === false || ($entry["expires"] ?? 0) < time()) {
            return null;
        }

        return new GitHubAccount((int) $entry["id"], (string) $entry["login"], (string) $entry["type"]);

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
        if ($this->apcuAvailable() === true) {
            apcu_store($key, $account, self::CACHE_TTL);
            return;
        }

        $entries = $this->readFileCache();
        $entries[$key] = [
            "id"      => $account->accountId,
            "login"   => $account->login,
            "type"    => $account->type,
            "expires" => (time() + self::CACHE_TTL),
        ];
        $file = $this->cacheFile();
        $writable = (is_file($file) === true) ? is_writable($file) : is_writable(dirname($file));
        if ($writable === true) {
            file_put_contents($file, json_encode($entries), LOCK_EX);
        }

    }//end cacheStore()


    /**
     * Whether APCu can be used.
     *
     * @return boolean
     */
    private function apcuAvailable(): bool
    {
        return function_exists("apcu_enabled") === true && apcu_enabled() === true;

    }//end apcuAvailable()


    /**
     * The file cache used when APCu isn't available.
     *
     * @return string
     */
    private function cacheFile(): string
    {
        return sys_get_temp_dir()."/gstraccini-github-accounts.json";

    }//end cacheFile()


    /**
     * Reads the file cache.
     *
     * @return array<string, array> The entries, by cache key; empty when there is no readable cache.
     */
    private function readFileCache(): array
    {
        $file = $this->cacheFile();
        if (is_file($file) === false || is_readable($file) === false) {
            return [];
        }

        $entries = json_decode((string) file_get_contents($file), true);
        if (is_array($entries) === false) {
            return [];
        }

        return $entries;

    }//end readFileCache()


}//end class
