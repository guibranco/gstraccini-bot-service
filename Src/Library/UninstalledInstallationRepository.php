<?php

namespace GuiBranco\GStracciniBot\Library;

use GuiBranco\GStracciniBot\Library\Sync\InstallationsSyncRepository;
use GuiBranco\GStracciniBot\Library\Sync\RepositoriesSyncRepository;
use GuiBranco\GStracciniBot\Library\Sync\SyncRepositoryBase;

/**
 * The database writes that retire an installation GitHub no longer knows, against the shared
 * tables owned by the `webhooks` project. Nothing here deletes a row: the installation is marked
 * uninstalled (Status '0', the `installation` `deleted` event's write), its repositories get the
 * `deleted`/`removed` row the syncs append, and its queued items are moved out of the queue.
 */
class UninstalledInstallationRepository extends SyncRepositoryBase
{
    /**
     * The worker queues whose rows carry the installation they belong to. github_users has no
     * InstallationId; github_installations is kept up to date through its Status column.
     */
    public const QUEUE_TABLES = [
        'github_branches',
        'github_comments',
        'github_installations',
        'github_issues',
        'github_pull_requests',
        'github_pushes',
        'github_repositories',
    ];

    private InstallationsSyncRepository $installations;

    private RepositoriesSyncRepository $repositories;

    private PendingConfirmationStore $pendingConfirmations;


    /**
     * @param InstallationsSyncRepository|null $installations        `github_installations` access.
     * @param RepositoriesSyncRepository|null  $repositories         `github_repositories` access.
     * @param PendingConfirmationStore|null    $pendingConfirmations `pending_confirmations` access.
     */
    public function __construct(
        ?InstallationsSyncRepository $installations = null,
        ?RepositoriesSyncRepository $repositories = null,
        ?PendingConfirmationStore $pendingConfirmations = null
    ) {
        $this->installations        = ($installations ?? new InstallationsSyncRepository());
        $this->repositories         = ($repositories ?? new RepositoriesSyncRepository());
        $this->pendingConfirmations = ($pendingConfirmations ?? new PendingConfirmationStore());

    }//end __construct()


    /**
     * Marks the installation's most recent row as uninstalled (Status '0').
     *
     * @param integer $installationId The installation.
     *
     * @return boolean True when the row changed; false when it was already '0' or was never registered.
     */
    public function markInstallationUninstalled(int $installationId): bool
    {
        $sequence = $this->installations->getLatestInstallationSequence($installationId);
        if ($sequence === null) {
            return false;
        }

        return $this->installations->markInstallationRemoved($sequence);

    }//end markInstallationUninstalled()


    /**
     * Appends the `deleted`/`removed` row for every repository still registered as active for the
     * installation, so the hourly repositories sync stops picking them.
     *
     * @param integer $installationId         The installation.
     * @param string  $webhooksHandlerVersion Stamped on the rows written.
     *
     * @return integer How many repositories were marked removed.
     */
    public function markRepositoriesRemoved(int $installationId, string $webhooksHandlerVersion): int
    {
        $repositoryIds = $this->repositories->getActiveRepositoryIdsForInstallation($installationId);
        foreach ($repositoryIds as $repositoryId) {
            $this->repositories->markRepositoryRemoved($repositoryId, $installationId, $webhooksHandlerVersion);
        }

        return count($repositoryIds);

    }//end markRepositoriesRemoved()


    /**
     * Takes every queued item of the installation out of the worker queues: the rows readTable()
     * would pick (NEW, RE_REQUESTED, UPDATED, IDLE, or PROCESSING for over an hour) become
     * PROCESSED. Rows being processed right now are left to the process that holds them.
     * UpdatedAt is kept: nothing happened to the item itself.
     *
     * @param integer $installationId The installation.
     *
     * @return array<string, integer> Rows retired, per table.
     */
    public function retireQueuedItems(int $installationId): array
    {
        $retired = [];
        foreach (self::QUEUE_TABLES as $table) {
            $mysqli = connectToDatabase();
            $sql    = "UPDATE `{$table}`
                       SET ProcessingState = 'PROCESSED', ProcessedDate = NOW(), UpdatedAt = UpdatedAt
                       WHERE InstallationId = ?
                         AND (ProcessingState IN ('NEW', 'RE_REQUESTED', 'UPDATED', 'IDLE')
                              OR (ProcessingState = 'PROCESSING' AND ProcessingDate <= NOW() - INTERVAL 1 HOUR))";
            $stmt   = $mysqli->prepare($sql);
            $stmt->bind_param('i', $installationId);
            $retired[$table] = $this->executeAndClose($stmt, $mysqli);
        }

        return $retired;

    }//end retireQueuedItems()


    /**
     * Cancels the pending confirmations of the installation: nobody can tick their boxes any more.
     *
     * @param integer $installationId The installation.
     *
     * @return integer How many were cancelled.
     */
    public function cancelPendingConfirmations(int $installationId): int
    {
        return $this->pendingConfirmations->cancelForInstallation($installationId, PendingConfirmation::RESOLUTION_UNINSTALLED);

    }//end cancelPendingConfirmations()


    /**
     * Whether readTable() leaves out the uninstalled installations' rows of a queue: those whose rows
     * carry an InstallationId, except github_installations itself, whose own events (e.g. `deleted`)
     * still go through the installations handler.
     *
     * @param string $tableName The queue table.
     *
     * @return boolean
     */
    public static function isInstallationScopedQueue(string $tableName): bool
    {
        return in_array($tableName, self::QUEUE_TABLES, true) === true && $tableName !== 'github_installations';

    }//end isInstallationScopedQueue()


    /**
     * The condition readTable() adds to leave out the rows of uninstalled installations, for the
     * queues isInstallationScopedQueue() names.
     *
     * @param string            $tableName                  The queue table.
     * @param array<int|string> $uninstalledInstallationIds The installations to leave out.
     *
     * @return string The condition, starting with " AND ", or "" when there is nothing to leave out.
     */
    public static function buildQueueFilter(string $tableName, array $uninstalledInstallationIds): string
    {
        if (self::isInstallationScopedQueue($tableName) === false || empty($uninstalledInstallationIds) === true) {
            return '';
        }

        $ids = implode(',', array_map('intval', $uninstalledInstallationIds));
        return " AND (InstallationId IS NULL OR InstallationId NOT IN ({$ids}))";

    }//end buildQueueFilter()


    /**
     * The installations whose most recent row says they are uninstalled (Status '0'). A plain read,
     * run outside readTable()'s locking transaction so it never locks github_installations rows.
     *
     * @return array<integer> The installation ids.
     */
    public static function findUninstalledInstallationIds(): array
    {
        $mysqli = connectToDatabase();
        $sql    = "SELECT i.InstallationId
                   FROM github_installations i
                   INNER JOIN (
                       SELECT InstallationId, MAX(Sequence) AS MaxSequence
                       FROM github_installations
                       GROUP BY InstallationId
                   ) latest ON latest.InstallationId = i.InstallationId AND latest.MaxSequence = i.Sequence
                   WHERE i.Status = '0'";

        $result = $mysqli->query($sql);
        $ids    = [];
        if ($result !== false) {
            while ($row = $result->fetch_assoc()) {
                $ids[] = (int) $row['InstallationId'];
            }

            $result->close();
        }

        $mysqli->close();
        return $ids;

    }//end findUninstalledInstallationIds()


}//end class
