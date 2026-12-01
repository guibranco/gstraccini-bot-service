<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * Retires an installation GitHub no longer knows (its access token request answered 404), so
 * nothing keeps trying to process it:
 *
 * 1. the installation is marked uninstalled (Status '0'), which readTable() and the hourly
 *    repositories sync skip from then on;
 * 2. its active repositories get the `deleted`/`removed` row, dropping them out of the sync loop
 *    (repositories, then their pull requests, issues and branches);
 * 3. its queued items (branches, comments, issues, pull requests, pushes, repositories,
 *    installation events) are taken out of the queues;
 * 4. its pending confirmations are cancelled.
 *
 * Every step is idempotent, so retiring the same installation twice is harmless. If GitHub lists
 * the installation again, the monthly installations sync reactivates it (Status '1') and the
 * installation repositories sync registers its repositories again.
 */
class InstallationRevoker
{
    use LogsToStream;

    private const LOG_CHANNEL = 'installations';

    private UninstalledInstallationRepository $repository;

    private string $webhooksHandlerVersion;


    /**
     * @param string                                 $version    The bot version, stamped on the rows written.
     * @param UninstalledInstallationRepository|null $repository Database access; built when omitted.
     */
    public function __construct(string $version, ?UninstalledInstallationRepository $repository = null)
    {
        $this->repository             = ($repository ?? new UninstalledInstallationRepository());
        $this->webhooksHandlerVersion = "installation_revoker:{$version}";

    }//end __construct()


    /**
     * Retires the installation.
     *
     * @param integer $installationId The installation GitHub no longer knows.
     * @param string  $reason         Why, for the log.
     *
     * @return array{installationMarked: bool, repositoriesRemoved: int, queuedItemsRetired: array<string, int>, pendingConfirmationsCancelled: int}
     */
    public function revoke(int $installationId, string $reason): array
    {
        $report = [];
        $report['installationMarked']            = $this->repository->markInstallationUninstalled($installationId);
        $report['repositoriesRemoved']           = $this->repository->markRepositoriesRemoved($installationId, $this->webhooksHandlerVersion);
        $report['queuedItemsRetired']            = $this->repository->retireQueuedItems($installationId);
        $report['pendingConfirmationsCancelled'] = $this->repository->cancelPendingConfirmations($installationId);

        $context = $report;
        $context['installationId'] = $installationId;
        $context['reason']         = $reason;
        $context['itemsRetired']   = array_sum($report['queuedItemsRetired']);
        $this->logToStream(
            'warning',
            'Installation #{installationId} is gone ({reason}) — marked uninstalled, {repositoriesRemoved} repositories removed, {itemsRetired} queued items retired',
            $context
        );

        return $report;

    }//end revoke()


}//end class
