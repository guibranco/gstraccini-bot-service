<?php

use GuiBranco\GStracciniBot\Library\DatabaseException;
use GuiBranco\GStracciniBot\Library\UninstalledInstallationRepository;
use GuiBranco\Pancake\GUIDv4;

function connectToDatabase($isRetry = false)
{
    global $mySqlHost, $mySqlUser, $mySqlPassword, $mySqlDatabase;

    try {
        $mysqli = new mysqli($mySqlHost, $mySqlUser, $mySqlPassword, $mySqlDatabase);
        if ($mysqli->connect_errno && $isRetry === false) {
            sleep(10);
            return connectToDatabase(true);
        } elseif ($mysqli->connect_errno) {
            throw new DatabaseException("Failed to connect to MySQL: {$mysqli->connect_error}");
        }

        $mysqli->set_charset("utf8mb4");

        return $mysqli;
    } catch (Exception $e) {
        if ($isRetry) {
            throw $e;
        }
        sleep(10);
        return connectToDatabase(true);
    }
}


/**
 * Builds the exception for a MySQL statement that failed to execute.
 *
 * @param mysqli_stmt $stmt The statement that failed.
 *
 * @return DatabaseException The exception to throw.
 */
function statementFailed(mysqli_stmt $stmt): DatabaseException
{
    return new DatabaseException(sprintf("Execute failed: (%d) %s", $stmt->errno, $stmt->error));

}//end statementFailed()


function readTable($tableName): ?array
{
    global $version;

    // Leave out the items of uninstalled installations (see InstallationRevoker). Read before the
    // locking transaction below, so github_installations rows are never locked by it.
    $installationsFilter = "";
    $uninstalled = new UninstalledInstallationRepository();
    if ($uninstalled->isInstallationScopedQueue($tableName) === true) {
        $installationsFilter = $uninstalled->buildQueueFilter($tableName, $uninstalled->findUninstalledIds());
    }

    $mysqli = connectToDatabase();

    $defaultWhere = "(ProcessingState IN ('NEW', 'RE_REQUESTED', 'UPDATED', 'IDLE') OR (ProcessingState = 'PROCESSING' AND ProcessingDate <= NOW() - INTERVAL 1 HOUR)){$installationsFilter} ORDER BY UpdatedAt ASC LIMIT 10";

    $mysqli->begin_transaction();

    $result = $mysqli->query("SELECT * FROM $tableName WHERE $defaultWhere FOR UPDATE SKIP LOCKED");

    if (!$result) {
        $mysqli->rollback();
        $mysqli->close();
        return null;
    }

    $data = [];
    $sequences = [];

    while ($obj = $result->fetch_object()) {
        $data[] = $obj;
        $sequences[] = (int) $obj->Sequence;
    }

    $result->close();

    if (!empty($sequences)) {
        $placeholders = implode(',', array_fill(0, count($sequences), '?'));
        $stmt = $mysqli->prepare("UPDATE $tableName SET ProcessingState = 'PROCESSING', ProcessingDate = NOW(), GstracciniBotVersion = ? WHERE Sequence IN ($placeholders)");
        $stmt->bind_param('s' . str_repeat('i', count($sequences)), $version, ...$sequences);
        $stmt->execute();
        $stmt->close();
    }

    $mysqli->commit();
    $mysqli->close();

    return $data;
}

function finalizeProcessing($tableName, $sequence): bool
{
    $mysqli = connectToDatabase();
    $sql = "UPDATE " . $tableName . " SET ProcessingState = 'PROCESSED', ProcessedDate = NOW() WHERE Sequence = ? AND ProcessingState = 'PROCESSING' AND ProcessingDate IS NOT NULL";
    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param("i", $sequence);
    $succeeded = false;

    if ($stmt->execute()) {
        $succeeded = $stmt->affected_rows === 1;
    }

    $stmt->close();
    $mysqli->close();
    return $succeeded;
}

