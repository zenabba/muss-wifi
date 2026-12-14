<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Crypto;
use App\Core\Db;

final class Sites
{
    public static function all(): array
    {
        return Db::all('SELECT * FROM sites ORDER BY id');
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM sites WHERE id = ?', [$id]);
    }

    public static function findByNas(string $nas): ?array
    {
        return Db::one('SELECT * FROM sites WHERE nas_identifier = ?', [$nas]);
    }

    /** Site servi par le portail : ?site=<nas_identifier>, sinon le premier site (V1 : un seul). */
    public static function forPortal(?string $nas): ?array
    {
        if ($nas) {
            $s = self::findByNas($nas);
            if ($s) {
                return $s;
            }
        }
        return Db::one('SELECT * FROM sites ORDER BY id LIMIT 1');
    }

    public static function create(string $name, string $city, string $nas, ?string $routerIp): array
    {
        return Db::transaction(function () use ($name, $city, $nas, $routerIp) {
            $id = Db::insert(
                'INSERT INTO sites (name, city, nas_identifier, router_ip, radius_secret) VALUES (?, ?, ?, ?, ?)',
                [$name, $city, $nas, $routerIp ?: null, Crypto::encrypt(self::newSecret())]
            );
            Plans::copyDefaultsToSite($id);
            $site = self::find($id);
            RadiusSync::syncNas($site);
            return $site;
        });
    }

    public static function update(array $site, array $data): array
    {
        Db::run('UPDATE sites SET name = ?, city = ?, nas_identifier = ?, router_ip = ? WHERE id = ?',
            [$data['name'], $data['city'], $data['nas_identifier'], $data['router_ip'] ?: null, $site['id']]);
        if (!empty($data['radius_secret'])) {
            Db::run('UPDATE sites SET radius_secret = ? WHERE id = ?', [Crypto::encrypt($data['radius_secret']), $site['id']]);
        }
        Db::run('DELETE FROM nas WHERE shortname = ?', [$site['nas_identifier']]);
        $site = self::find((int) $site['id']);
        RadiusSync::syncNas($site);
        // Le NAS-Identifier figure dans les tickets : on les resynchronise.
        foreach (Db::all("SELECT * FROM tickets WHERE status = 'active'") as $t) {
            RadiusSync::syncTicket($t);
        }
        return $site;
    }

    /** Secret RADIUS de 32 caractères (le cahier des charges exige au moins 20). */
    public static function newSecret(): string
    {
        return Crypto::randomString(32, 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789');
    }
}
