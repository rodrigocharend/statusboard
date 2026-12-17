<?php

/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Statusboard;

use DBConnection;
use Glpi\DBAL\QueryExpression;
use Session;

/**
 * Tracks unique users who viewed an active notice alert during ticket/form opening
 */
final class NoticeView
{
    public static function getTable(): string
    {
        return 'glpi_plugin_statusboard_views';
    }

    /**
     * Create table lazily if plugin was updated without re-running plugin:install
     */
    public static function ensureTableExists(): void
    {
        global $DB;

        $table = self::getTable();
        if ($DB->tableExists($table)) {
            return;
        }

        $charset   = DBConnection::getDefaultCharset();
        $collation = DBConnection::getDefaultCollation();
        $keySign   = DBConnection::getDefaultPrimaryKeySignOption();

        $DB->doQuery("CREATE TABLE `{$table}` (
            `id` int {$keySign} NOT NULL AUTO_INCREMENT,
            `plugin_statusboard_notices_id` int {$keySign} NOT NULL DEFAULT '0',
            `users_id` int {$keySign} NOT NULL DEFAULT '0',
            `itilcategories_id` int {$keySign} NOT NULL DEFAULT '0',
            `views_count` int {$keySign} NOT NULL DEFAULT '1',
            `first_viewed_at` timestamp NULL DEFAULT NULL,
            `last_viewed_at` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`plugin_statusboard_notices_id`, `users_id`),
            KEY `plugin_statusboard_notices_id` (`plugin_statusboard_notices_id`),
            KEY `users_id` (`users_id`),
            KEY `itilcategories_id` (`itilcategories_id`),
            KEY `last_viewed_at` (`last_viewed_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC;");
    }

    /**
     * Record a view for a notice by a user.
     * Increments per-user counter and preserves unique user count.
     */
    public static function recordView(int $noticeId, int $userId, int $categoryId = 0): void
    {
        global $DB;

        if ($noticeId <= 0 || $userId <= 0) {
            return;
        }

        self::ensureTableExists();

        $table = self::getTable();
        $now   = Session::getCurrentTime();

        $existing = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => $table,
            'WHERE'  => [
                'plugin_statusboard_notices_id' => $noticeId,
                'users_id'                      => $userId,
            ],
            'LIMIT' => 1,
        ])->current();

        if ($existing) {
            $DB->update(
                $table,
                [
                    'views_count'       => new QueryExpression('`views_count` + 1'),
                    'itilcategories_id' => $categoryId > 0 ? $categoryId : new QueryExpression('`itilcategories_id`'),
                    'last_viewed_at'    => $now,
                ],
                ['id' => (int) $existing['id']]
            );
        } else {
            $DB->insert($table, [
                'plugin_statusboard_notices_id' => $noticeId,
                'users_id'                      => $userId,
                'itilcategories_id'             => $categoryId,
                'views_count'                   => 1,
                'first_viewed_at'               => $now,
                'last_viewed_at'                => $now,
            ]);
        }
    }

    public static function countUniqueUsersForNotice(int $noticeId): int
    {
        global $DB;

        if ($noticeId <= 0 || !$DB->tableExists(self::getTable())) {
            return 0;
        }

        return countElementsInTable(self::getTable(), [
            'plugin_statusboard_notices_id' => $noticeId,
        ]);
    }
}
