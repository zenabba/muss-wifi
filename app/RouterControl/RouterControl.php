<?php
declare(strict_types=1);

namespace App\RouterControl;

/**
 * Commandes immédiates vers le pfSense d'un site (via Tailscale).
 * Suspendre / expirer / rembourser n'en ont pas besoin : la réauthentification RADIUS
 * (toutes les minutes) coupe la session d'elle-même.
 */
interface RouterControl
{
    public function ping(array $site): bool;

    /** Ferme une session du portail (le ticket n'est pas touché). */
    public function disconnect(array $site, string $username, ?string $mac = null): CommandResult;

    public function disconnectAll(array $site): CommandResult;

    /** Ajoute / retire la MAC dans les MACs bloquées du portail. */
    public function blockMac(array $site, string $mac): CommandResult;

    public function unblockMac(array $site, string $mac): CommandResult;

    public function reboot(array $site): CommandResult;

    /** Renvoie la configuration (config.xml) en clair dans $result->output. */
    public function backupConfig(array $site): CommandResult;

    /** Débit WAN courant : ['down_bps' => int, 'up_bps' => int, 'uptime' => int, 'version' => string]. */
    public function stats(array $site): ?array;
}