/**
 * Reads the ProcessingState of a queued row, to tell why finalizeProcessing() didn't update it.
 *
 * @param string  $tableName The queue table.
 * @param integer $sequence  The row's Sequence.
 *
 * @return string|null The ProcessingState, or null when the row doesn't exist.
 */
function readProcessingState($tableName, $sequence): ?string
{
    $mysqli = connectToDatabase();
    $stmt = $mysqli->prepare("SELECT ProcessingState FROM {$tableName} WHERE Sequence = ?");
    $stmt->bind_param("i", $sequence);
    $state = null;

    if ($stmt->execute() === true) {
        $row = $stmt->get_result()->fetch_assoc();
        $state = ($row['ProcessingState'] ?? null);
    }

    $stmt->close();
    $mysqli->close();
    return $state;

}//end readProcessingState()


function updateStateToClosedInTable($table, $sequence): bool
{
    $mysqli = connectToDatabase();

    $sql = "UPDATE github_{$table} SET State = 'CLOSED'  WHERE Sequence = ? AND State = 'OPEN'";
    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param("i", $sequence);
    $succeeded = false;

    if ($stmt->execute()) {
        $succeeded = $stmt->affected_rows === 1;
    }

    $stmt->close();
    $mysqli->close();
    return $succeeded;
}

function markPullRequestAutoMergeEnabled($sequence): bool
{
    $mysqli = connectToDatabase();

    $sql = "UPDATE github_pull_requests SET AutoMergeEnabled = TRUE, AutoMergeEnabledAt = NOW() WHERE Sequence = ? AND AutoMergeEnabled = FALSE";
    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param("i", $sequence);
    $succeeded = false;

    if ($stmt->execute()) {
        $succeeded = $stmt->affected_rows === 1;
    }

    $stmt->close();
    $mysqli->close();
    return $succeeded;
}

function updatePullRequestClosedState($sequence, $merged): bool
{
    $mysqli = connectToDatabase();

    $sql = "UPDATE github_pull_requests SET State = 'CLOSED', Merged = ? WHERE Sequence = ? AND (State != 'CLOSED' OR Merged != ?)";
    $stmt = $mysqli->prepare($sql);
    $mergedInt = $merged ? 1 : 0;
    $stmt->bind_param("iii", $mergedInt, $sequence, $mergedInt);
    $succeeded = false;

    if ($stmt->execute()) {
        $succeeded = $stmt->affected_rows === 1;
    }

    $stmt->close();
    $mysqli->close();
    return $succeeded;
}

function upsertPullRequest($pullRequest)
{
    $mysqli = connectToDatabase();
    $sql = "SELECT Sequence FROM github_pull_requests WHERE NodeId = ?";
    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param("s", $nodeId);

    $nodeId = $pullRequest->NodeId;

    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result->fetch_assoc();

    $stmt->close();

    if ($row) {
        $sql = "UPDATE github_pull_requests SET ProcessingState = 'RE_REQUESTED', ProcessingDate = NULL, IdleRetryCount = 0 WHERE Sequence = ?";
        $stmt = $mysqli->prepare($sql);
        $stmt->bind_param("i", $sequence);
        $sequence = $row["Sequence"];

        if (!$stmt->execute()) {
            throw statementFailed($stmt);
        }

    } else {
        $fields = array(
            "DeliveryId",
            "HookId",
            "TargetId",
            "TargetType",
            "RepositoryOwner",
            "RepositoryName",
            "Id",
            "Number",
            "Sender",
            "NodeId",
            "Title",
            "Ref",
            "InstallationId"
        );
        $sql = "INSERT INTO github_pull_requests (`" . implode("`,`", $fields) . "`) ";
        $sql .= "VALUES (unhex(replace(?, '-', '')), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $mysqli->prepare($sql);
        $stmt->bind_param(
            'siisssiissssi',
            $deliveryId,
            $hookId,
            $targetId,
            $targetType,
            $repositoryOwner,
            $repositoryName,
            $id,
            $number,
            $sender,
            $nodeId,
            $title,
            $ref,
            $installationId
        );

        $deliveryId = $pullRequest->DeliveryId;
        $hookId = $pullRequest->HookId;
        $targetId = $pullRequest->TargetId;
        $targetType = $pullRequest->TargetType;
        $repositoryOwner = $pullRequest->RepositoryOwner;
        $repositoryName = $pullRequest->RepositoryName;
        $id = $pullRequest->Id;
        $number = $pullRequest->Number;
        $sender = $pullRequest->Sender;
        $nodeId = $pullRequest->NodeId;
        $title = $pullRequest->Title;
        $ref = $pullRequest->Ref;
        $installationId = $pullRequest->InstallationId;

        if (!$stmt->execute()) {
            throw statementFailed($stmt);
        }
    }

    $stmt->close();
    $mysqli->close();
}

