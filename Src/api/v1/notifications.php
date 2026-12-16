<?php

// Notifications endpoint - lists the user's notifications for the UI (those of their
// installations' repositories, and their own, e.g. integration errors), unread by
// default or read / all with ?status=, and lets the UI flag a specific one as read.

header('Content-Type: application/json');

$apiSecretsFile = __DIR__ . '/secrets/api.secrets.php';
if (file_exists($apiSecretsFile)) {
    require_once $apiSecretsFile;
}

$providedKey = $_SERVER['HTTP_X_API_KEY'] ?? '';
if (empty($providedKey) || !isset($apiKey) || !hash_equals($apiKey, $providedKey)) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

if (!isset($workerDir) || !is_dir($workerDir)) {
    http_response_code(500);
    echo json_encode(['error' => 'Worker directory not configured']);
    exit;
}

require_once $workerDir . '/Library/DatabaseHandler.php';

$mySqlSecretsFile = $workerDir . '/secrets/mySql.secrets.php';
if (file_exists($mySqlSecretsFile)) {
    require_once $mySqlSecretsFile;
}

if (!isset($mySqlHost, $mySqlUser, $mySqlPassword, $mySqlDatabase)) {
    http_response_code(500);
    echo json_encode(['error' => 'Database not configured']);
    exit;
}

$dbHandler = new DatabaseHandler($mySqlHost, $mySqlUser, $mySqlPassword, $mySqlDatabase);

try {
    $mysqli = $dbHandler->connect();
} catch (\Exception $e) {
    http_response_code(503);
    echo json_encode(['error' => 'Database unavailable']);
    exit;
}

$segments = array_values(array_filter(explode('/', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))));
$resourceIndex = array_search('notifications', $segments, true);
$sequence = $resourceIndex !== false ? ($segments[$resourceIndex + 1] ?? null) : null;
$isReadAction = $resourceIndex !== false && ($segments[$resourceIndex + 2] ?? null) === 'read';

/**
 * Reads the userId query parameter, or answers 400 and stops when it is missing or invalid.
 *
 * @param mysqli $mysqli Connection to close before stopping.
 * @return int The GitHub user id.
 */
function requireUserId(mysqli $mysqli): int
{
    $userId = $_GET['userId'] ?? null;
    if ($userId === null || !ctype_digit((string) $userId)) {
        http_response_code(400);
        echo json_encode(['error' => 'Missing or invalid userId']);
        $mysqli->close();
        exit;
    }

    return (int) $userId;
}

// A notification belongs to a user when it is about one of their installations' repositories, or is their own.
const USER_SCOPE = "(InstallationId IN (SELECT InstallationId FROM user_installations WHERE UserId = ? AND RemovedAt IS NULL) OR UserId = ?)";

// Read notifications are history: only the most recent ones are listed.
const READ_NOTIFICATIONS_LIMIT = 100;

if ($sequence !== null && $isReadAction) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        echo json_encode(['error' => 'Method Not Allowed']);
        $mysqli->close();
        exit;
    }

    if (!ctype_digit($sequence)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid sequence']);
        $mysqli->close();
        exit;
    }

    $sequenceInt = (int) $sequence;
    $userIdInt = requireUserId($mysqli);
    $stmt = $mysqli->prepare(
        "UPDATE notifications SET IsRead = TRUE, ReadAt = NOW()
         WHERE Sequence = ? AND IsRead = FALSE AND " . USER_SCOPE
    );
    $stmt->bind_param("iii", $sequenceInt, $userIdInt, $userIdInt);
    $stmt->execute();
    $updated = $stmt->affected_rows === 1;
    $stmt->close();
    $mysqli->close();

    if (!$updated) {
        http_response_code(404);
        echo json_encode(['error' => 'Notification not found or already read']);
        exit;
    }

    http_response_code(200);
    echo json_encode(['status' => 'read', 'sequence' => $sequenceInt]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['error' => 'Method Not Allowed']);
    $mysqli->close();
    exit;
}

$userIdInt = requireUserId($mysqli);

$status = $_GET['status'] ?? 'unread';
if (!in_array($status, ['unread', 'read', 'all'], true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid status: use unread, read or all']);
    $mysqli->close();
    exit;
}

$columns = "SELECT Sequence, RepositoryOwner, RepositoryName, InstallationId, Type, Title, Message, Url,
        PullRequestId, PullRequestNumber, PullRequestNodeId, IsRead, ReadAt, CreatedAt
     FROM notifications";
$unreadQuery = "$columns WHERE IsRead = FALSE AND " . USER_SCOPE;
$readQuery = "$columns WHERE IsRead = TRUE AND " . USER_SCOPE . " ORDER BY ReadAt DESC LIMIT " . READ_NOTIFICATIONS_LIMIT;

if ($status === 'unread') {
    $stmt = $mysqli->prepare("$unreadQuery ORDER BY CreatedAt DESC");
    $stmt->bind_param("ii", $userIdInt, $userIdInt);
} elseif ($status === 'read') {
    $stmt = $mysqli->prepare($readQuery);
    $stmt->bind_param("ii", $userIdInt, $userIdInt);
} else {
    $stmt = $mysqli->prepare("SELECT * FROM (($unreadQuery) UNION ALL ($readQuery)) AS listed ORDER BY CreatedAt DESC");
    $stmt->bind_param("iiii", $userIdInt, $userIdInt, $userIdInt, $userIdInt);
}
$stmt->execute();
$result = $stmt->get_result();

$notifications = [];
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $notifications[] = [
            'sequence' => (int) $row['Sequence'],
            'repositoryOwner' => $row['RepositoryOwner'],
            'repositoryName' => $row['RepositoryName'],
            'installationId' => $row['InstallationId'] !== null ? (int) $row['InstallationId'] : null,
            'type' => $row['Type'],
            'title' => $row['Title'],
            'message' => $row['Message'],
            'url' => $row['Url'],
            'pullRequestId' => $row['PullRequestId'] !== null ? (int) $row['PullRequestId'] : null,
            'pullRequestNumber' => $row['PullRequestNumber'] !== null ? (int) $row['PullRequestNumber'] : null,
            'pullRequestNodeId' => $row['PullRequestNodeId'],
            'isRead' => (bool) $row['IsRead'],
            'readAt' => $row['ReadAt'],
            'createdAt' => $row['CreatedAt'],
        ];
    }
    $result->close();
}

$stmt->close();
$mysqli->close();

http_response_code(200);
echo json_encode($notifications);
