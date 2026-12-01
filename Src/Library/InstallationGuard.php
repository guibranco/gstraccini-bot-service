<?php

namespace GuiBranco\GStracciniBot\Library;

use Throwable;

/**
 * Wraps a worker batch's handler so an installation GitHub no longer knows is retired instead of
 * failing its items every hour: when the handler fails because the installation's access token
 * request answered 404 (InstallationNotFoundException, thrown directly or wrapped), the
 * installation is retired (InstallationRevoker) and the item counts as handled. The batch's other
 * items of that installation are then skipped without asking GitHub again. From the next batch
 * on, readTable() leaves them out.
 */
class InstallationGuard
{
    private const LOG_CHANNEL = 'installations';

    /**
     * The installations retired in the current batch, by id.
     *
     * @var array<integer, boolean>
     */
    private array $retired = [];

    /**
     * Retires an installation; built when first needed.
     *
     * @var InstallationRevoker|null
     */
    private ?InstallationRevoker $revoker = null;


    /**
     * Uses this revoker instead of building one.
     *
     * @param InstallationRevoker $revoker The revoker.
     *
     * @return void
     */
    public function setRevoker(InstallationRevoker $revoker): void
    {
        $this->revoker = $revoker;

    }//end setRevoker()


    /**
     * The revoker, built on first use.
     *
     * @return InstallationRevoker The revoker.
     */
    public function getRevoker(): InstallationRevoker
    {
        global $version;

        if ($this->revoker === null) {
            $repository    = new UninstalledInstallationRepository();
            $this->revoker = new InstallationRevoker((string) ($version ?? 'unknown'), $repository);
        }

        return $this->revoker;

    }//end getRevoker()


    /**
     * Wraps the handler of a new batch.
     *
     * @param callable $handler Processes one item; throws when it fails.
     *
     * @return callable The guarded handler.
     */
    public function guard(callable $handler): callable
    {
        $this->retired = [];

        return function (object $item) use ($handler): void {
            $this->handle($handler, $item);
        };

    }//end guard()


    /**
     * Handles one item, unless its installation was retired in this batch.
     *
     * @param callable $handler Processes one item; throws when it fails.
     * @param object   $item    The queued item.
     *
     * @return void
     *
     * @throws Throwable What the handler threw, unless the installation is gone.
     */
    private function handle(callable $handler, object $item): void
    {
        $installationId = (int) ($item->InstallationId ?? 0);
        if (array_key_exists($installationId, $this->retired) === true) {
            $context = [];
            $context['installationId'] = $installationId;
            $this->log('info', 'Item skipped: installation #{installationId} no longer exists', $context);
            return;
        }

        try {
            $handler($item);
        } catch (Throwable $failure) {
            $this->recover($failure, $installationId);
        }

    }//end handle()


    /**
     * Retires the item's installation when the failure says it is gone, otherwise rethrows the
     * failure. A token 404 for another installation (e.g. the bot repository's, used by a
     * command) still fails the item: its own installation is fine.
     *
     * @param Throwable $failure        What the handler threw.
     * @param integer   $installationId The item's installation.
     *
     * @return void
     *
     * @throws Throwable The failure, when the item's installation isn't what failed.
     */
    private function recover(Throwable $failure, int $installationId): void
    {
        $gone = $this->findGone($failure);
        if ($gone === null || $gone->installationId !== $installationId) {
            throw $failure;
        }

        $this->getRevoker()->revoke($installationId, $failure->getMessage());
        $this->retired[$installationId] = true;

        $context = [];
        $context['installationId'] = $installationId;
        $context['error'] = $failure->getMessage();
        $this->log('warning', 'Item dropped: installation #{installationId} no longer exists ({error})', $context);

    }//end recover()


    /**
     * Finds an InstallationNotFoundException in a failure or the failures that caused it, so a
     * handler that wraps the exception it got still lets the guard see the installation is gone.
     *
     * @param Throwable $failure The failure.
     *
     * @return InstallationNotFoundException|null The exception, or null when the installation isn't what failed.
     */
    private function findGone(Throwable $failure): ?InstallationNotFoundException
    {
        $current = $failure;
        while ($current !== null) {
            if (($current instanceof InstallationNotFoundException) === true) {
                return $current;
            }

            $current = $current->getPrevious();
        }

        return null;

    }//end findGone()


    /**
     * Sends one entry to LogStream.
     *
     * @param string $level   The level.
     * @param string $message The message template.
     * @param array  $context The values of its placeholders.
     *
     * @return void
     */
    private function log(string $level, string $message, array $context): void
    {
        global $logStream;

        $logStream?->{$level}($message, $context, self::LOG_CHANNEL);

    }//end log()


}//end class
