<?php
declare(strict_types=1);

namespace App\RouterControl;

/** Aucune commande possible (ROUTER_DRIVER=null) : utile en développement. */
final class NullRouterControl implements RouterControl
{
    private function no(): CommandResult
    {
        return new CommandResult(false, 'Commandes routeur non configurées (ROUTER_DRIVER=null).');
    }

    public function ping(array $site): bool { return false; }
    public function disconnect(array $site, string $username, ?string $mac = null): CommandResult { return $this->no(); }
    public function disconnectAll(array $site): CommandResult { return $this->no(); }
    public function blockMac(array $site, string $mac): CommandResult { return $this->no(); }
    public function unblockMac(array $site, string $mac): CommandResult { return $this->no(); }
    public function reboot(array $site): CommandResult { return $this->no(); }
    public function backupConfig(array $site): CommandResult { return $this->no(); }
    public function stats(array $site): ?array { return null; }
}
