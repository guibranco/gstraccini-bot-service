<?php

/**
 * Trusted pull request senders endpoints: the GitHub accounts whose pull requests
 * the bot automatically reviews and merges once every check passes, on the
 * repositories of the signed-in user's installations.
 *
 *   GET    /v1/trusted-senders?userId=           built-in and user-added senders
 *   POST   /v1/trusted-senders?userId=           {"login": "renovate[bot]"}
 *   DELETE /v1/trusted-senders/{login}?userId=   removes a user-added sender
 *
 * The trailing slash is optional. A sender is added by login, looked up on GitHub
 * and stored with its account id, which is what the bot matches: a renamed login,
 * or another account that claims it, is never trusted. Users can't add themselves
 * (the bot already handles their own pull requests) nor organizations. The
 * built-in senders (the config's `pullRequests.autoReviewSubmitters`) are trusted
 * for everyone and can't be added or removed.
 */

use GuiBranco\GStracciniBot\Library\GitHubAccount;
use GuiBranco\GStracciniBot\Library\GitHubAccountLookup;
use GuiBranco\GStracciniBot\Library\TrustedSenders;

require_once __DIR__.'/includes/userApiBootstrap.php';
require_once $workerDir.'/Library/GitHubAccount.php';
require_once $workerDir.'/Library/GitHubAccountLookup.php';
require_once $workerDir.'/Library/TrustedSenders.php';


/**
 * Closes the connection and sends the JSON response.
 *
 * @param mysqli $mysqli     The connection.
 * @param int    $statusCode The HTTP status code.
 * @param mixed  $payload    The response body.
 *
 * @return void
 */
function respondTrustedSenders(mysqli $mysqli, int $statusCode, mixed $payload): void
{
    $mysqli->close();
    http_response_code($statusCode);
    echo json_encode($payload);

}//end respondTrustedSenders()


/**
 * The built-in senders, from the service configuration.
 *
 * @param TrustedSenders $trustedSenders The trusted senders helper.
 * @param string         $workerDir      The worker directory.
 *
 * @return string[]
 */
function loadBuiltInTrustedSenders(TrustedSenders $trustedSenders, string $workerDir): array
{
    $configFile = $workerDir.'/config/config.json';
    if (is_file($configFile) === false) {
        return [];
    }

    $config = json_decode((string) file_get_contents($configFile));
    if (is_object($config) === false) {
        return [];
    }

    return $trustedSenders->builtIn($config);

}//end loadBuiltInTrustedSenders()


/**
 * Looks a login up, telling "no such account" apart from GitHub being unreachable.
 *
 * @param GitHubAccountLookup $lookup The lookup.
 * @param string              $login  The login.
 *
 * @return GitHubAccount|null|false The account, null when GitHub has none, false when GitHub can't be reached.
 */
function lookUpTrustedSender(GitHubAccountLookup $lookup, string $login): GitHubAccount|null|false
{
    try {
        return $lookup->find($login);
    } catch (\RuntimeException $e) {
        return false;
    }

}//end lookUpTrustedSender()


/**
 * Describes a sender for the response.
 *
 * @param string      $login     The sender's login.
 * @param int|null    $accountId The sender's GitHub account id; null when unknown.
 * @param string|null $addedAt   When the user added it; null for a built-in sender.
 * @param boolean     $builtIn   Whether the sender is built in.
 *
 * @return array
 */
function describeTrustedSender(string $login, ?int $accountId, ?string $addedAt, bool $builtIn): array
{
    // By account id, the avatar of a GitHub App's [bot] account works too; by login it only works when a user
    // or an organization happens to own the app's name.
    $avatarUrl = 'https://github.com/'.rawurlencode(preg_replace('/\[bot\]$/', '', $login)).'.png?size=64';
    if ($accountId !== null) {
        $avatarUrl = (new GitHubAccount($accountId, $login, 'User'))->avatarUrl();
    }

    return [
        'login'     => $login,
        'id'        => $accountId,
        'avatarUrl' => $avatarUrl,
        'addedAt'   => $addedAt,
        'builtIn'   => $builtIn,
    ];

}//end describeTrustedSender()


/**
 * The senders the user added, oldest first.
 *
 * @param mysqli $mysqli The connection.
 * @param int    $userId The signed-in user.
 *
 * @return array<int, array{login: string, id: int|null, addedAt: string}>
 */
