<?php
declare(strict_types=1);

namespace App\Core;

/** Journal d'activité : écriture seule, jamais de modification ni de suppression. */
final class ActivityLogger
{
    public static function log(string $category, string $action, ?string $target = null, ?int $siteId = null): void
    {
        Db::run(
            'INSERT INTO activity_log (created_at, site_id, actor_id, actor_label, category, action, target)
             VALUES (UTC_TIMESTAMP(), ?, ?, ?, ?, ?, ?)',
            [$siteId, Auth::id(), Auth::label(), $category, mb_substr($action, 0, 255), $target]
        );
    }

    public static function system(string $category, string $action, ?string $target = null, ?int $siteId = null): void
    {
        Db::run(
            'INSERT INTO activity_log (created_at, site_id, actor_id, actor_label, category, action, target)
             VALUES (UTC_TIMESTAMP(), ?, NULL, \'Système\', ?, ?, ?)',
            [$siteId, $category, mb_substr($action, 0, 255), $target]
        );
    }
}
