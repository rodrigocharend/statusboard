<?php

/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Statusboard;

use CommonGLPI;
use CronTask;
use Glpi\DBAL\QueryExpression;
use Session;

final class Cron extends CommonGLPI
{
    public static function getTypeName($nb = 0): string
    {
        return __('Statusboard Automation', 'statusboard');
    }

    /**
     * @return array<string, string>
     */
    public static function cronInfo(string $name): array
    {
        return match ($name) {
            'Lifecycle' => [
                'description' => __(
                    'Automatically activates scheduled notices at start time and resolves active notices configured for auto-resolution at end time.',
                    'statusboard'
                ),
            ],
            default => [],
        };
    }

    /**
     * Automatic action executed by GLPI Cron
     */
    public static function cronLifecycle(CronTask $task): int
    {
        global $DB;

        $table   = Notice::getTable();
        $actions = 0;

        // 1. Activate scheduled notices whose date_start has arrived
        $toActivate = $DB->request([
            'FROM'  => $table,
            'WHERE' => [
                'is_deleted' => 0,
                'status'     => Notice::STATUS_SCHEDULED,
                new QueryExpression('`date_start` IS NOT NULL AND `date_start` <= NOW()'),
            ],
        ]);

        foreach ($toActivate as $row) {
            $notice = new Notice();
            if ($notice->update([
                'id'     => (int) $row['id'],
                'status' => Notice::STATUS_ACTIVE,
            ])) {
                $actions++;
            }
        }

        // 2. Auto-resolve active notices with auto_resolve_on_end = 1 and date_end <= NOW()
        $toResolve = $DB->request([
            'FROM'  => $table,
            'WHERE' => [
                'is_deleted'          => 0,
                'status'              => Notice::STATUS_ACTIVE,
                'auto_resolve_on_end' => 1,
                new QueryExpression('`date_end` IS NOT NULL AND `date_end` <= NOW()'),
            ],
        ]);

        foreach ($toResolve as $row) {
            $notice = new Notice();
            if ($notice->update([
                'id'            => (int) $row['id'],
                'status'        => Notice::STATUS_RESOLVED,
                'date_resolved' => Session::getCurrentTime(),
            ])) {
                $actions++;
            }
        }

        if ($actions > 0) {
            $task->addVolume($actions);
            $task->log(sprintf('Statusboard Lifecycle processed %d notice state transitions.', $actions));
            return 1;
        }

        return 0;
    }
}
