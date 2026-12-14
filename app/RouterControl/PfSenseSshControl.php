<?php
declare(strict_types=1);

namespace App\RouterControl;

use App\Core\Config;

/**
 * Commandes par SSH (clé dédiée, à travers Tailscale) vers le script pfsense/muss-cp installé sur le routeur.
 * Côté pfSense, la clé est restreinte à ce script (command="/usr/local/sbin/muss-cp" dans authorized_keys) :
 * même volée, elle ne donne pas un shell.
 */
final class PfSenseSshControl implements RouterControl
{
    private function run(array $site, array $args, int $timeout = 15): CommandResult
    {
        if (empty($site['router_ip'])) {
            return new CommandResult(false, 'Adresse Tailscale du routeur non renseignée.');
        }
        foreach ($args as $a) {
            if (!preg_match('/^[A-Za-z0-9:._-]{1,64}$/', $a)) {
                return new CommandResult(false, 'Argument refusé.');
            }
        }
        $cmd = [
            'ssh', '-i', (string) Config::get('ROUTER_SSH_KEY'),
            '-o', 'BatchMode=yes',
            '-o', 'StrictHostKeyChecking=yes',
            '-o', 'UserKnownHostsFile=' . Config::get('ROUTER_SSH_KNOWN_HOSTS'),
            '-o', 'ConnectTimeout=6',
            Config::get('ROUTER_SSH_USER', 'muss-platform') . '@' . $site['router_ip'],
            implode(' ', $args),
        ];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            return new CommandResult(false, 'Impossible de lancer ssh.');
        }
        stream_set_timeout($pipes[1], $timeout);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $json = json_decode((string) $out, true);
        if ($code === 0 && is_array($json) && ($json['ok'] ?? false)) {
            return new CommandResult(true, (string) ($json['message'] ?? 'OK'), (string) ($json['output'] ?? ''));
        }
        return new CommandResult(false, (string) ($json['message'] ?? trim($err) ?: 'Le routeur ne répond pas.'));
    }

    public function ping(array $site): bool
    {
        return $this->run($site, ['ping'], 8)->ok;
    }

    public function disconnect(array $site, string $username, ?string $mac = null): CommandResult
    {
        return $this->run($site, array_values(array_filter(['disconnect', $username, $mac])));
    }

    public function disconnectAll(array $site): CommandResult
    {
        return $this->run($site, ['disconnect-all']);
    }

    public function blockMac(array $site, string $mac): CommandResult
    {
        return $this->run($site, ['block', strtolower($mac)]);
    }

    public function unblockMac(array $site, string $mac): CommandResult
    {
        return $this->run($site, ['unblock', strtolower($mac)]);
    }

    public function reboot(array $site): CommandResult
    {
        return $this->run($site, ['reboot']);
    }

    public function backupConfig(array $site): CommandResult
    {
        $r = $this->run($site, ['backup'], 30);
        return $r->ok ? new CommandResult(true, $r->message, (string) base64_decode($r->output)) : $r;
    }

    public function stats(array $site): ?array
    {
        $r = $this->run($site, ['stats'], 10);
        if (!$r->ok) {
            return null;
        }
        $data = json_decode($r->output, true);
        return is_array($data) ? $data : null;
    }
}
