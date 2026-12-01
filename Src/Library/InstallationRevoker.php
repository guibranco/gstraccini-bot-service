<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * Retires an installation GitHub no longer knows (its access token request answered 404), so
 * nothing keeps trying to process it:
 *
 * 1. its active repositories get the `deleted`/`removed` row, dropping them out of the sync loop
 *    (repositories, then their pull requests, issues and branches);
 * 2. its queued items (branches, comments, issues, pull requests, pushes, repositories,
 *    installation events) are taken out of the queues;
 * 3. its pending confirmations are cancelled;
 * 4. last, the installation is marked uninstalled (Status '0'), which readTable() and the hourly
 *    repositories sync skip from then on. Until every step above succeeded, its items are still
 *    picked up, so a failed retirement is tried again by the next one.
 *
 * Every step is idempotent, so retiring the same installation twice is harmless. If GitHub lists
 * the installation again, the monthly installations sync reactivates it (Status '1') and the
 * installation repositories sync registers its repositories again.
 */
class InstallationRevoker
{
    private const LOG_CHANNEL = 'installations';

    /**
     * The database writes.
     *
     * @var UninstalledInstallationRepository
     */
    private UninstalledInstallationRepository $repository;

    /**
     * Stamped on the rows written.
     *
     * @var string
     */
    private string $handlerVersion;


    /**
     * Builds the revoker.
     *
     * @param string                            $version    The bot version, stamped on the rows written.
     * @param UninstalledInstallationRepository $repository The database writes.
     */
    public function __construct(string $version, UninstalledInstallationRepository $repository)
    {
        $this->repository     = $repository;
        $this->handlerVersion = "installation_revoker:{$version}";

    }//end __construct()


    /**
     * Retires the installation.
     *
     * @param integer $installationId The installation GitHub no longer knows.
     * @param string  $reason         Why, for the log.
     *
     * @return array What was done: installationMarked, repositoriesRemoved, queuedItemsRetired (per table)
     *               and confirmationsCancelled.
     */
    public function revoke(int $installationId, string $reason): array
    {
        global $logStream;

        $report = [];
        $version = $this->handlerVersion;
        $report['repositoriesRemoved']    = $this->repository->markRepositoriesRemoved($installationId, $version);
        $report['queuedItemsRetired']     = $this->repository->retireQueuedItems($installationId);
        $report['confirmationsCancelled'] = $this->repository->cancelPendingConfirmations($installationId);
        $report['installationMarked']     = $this->repository->markInstallationUninstalled($installationId);

        $context = $report;
        $context['installationId'] = $installationId;
        $context['reason']         = $reason;
        $context['itemsRetired']   = array_sum($report['queuedItemsRetired']);
        $message  = 'Installation #{installationId} is gone ({reason}): marked uninstalled, ';
        $message .= '{repositoriesRemoved} repositories removed, {itemsRetired} queued items retired';
        $logStream?->warning($message, $context, self::LOG_CHANNEL);

        return $report;

    }//end revoke()


}//end class
