<?php

namespace GuiBranco\GStracciniBot\Library;

use GuiBranco\GStracciniBot\Library\Sync\RepositoriesSyncRepository;
use GuiBranco\GStracciniBot\Library\Sync\SyncRepositoryBase;

/**
 * The database side of uninstalled installations, against the shared tables owned by the
 * `webhooks` project: the writes that retire one (InstallationRevoker) and the filter that keeps
 * its queued items out of readTable(). Nothing here deletes a row: the installation is marked
 * uninstalled (Status '0', the `installation` `deleted` event's write), its repositories get the
 * `deleted`/`removed` row the syncs append, and its queued items are moved out of the queues.
 */
class UninstalledInstallationRepository extends SyncRepositoryBase
{
    private const INSTALLATIONS_TABLE = 'github_installations';

    /**
     * `github_repositories` and `github_installations` access.
     *
     * @var RepositoriesSyncRepository
     */
    private RepositoriesSyncRepository $repositories;


    /**
     * Builds the database access it delegates to.
     */
    public function __construct()
    {
        $this->repositories = new RepositoriesSyncRepository();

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
        return $this->repositories->markInstallationUninstalled($installationId);

    }//end markInstallationUninstalled()


    /**
     * Appends the `deleted`/`removed` row for every repository still registered as active for the
     * installation, so the hourly repositories sync stops picking them.
     *
     * @param integer $installationId The installation.
     * @param string  $handlerVersion Stamped on the rows written.
     *
     * @return integer How many repositories were marked removed.
     */
    public function markRepositoriesRemoved(int $installationId, string $handlerVersion): int
    {
        $repositoryIds = $this->repositories->getActiveRepositoryIdsForInstallation($installationId);
        foreach ($repositoryIds as $repositoryId) {
            $this->repositories->markRepositoryRemoved($repositoryId, $installationId, $handlerVersion);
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
        foreach ($this->queueTables() as $table) {
            $mysqli = connectToDatabase();
            $stmt   = $mysqli->prepare(
                "UPDATE `{$table}`
                SET ProcessingState = 'PROCESSED', ProcessedDate = NOW(), UpdatedAt = UpdatedAt
                WHERE InstallationId = ?
                    AND (ProcessingState IN ('NEW', 'RE_REQUESTED', 'UPDATED', 'IDLE')
                        OR (ProcessingState = 'PROCESSING' AND ProcessingDate <= NOW() - INTERVAL 1 HOUR))"
            );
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
        $cancelled = PendingConfirmation::STATUS_CANCELLED;
        $pending   = PendingConfirmation::STATUS_PENDING;
        $mysqli    = connectToDatabase();
        $stmt      = $mysqli->prepare(
            "UPDATE pending_confirmations
            SET Status = ?, Resolution = 'uninstalled', ResolvedAt = NOW()
            WHERE Status = ? AND InstallationId = ?"
        );
        $stmt->bind_param('ssi', $cancelled, $pending, $installationId);

        return $this->executeAndClose($stmt, $mysqli);

    }//end cancelPendingConfirmations()


    /**
     * Whether readTable() leaves out the uninstalled installations' rows of a queue: those whose
     * rows carry an InstallationId, except github_installations itself, whose own events
     * (e.g. `deleted`) still go through the installations handler.
     *
     * @param string $table The queue table.
     *
     * @return boolean
     */
    public function isInstallationScopedQueue(string $table): bool
    {
        return in_array($table, $this->queueTables(), true) === true && $table !== self::INSTALLATIONS_TABLE;

    }//end isInstallationScopedQueue()


    /**
     * The condition readTable() adds to leave out the rows of uninstalled installations, for the
     * queues isInstallationScopedQueue() names.
     *
     * @param string            $table           The queue table.
     * @param array<int|string> $installationIds The installations to leave out.
     *
     * @return string The condition, starting with " AND ", or "" when there is nothing to leave out.
     */
    public function buildQueueFilter(string $table, array $installationIds): string
    {
        if ($this->isInstallationScopedQueue($table) === false || empty($installationIds) === true) {
            return '';
        }

        $ids = implode(',', array_map('intval', $installationIds));
        return " AND (InstallationId IS NULL OR InstallationId NOT IN ({$ids}))";

    }//end buildQueueFilter()


    /**
     * The installations whose most recent row says they are uninstalled (Status '0'). A plain
     * read, run outside readTable()'s locking transaction so it never locks github_installations rows.
     *
     * @return array<integer> The installation ids.
     */
    public function findUninstalledIds(): array
    {
        $mysqli = connectToDatabase();
        $result = $this->queryOrFail(
            $mysqli,
            "SELECT i.InstallationId
            FROM github_installations i
            INNER JOIN (
                SELECT InstallationId, MAX(Sequence) AS MaxSequence
                FROM github_installations
                GROUP BY InstallationId
            ) latest ON latest.InstallationId = i.InstallationId AND latest.MaxSequence = i.Sequence
            WHERE i.Status = '0'"
        );

        $ids = [];
        $row = $result->fetch_assoc();
        while ($row !== null) {
            $ids[] = (int) $row['InstallationId'];
            $row   = $result->fetch_assoc();
        }

        $result->close();
        $mysqli->close();
        return $ids;

    }//end findUninstalledIds()


    /**
     * The worker queues whose rows carry the installation they belong to. github_users has no
     * InstallationId.
     *
     * @return array<string> The tables.
     */
    private function queueTables(): array
    {
        $tables   = [];
        $tables[] = 'github_branches';
        $tables[] = 'github_comments';
        $tables[] = self::INSTALLATIONS_TABLE;
        $tables[] = 'github_issues';
        $tables[] = 'github_pull_requests';
        $tables[] = 'github_pushes';
        $tables[] = 'github_repositories';
        $tables[] = 'github_workflow_runs';

        return $tables;

    }//end queueTables()


}//end class