/**
 * Maps a user to an installation they have access to. If the pair already
 * exists (e.g. it was previously soft-removed), clears RemovedAt so it
 * counts as active again.
 *
 * @param int $userId The GitHub user ID.
 * @param int $installationId The GitHub installation ID.
 * @return void
 */
function upsertUserInstallation(int $userId, int $installationId): void
{
    $mysqli = connectToDatabase();

    $sql = "INSERT INTO user_installations (UserId, InstallationId) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE RemovedAt = NULL";
    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param("ii", $userId, $installationId);
    $stmt->execute();

    $stmt->close();
    $mysqli->close();
}

/**
 * Soft-removes (sets RemovedAt) every active user_installations row for the
 * given user whose InstallationId is not in the current, GitHub-reported
 * set of installations. Rows are never deleted, so history is preserved.
 *
 * @param int $userId The GitHub user ID.
 * @param array<int> $activeInstallationIds Installation IDs currently reported by GitHub for this user.
 * @return int Number of rows soft-removed.
 */
function removeStaleUserInstallations(int $userId, array $activeInstallationIds): int
{
    $mysqli = connectToDatabase();

    if (empty($activeInstallationIds)) {
        $sql = "UPDATE user_installations SET RemovedAt = NOW() WHERE UserId = ? AND RemovedAt IS NULL";
        $stmt = $mysqli->prepare($sql);
        $stmt->bind_param("i", $userId);
    } else {
        $placeholders = implode(',', array_fill(0, count($activeInstallationIds), '?'));
        $sql = "UPDATE user_installations SET RemovedAt = NOW()
                WHERE UserId = ? AND RemovedAt IS NULL AND InstallationId NOT IN ($placeholders)";
        $stmt = $mysqli->prepare($sql);
        $stmt->bind_param("i" . str_repeat("i", count($activeInstallationIds)), $userId, ...$activeInstallationIds);
    }

    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();
    $mysqli->close();

    return $affected;
}

/**
 * Records a row in `recent_activities`, feeding the dashboard's Recent
 * Activities box. Scoped by InstallationId the same way notifications and
 * pending actions are, so the API can filter it to a given user via
 * user_installations.
 *
 * @param string $repositoryOwner
 * @param string $repositoryName
 * @param int|null $installationId
 * @param string $actionType One of: opened_pr, merged_pr, closed_issue, commented, pushed_commits.
 * @param string $title Human-readable summary shown in the activity list.
 * @param string|null $url Link to the GitHub resource.
 * @param int|null $pullRequestId
 * @param int|null $pullRequestNumber
 * @param string|null $pullRequestNodeId
 * @param int|null $issueId
 * @param int|null $issueNumber
 * @param string|null $issueNodeId
 * @return void
 */
