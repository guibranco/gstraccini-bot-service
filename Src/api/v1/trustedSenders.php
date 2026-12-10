<?php

/**
 * Trusted pull request senders endpoints: the GitHub logins whose pull requests
 * the bot automatically reviews and merges once every check passes, on the
 * repositories of the signed-in user's installations.
 *
 *   GET    /v1/trusted-senders?userId=           built-in and user-added senders
 *   POST   /v1/trusted-senders?userId=           {"login": "renovate[bot]"}
 *   DELETE /v1/trusted-senders/{login}?userId=   removes a user-added sender
 *
 * The trailing slash is optional. The built-in senders (the config's
 * `pullRequests.autoReviewSubmitters`) are trusted for everyone and can't be
 * added or removed.
 */

use GuiBranco\GStracciniBot\Library\TrustedSenders;

require_once __DIR__.'/includes/userApiBootstrap.php';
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
 * Describes a sender for the response.
 *
 * @param string      $login   The sender's login.
 * @param string|null $addedAt When the user added it; null for a built-in sender.
 * @param boolean     $builtIn Whether the sender is built in.
 *
 * @return array
 */
function describeTrustedSender(string $login, ?string $addedAt, bool $builtIn): array
{
    $avatarLogin = preg_replace('/\[bot\]$/', '', $login);

    return [
        'login'     => $login,
        'avatarUrl' => 'https://github.com/'.rawurlencode($avatarLogin).'.png?size=64',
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
 * @return array<int, array{login: string, addedAt: string}>
 */
function fetchUserTrustedSenders(mysqli $mysqli, int $userId): array
{
    // UNIX_TIMESTAMP() is time zone independent, so the date is formatted as UTC whatever the session time zone.
    $stmt = $mysqli->prepare(
        "SELECT Login AS login, UNIX_TIMESTAMP(CreatedAt) AS addedAt
         FROM user_trusted_senders WHERE UserId = ? ORDER BY CreatedAt, Login"
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = [];
    if ($result !== false) {
        foreach ($result->fetch_all(MYSQLI_ASSOC) as $row) {
            $rows[] = ['login' => $row['login'], 'addedAt' => gmdate('Y-m-d\TH:i:s\Z', (int) $row['addedAt'])];
        }

        $result->close();
    }

    $stmt->close();

    return $rows;

}//end fetchUserTrustedSenders()


/**
 * Finds why a sender can't be added, from the requested login and the current lists.
 *
 * @param TrustedSenders $trustedSenders The trusted senders helper.
 * @param mixed          $login          The requested login.
 * @param string[]       $builtIn        The built-in senders.
 * @param string[]       $userAdded      The senders the user already added (built-in ones excluded).
 *
 * @return array{0: int, 1: string}|null The HTTP status and error, or null when the sender can be added.
 */
function findTrustedSenderAddError(
    TrustedSenders $trustedSenders,
    mixed $login,
    array $builtIn,
    array $userAdded
): ?array {
    if (is_string($login) === false || $trustedSenders->isValidLogin($login) === false) {
        return [400, 'login must be a valid GitHub login'];
    }

    if ($trustedSenders->contains($login, $builtIn) === true) {
        return [409, 'This sender is already trusted by default'];
    }

    if ($trustedSenders->contains($login, $userAdded) === true) {
        return [409, 'This sender is already trusted'];
    }

    if (count($userAdded) >= TrustedSenders::MAX_PER_USER) {
        return [400, 'You can add up to '.TrustedSenders::MAX_PER_USER.' trusted senders'];
    }

    return null;

}//end findTrustedSenderAddError()


/**
 * The senders the user added that are not built in: a sender that became built in later is neither listed
 * twice nor counted against the user's limit.
 *
 * @param TrustedSenders $trustedSenders The trusted senders helper.
 * @param mysqli         $mysqli         The connection.
 * @param int            $userId         The signed-in user.
 * @param string[]       $builtIn        The built-in senders.
 *
 * @return array<int, array{login: string, addedAt: string}>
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
$builtIn = loadBuiltInTrustedSenders($trustedSenders, $workerDir);

try {
    if ($method === 'GET' && $loginInPath === null) {
        $senders = [];
        foreach ($builtIn as $login) {
            $senders[] = describeTrustedSender($login, null, true);
        }

        foreach (fetchUserOnlyTrustedSenders($trustedSenders, $mysqli, $userIdInt, $builtIn) as $row) {
            $senders[] = describeTrustedSender($row['login'], $row['addedAt'], false);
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

        $userAdded = array_column(fetchUserOnlyTrustedSenders($trustedSenders, $mysqli, $userIdInt, $builtIn), 'login');
        $error = findTrustedSenderAddError($trustedSenders, $login, $builtIn, $userAdded);
        if ($error !== null) {
            respondTrustedSenders($mysqli, $error[0], ['error' => $error[1]]);
            exit;
        }

        $stmt = $mysqli->prepare('INSERT IGNORE INTO user_trusted_senders (UserId, Login) VALUES (?, ?)');
        $stmt->bind_param('is', $userIdInt, $login);
        $stmt->execute();
        $inserted = $stmt->affected_rows;
        $stmt->close();

        if ($inserted < 1) {
            // Added by a concurrent request since the duplicate check.
            respondTrustedSenders($mysqli, 409, ['error' => 'This sender is already trusted']);
            exit;
        }

        respondTrustedSenders($mysqli, 201, describeTrustedSender($login, gmdate('Y-m-d\TH:i:s\Z'), false));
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