function fetchUserTrustedSenders(mysqli $mysqli, int $userId): array
{
    // UNIX_TIMESTAMP() is time zone independent, so the date is formatted as UTC whatever the session time zone.
    $stmt = $mysqli->prepare(
        "SELECT Login AS login, SenderId AS id, UNIX_TIMESTAMP(CreatedAt) AS addedAt
         FROM user_trusted_senders WHERE UserId = ? ORDER BY CreatedAt, Login"
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = [];
    if ($result !== false) {
        foreach ($result->fetch_all(MYSQLI_ASSOC) as $row) {
            $rows[] = [
                'login'   => $row['login'],
                'id'      => $row['id'] === null ? null : (int) $row['id'],
                'addedAt' => gmdate('Y-m-d\TH:i:s\Z', (int) $row['addedAt']),
            ];
        }

        $result->close();
    }

    $stmt->close();

    return $rows;

}//end fetchUserTrustedSenders()


/**
 * Fills in the account id of a sender added before senders were matched by id. A login GitHub no longer knows,
 * or one that can't be added any more (the user themself, an organization), keeps no id and is never trusted.
 *
 * @param mysqli              $mysqli         The connection.
 * @param TrustedSenders      $trustedSenders The trusted senders helper.
 * @param GitHubAccountLookup $lookup         The lookup.
 * @param int                 $userId         The signed-in user.
 * @param array               $row            The sender's row (login, id, addedAt).
 *
 * @return array The row, with its id (and its login as GitHub spells it) when it was filled in.
 */
function fillTrustedSenderId(
    mysqli $mysqli,
    TrustedSenders $trustedSenders,
    GitHubAccountLookup $lookup,
    int $userId,
    array $row
): array {
    $account = lookUpTrustedSender($lookup, $row['login']);
    if (($account instanceof GitHubAccount) === false || $trustedSenders->rejectionFor($account, $userId) !== null) {
        return $row;
    }

    $stmt = $mysqli->prepare(
        'UPDATE IGNORE user_trusted_senders SET SenderId = ?, Login = ?
         WHERE UserId = ? AND Login = ? AND SenderId IS NULL'
    );
    $stmt->bind_param('isis', $account->accountId, $account->login, $userId, $row['login']);
    $stmt->execute();
    $updated = $stmt->affected_rows;
    $stmt->close();

    if ($updated > 0) {
        $row['id'] = $account->accountId;
        $row['login'] = $account->login;
    }

    return $row;

}//end fillTrustedSenderId()


/**
 * The senders the user added that are not built in: a sender that became built in later is neither listed
 * twice nor counted against the user's limit.
 *
 * @param TrustedSenders $trustedSenders The trusted senders helper.
 * @param mysqli         $mysqli         The connection.
 * @param int            $userId         The signed-in user.
 * @param string[]       $builtIn        The built-in senders.
 *
 * @return array<int, array{login: string, id: int|null, addedAt: string}>
 */
function fetchUserOnlyTrustedSenders(TrustedSenders $trustedSenders, mysqli $mysqli, int $userId, array $builtIn): array
{
    $rows = [];
    foreach (fetchUserTrustedSenders($mysqli, $userId) as $row) {
        if ($trustedSenders->contains($row['login'], $builtIn) === false) {
            $rows[] = $row;
        }
    }

    return $rows;

}//end fetchUserOnlyTrustedSenders()


/**
 * Finds why an account can't be added, from GitHub's answer and the user's current list.
 *
 * @param TrustedSenders           $trustedSenders The trusted senders helper.
 * @param GitHubAccount|null|false $account        The account; null when GitHub has none, false when unreachable.
 * @param int                      $userId         The signed-in user.
 * @param string[]                 $builtIn        The built-in senders.
 * @param array                    $userAdded      The senders the user already added (built-in ones excluded).
 *
 * @return array{0: int, 1: string}|null The HTTP status and error, or null when the account can be added.
 */
function findTrustedSenderAccountError(
    TrustedSenders $trustedSenders,
    GitHubAccount|null|false $account,
    int $userId,
    array $builtIn,
    array $userAdded
): ?array {
    if ($account === false) {
        return [503, 'Unable to look the account up on GitHub right now, try again later'];
    }

    if ($account === null) {
        return [404, 'No GitHub account has this login'];
    }

    $rejection = $trustedSenders->rejectionFor($account, $userId);
    if ($rejection !== null) {
        return [400, $rejection];
    }

    if ($trustedSenders->contains($account->login, $builtIn) === true) {
        return [409, 'This sender is already trusted by default'];
    }

    $alreadyAdded = (in_array($account->accountId, array_column($userAdded, 'id'), true)
        || $trustedSenders->contains($account->login, array_column($userAdded, 'login')));
    if ($alreadyAdded === true) {
        return [409, 'This sender is already trusted'];
    }

    if (count($userAdded) >= TrustedSenders::MAX_PER_USER) {
        return [400, 'You can add up to '.TrustedSenders::MAX_PER_USER.' trusted senders'];
    }

    return null;

}//end findTrustedSenderAccountError()


$path = (parse_url(($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? '');
$matches = [];
if (preg_match('#/trusted-senders(?:/([^/]+))?/?$#', $path, $matches) !== 1) {
    respondTrustedSenders($mysqli, 404, ['error' => 'Not Found']);
    exit;
}

$loginInPath = null;
if (isset($matches[1]) === true && $matches[1] !== '') {
    $loginInPath = rawurldecode($matches[1]);
}

$method = ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$trustedSenders = new TrustedSenders();
$lookup = new GitHubAccountLookup();
$builtIn = loadBuiltInTrustedSenders($trustedSenders, $workerDir);

try {
    if ($method === 'GET' && $loginInPath === null) {
        $senders = [];
        foreach ($builtIn as $login) {
            $account = lookUpTrustedSender($lookup, $login);
            $accountId = null;
            if ($account instanceof GitHubAccount) {
                $accountId = $account->accountId;
            }

            $senders[] = describeTrustedSender($login, $accountId, null, true);
        }

        foreach (fetchUserOnlyTrustedSenders($trustedSenders, $mysqli, $userIdInt, $builtIn) as $row) {
            if ($row['id'] === null) {
                $row = fillTrustedSenderId($mysqli, $trustedSenders, $lookup, $userIdInt, $row);
            }

            $senders[] = describeTrustedSender($row['login'], $row['id'], $row['addedAt'], false);
        }

        respondTrustedSenders($mysqli, 200, $senders);
        exit;
    }

    if ($method === 'POST' && $loginInPath === null) {
        $body = json_decode((string) file_get_contents('php://input'), true);
        $login = (is_array($body) === true) ? ($body['login'] ?? null) : null;
        if (is_string($login) === true) {
            $login = ltrim(trim($login), '@');
        }

        if (is_string($login) === false || $trustedSenders->isValidLogin($login) === false) {
            respondTrustedSenders($mysqli, 400, ['error' => 'login must be a valid GitHub login']);
            exit;
        }

        if ($trustedSenders->contains($login, $builtIn) === true) {
            respondTrustedSenders($mysqli, 409, ['error' => 'This sender is already trusted by default']);
            exit;
        }

        $account = lookUpTrustedSender($lookup, $login);
        $userAdded = fetchUserOnlyTrustedSenders($trustedSenders, $mysqli, $userIdInt, $builtIn);
        $error = findTrustedSenderAccountError($trustedSenders, $account, $userIdInt, $builtIn, $userAdded);
        if ($error !== null) {
            respondTrustedSenders($mysqli, $error[0], ['error' => $error[1]]);
            exit;
        }

        $stmt = $mysqli->prepare('INSERT IGNORE INTO user_trusted_senders (UserId, SenderId, Login) VALUES (?, ?, ?)');
        $stmt->bind_param('iis', $userIdInt, $account->accountId, $account->login);
        $stmt->execute();
        $inserted = $stmt->affected_rows;
        $stmt->close();

        if ($inserted < 1) {
            // Added by a concurrent request since the duplicate check.
            respondTrustedSenders($mysqli, 409, ['error' => 'This sender is already trusted']);
            exit;
        }

        $added = describeTrustedSender($account->login, $account->accountId, gmdate('Y-m-d\TH:i:s\Z'), false);
        respondTrustedSenders($mysqli, 201, $added);
        exit;
    }

    if ($method === 'DELETE' && $loginInPath !== null) {
        if ($trustedSenders->contains($loginInPath, $builtIn) === true) {
            respondTrustedSenders($mysqli, 400, ['error' => 'Built-in trusted senders can\'t be removed']);
            exit;
        }

        $stmt = $mysqli->prepare('DELETE FROM user_trusted_senders WHERE UserId = ? AND Login = ?');
        $stmt->bind_param('is', $userIdInt, $loginInPath);
        $stmt->execute();
        $deleted = $stmt->affected_rows;
        $stmt->close();

        if ($deleted < 1) {
            respondTrustedSenders($mysqli, 404, ['error' => 'Trusted sender not found']);
            exit;
        }

        respondTrustedSenders($mysqli, 200, ['status' => 'deleted']);
        exit;
    }
} catch (\Exception $e) {
    respondTrustedSenders($mysqli, 503, ['error' => 'Database unavailable']);
    exit;
}//end try

header('Allow: '.($loginInPath === null ? 'GET, POST' : 'DELETE'));
respondTrustedSenders($mysqli, 405, ['error' => 'Method Not Allowed']);