function recordRecentActivity(
    string $repositoryOwner,
    string $repositoryName,
    ?int $installationId,
    string $actionType,
    string $title,
    ?string $url = null,
    ?int $pullRequestId = null,
    ?int $pullRequestNumber = null,
    ?string $pullRequestNodeId = null,
    ?int $issueId = null,
    ?int $issueNumber = null,
    ?string $issueNodeId = null
): void {
    $mysqli = connectToDatabase();

    $title = mb_substr($title, 0, 255);

    $sql = "INSERT INTO recent_activities
        (`RepositoryOwner`, `RepositoryName`, `InstallationId`, `ActionType`, `Title`, `Url`,
         `PullRequestId`, `PullRequestNumber`, `PullRequestNodeId`, `IssueId`, `IssueNumber`, `IssueNodeId`)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param(
        "ssisssiisiis",
        $repositoryOwner,
        $repositoryName,
        $installationId,
        $actionType,
        $title,
        $url,
        $pullRequestId,
        $pullRequestNumber,
        $pullRequestNodeId,
        $issueId,
        $issueNumber,
        $issueNodeId
    );
    $stmt->execute();

    $stmt->close();
    $mysqli->close();
}

const ACTION_TYPE_PULL_REQUEST_READY_TO_MERGE = "pull_request_ready_to_merge";

/**
 * Creates a "ready to merge" notification and pending action for a pull request,
 * unless one already exists for the same pull request. A read one counts too: it
 * stays read while the pull request is open, instead of coming back as unread each
 * time the pull request is checked again. It goes once the pull request is closed
 * or merged (see removeUnreadActionsForPullRequest()).
 *
 * @param object $pullRequest The queued pull request event (RepositoryOwner, RepositoryName).
 * @param object $pullRequestUpdated The freshly fetched pull request data from the GitHub API.
 * @return void
 */
function createReadyToMergeAction($pullRequest, $pullRequestUpdated): void
{
    $mysqli = connectToDatabase();

    $sql = "SELECT Sequence FROM notifications WHERE PullRequestNodeId = ? AND Type = ? LIMIT 1";
    $stmt = $mysqli->prepare($sql);
    $nodeId = $pullRequestUpdated->node_id;
    $type = ACTION_TYPE_PULL_REQUEST_READY_TO_MERGE;
    $stmt->bind_param("ss", $nodeId, $type);
    $stmt->execute();
    $result = $stmt->get_result();
    $exists = $result->fetch_assoc() !== null;
    $stmt->close();

    if ($exists) {
        $mysqli->close();
        return;
    }

    $title = "Pull request ready for merge/squash";
    $message = "\"{$pullRequestUpdated->title}\" (#{$pullRequestUpdated->number}) is ready ✅ for merge/squash.";

    $installationId = $pullRequest->InstallationId;

    $sql = "INSERT INTO notifications
        (`RepositoryOwner`, `RepositoryName`, `InstallationId`, `Type`, `Title`, `Message`, `Url`, `PullRequestId`, `PullRequestNumber`, `PullRequestNodeId`)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param(
        "ssissssiis",
        $pullRequest->RepositoryOwner,
        $pullRequest->RepositoryName,
        $installationId,
        $type,
        $title,
        $message,
        $pullRequestUpdated->html_url,
        $pullRequestUpdated->id,
        $pullRequestUpdated->number,
        $nodeId
    );

    if (!$stmt->execute()) {
        throw statementFailed($stmt);
    }

    $notificationSequence = $stmt->insert_id;
    $stmt->close();

    $sql = "INSERT INTO pending_actions
        (`NotificationSequence`, `RepositoryOwner`, `RepositoryName`, `InstallationId`, `ActionType`, `Title`, `Description`, `Url`, `PullRequestId`, `PullRequestNumber`, `PullRequestNodeId`)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param(
        "ississssiis",
        $notificationSequence,
        $pullRequest->RepositoryOwner,
        $pullRequest->RepositoryName,
        $installationId,
        $type,
        $title,
        $message,
        $pullRequestUpdated->html_url,
        $pullRequestUpdated->id,
        $pullRequestUpdated->number,
        $nodeId
    );

    if (!$stmt->execute()) {
        throw statementFailed($stmt);
    }

    $stmt->close();
    $mysqli->close();
}

/**
 * Removes the notifications (and their cascaded pending actions) that no longer hold once a
 * pull request is closed or merged, so stale actions don't linger once they are no longer
 * actionable:
 *
 * - every unread notification of the pull request;
 * - its "ready to merge" notifications, read ones included: a read one stays listed only while
 *   the pull request is still open, so it leaves the website's Read tab once it is merged.
 *
 * Other read notifications are left untouched as history.
 *
 * @param string $pullRequestNodeId The GraphQL node ID of the pull request.
 * @return void
 */
function removeUnreadActionsForPullRequest($pullRequestNodeId): void
{
    $mysqli = connectToDatabase();

    $sql = "DELETE FROM notifications WHERE PullRequestNodeId = ? AND (IsRead = FALSE OR Type = ?)";
    $stmt = $mysqli->prepare($sql);
    $type = ACTION_TYPE_PULL_REQUEST_READY_TO_MERGE;
    $stmt->bind_param("ss", $pullRequestNodeId, $type);
    $stmt->execute();

    $stmt->close();
    $mysqli->close();
}

function upsertPush($commit)
{
    $mysqli = connectToDatabase();
    $sql = "SELECT Sequence FROM github_pushes WHERE HeadCommitId = ?";
    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param("s", $headCommitId);

    $headCommitId = $commit->HeadCommitId;

    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result->fetch_assoc();

    $stmt->close();

    if ($row) {
        $sql = "UPDATE github_pushes SET ProcessingState = 'RE_REQUESTED', ProcessingDate = NULL WHERE Sequence = ?";
        $stmt = $mysqli->prepare($sql);
        $stmt->bind_param("i", $sequence);
        $sequence = $row["Sequence"];

        if (!$stmt->execute()) {
            throw statementFailed($stmt);
        }

    } else {
        $fields = array(
            "DeliveryId",
            "HookId",
            "TargetId",
            "TargetType",
            "RepositoryOwner",
            "RepositoryName",
            "Ref",
            "HeadCommitId",
            "HeadCommitTreeId",
            "HeadCommitMessage",
            "HeadCommitTimestamp",
            "HeadCommitAuthorName",
            "HeadCommitAuthorEmail",
            "HeadCommitCommitterName",
            "HeadCommitCommitterEmail",
            "InstallationId"
        );

        $sql = "INSERT INTO github_pushes (`" . implode("`,`", $fields) . "`) ";
        $sql .= "VALUES (unhex(replace(?, '-', '')), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $mysqli->prepare($sql);
        $stmt->bind_param(
            'siissssssssssssi',
            $deliveryId,
            $hookId,
            $targetId,
            $targetType,
            $repositoryOwner,
            $repositoryName,
            $ref,
            $headCommitId,
            $headCommitTreeId,
            $headCommitMessage,
            $headCommitTimestamp,
            $headCommitAuthorName,
            $headCommitAuthorEmail,
            $headCommitCommitterName,
            $headCommitCommitterEmail,
            $installationId
        );

        $deliveryId = GUIDv4::random();
        $hookId = $commit->HookId;
        $targetId = $commit->TargetId;
        $targetType = $commit->TargetType;
        $repositoryOwner = $commit->RepositoryOwner;
        $repositoryName = $commit->RepositoryName;
        $ref = $commit->Ref;
        $headCommitId = $commit->HeadCommitId;
        $headCommitTreeId = $commit->HeadCommitTreeId;
        $headCommitMessage = $commit->HeadCommitMessage;
        $headCommitTimestamp = $commit->HeadCommitTimestamp;
        $headCommitAuthorName = $commit->HeadCommitAuthorName;
        $headCommitAuthorEmail = $commit->HeadCommitAuthorEmail;
        $headCommitCommitterName = $commit->HeadCommitCommitterName;
        $headCommitCommitterEmail = $commit->HeadCommitCommitterEmail;
        $installationId = $commit->InstallationId;

        if (!$stmt->execute()) {
            throw statementFailed($stmt);
        }
    }

    $stmt->close();
    $mysqli->close();
}
