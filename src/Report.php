<?php

/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Statusboard;

use Glpi\DBAL\QueryExpression;
use Html;
use ITILCategory;

/**
 * Managerial report builder for Statusboard notices, category downtime,
 * unique alert views, tickets opened during active alerts, and deflection metrics.
 */
final class Report
{
    /**
     * Format duration in seconds into human-readable Portuguese string (e.g. "2d 4h 15m", "3h 20m", "45m")
     */
    public static function formatDuration(int $seconds): string
    {
        if ($seconds <= 0) {
            return '0m';
        }

        $days    = intdiv($seconds, 86400);
        $hours   = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        $parts = [];
        if ($days > 0) {
            $parts[] = $days . 'd';
        }
        if ($hours > 0) {
            $parts[] = $hours . 'h';
        }
        if ($minutes > 0 || $parts === []) {
            $parts[] = $minutes . 'm';
        }

        return implode(' ', $parts);
    }

    /**
     * Build complete managerial report data for the given filters
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public static function generate(array $filters = []): array
    {
        global $DB;

        NoticeView::ensureTableExists();

        $nowTs     = time();
        $dateTo    = self::sanitizeDate((string) ($filters['date_to'] ?? ''), date('Y-m-d', $nowTs));
        $dateFrom  = self::sanitizeDate((string) ($filters['date_from'] ?? ''), date('Y-m-d', strtotime('-30 days', $nowTs)));

        if ($dateFrom > $dateTo) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }

        $periodStartStr = $dateFrom . ' 00:00:00';
        $periodEndStr   = $dateTo . ' 23:59:59';
        $periodStartTs  = (int) strtotime($periodStartStr);
        $periodEndTs    = min((int) strtotime($periodEndStr), $nowTs);
        $periodSeconds  = max(3600, $periodEndTs - $periodStartTs);

        $table     = Notice::getTable();
        $linkTable = Notice_ITILCategory::getTable();

        $where = [
            "{$table}.is_deleted" => 0,
            new QueryExpression(
                "(COALESCE(`{$table}`.`date_start`, `{$table}`.`date_creation`) <= '{$DB->escape($periodEndStr)}' "
                . "AND (COALESCE(`{$table}`.`date_resolved`, `{$table}`.`date_end`) IS NULL "
                . "OR COALESCE(`{$table}`.`date_resolved`, `{$table}`.`date_end`) >= '{$DB->escape($periodStartStr)}' "
                . "OR `{$table}`.`status` = 'active'))"
            ),
        ];

        $entityCriteria = getEntitiesRestrictCriteria($table, 'entities_id', '', true);
        if (!empty($entityCriteria)) {
            $where[] = $entityCriteria;
        }

        if (!empty($filters['notice_type'])) {
            $where["{$table}.notice_type"] = (string) $filters['notice_type'];
        }
        if (!empty($filters['severity'])) {
            $where["{$table}.severity"] = (string) $filters['severity'];
        }
        if (!empty($filters['status'])) {
            $where["{$table}.status"] = (string) $filters['status'];
        }

        $query = [
            'SELECT'   => ["{$table}.*"],
            'DISTINCT' => true,
            'FROM'     => $table,
            'WHERE'    => $where,
            'ORDER'    => [
                new QueryExpression("COALESCE(`{$table}`.`date_start`, `{$table}`.`date_creation`) DESC"),
                "{$table}.id DESC",
            ],
        ];

        $filterCategoryId = (int) ($filters['category_id'] ?? 0);
        if ($filterCategoryId > 0) {
            $ancestors = array_values(array_filter(
                array_map('intval', getAncestorsOf(ITILCategory::getTable(), $filterCategoryId)),
                static fn(int $id): bool => $id > 0 && $id !== $filterCategoryId
            ));

            $query['INNER JOIN'] = [
                "{$linkTable} AS link" => [
                    'ON' => [
                        'link' => 'plugin_statusboard_notices_id',
                        $table => 'id',
                    ],
                ],
            ];

            $catOr = [['link.itilcategories_id' => $filterCategoryId]];
            if ($ancestors !== []) {
                $catOr[] = [
                    'link.itilcategories_id'     => $ancestors,
                    'link.include_subcategories' => 1,
                ];
            }
            $query['WHERE'][] = ['OR' => $catOr];
        }

        $typeLabels = Notice::getTypeLabels();
        $sevLabels  = Notice::getSeverityLabels();
        $statLabels = Notice::getStatusLabels();
        $behLabels  = Notice::getBehaviorLabels();

        $noticesList             = [];
        $noticeIds               = [];
        $categoryBuckets         = [];
        $typeCounts              = array_fill_keys(array_keys($typeLabels), 0);
        $severityCounts          = array_fill_keys(array_keys($sevLabels), 0);
        $totalViews              = 0;
        $totalTicketsOpened      = 0;
        $totalSubscribers        = 0;
        $totalDowntimeSeconds    = 0;
        $totalMaintenanceSeconds = 0;
        $mttrSamples             = [];
        $activeCount             = 0;
        $resolvedCount           = 0;
        $scheduledCount          = 0;

        foreach ($DB->request($query) as $row) {
            $noticeId  = (int) $row['id'];
            $noticeIds[] = $noticeId;

            $type     = (string) ($row['notice_type'] ?? Notice::TYPE_OUTAGE);
            $severity = (string) ($row['severity'] ?? Notice::SEVERITY_HIGH);
            $status   = (string) ($row['status'] ?? Notice::STATUS_ACTIVE);
            $behavior = (string) ($row['ticket_behavior'] ?? Notice::BEHAVIOR_INFORMATIVE);

            if (isset($typeCounts[$type])) {
                $typeCounts[$type]++;
            }
            if (isset($severityCounts[$severity])) {
                $severityCounts[$severity]++;
            }

            if ($status === Notice::STATUS_ACTIVE) {
                $activeCount++;
            } elseif ($status === Notice::STATUS_RESOLVED) {
                $resolvedCount++;
            } elseif ($status === Notice::STATUS_SCHEDULED) {
                $scheduledCount++;
            }

            // Compute actual duration & duration clamped inside selected period
            $startStr = !empty($row['date_start']) ? (string) $row['date_start'] : (string) ($row['date_creation'] ?? '');
            $startTs  = $startStr !== '' ? (int) strtotime($startStr) : 0;

            $endTs = 0;
            if ($status === Notice::STATUS_RESOLVED) {
                $resStr = !empty($row['date_resolved']) ? (string) $row['date_resolved'] : (string) ($row['date_mod'] ?? '');
                $endTs  = $resStr !== '' ? (int) strtotime($resStr) : $nowTs;
            } elseif ($status === Notice::STATUS_ACTIVE) {
                $endTs = $nowTs;
            } elseif (!empty($row['date_end']) && $status !== Notice::STATUS_DRAFT && $status !== Notice::STATUS_SCHEDULED) {
                $endTs = (int) strtotime((string) $row['date_end']);
            }

            $fullDurationSeconds = ($startTs > 0 && $endTs > $startTs) ? ($endTs - $startTs) : 0;

            $clampedDurationSeconds = 0;
            if ($startTs > 0 && $endTs > $startTs) {
                $effStart = max($startTs, $periodStartTs);
                $effEnd   = min($endTs, $periodEndTs);
                if ($effEnd > $effStart) {
                    $clampedDurationSeconds = $effEnd - $effStart;
                }
            }

            $isDowntimeType = in_array($type, [Notice::TYPE_OUTAGE, Notice::TYPE_DEGRADATION], true);
            if ($isDowntimeType) {
                $totalDowntimeSeconds += $clampedDurationSeconds;
                if ($status === Notice::STATUS_RESOLVED && $fullDurationSeconds > 0) {
                    $mttrSamples[] = $fullDurationSeconds;
                }
            } elseif ($type === Notice::TYPE_MAINTENANCE) {
                $totalMaintenanceSeconds += $clampedDurationSeconds;
            }

            $views        = (int) ($row['views_count'] ?? 0);
            $uniqueUsers  = NoticeView::countUniqueUsersForNotice($noticeId);
            if ($uniqueUsers === 0 && $views > 0) {
                // Backward compatibility for alerts displayed before glpi_plugin_statusboard_views existed
                $uniqueUsers = $views;
            }
            $ticketsOpen  = (int) ($row['tickets_opened_count'] ?? 0);
            $subscribers  = NoticeSubscriber::countForNotice($noticeId);
            $avoided      = max(0, $views - $ticketsOpen);
            $deflection   = $views > 0 ? round(($avoided / $views) * 100, 1) : null;

            $totalViews         += $views;
            $totalTicketsOpened += $ticketsOpen;
            $totalSubscribers   += $subscribers;

            $categories = Notice_ITILCategory::getCategoriesForNotice($noticeId);

            foreach ($categories as $cat) {
                $cId = (int) $cat['itilcategories_id'];
                if (!isset($categoryBuckets[$cId])) {
                    $categoryBuckets[$cId] = [
                        'category_id'         => $cId,
                        'category_name'       => (string) $cat['completename'],
                        'notices_count'       => 0,
                        'outage_count'        => 0,
                        'degradation_count'   => 0,
                        'maintenance_count'   => 0,
                        'downtime_seconds'    => 0,
                        'maintenance_seconds' => 0,
                        'mttr_samples'        => [],
                        'views_count'         => 0,
                        'unique_users_sum'    => 0,
                        'tickets_opened'      => 0,
                        'subscribers_count'   => 0,
                    ];
                }

                $categoryBuckets[$cId]['notices_count']++;
                if ($type === Notice::TYPE_OUTAGE) {
                    $categoryBuckets[$cId]['outage_count']++;
                } elseif ($type === Notice::TYPE_DEGRADATION) {
                    $categoryBuckets[$cId]['degradation_count']++;
                } elseif ($type === Notice::TYPE_MAINTENANCE) {
                    $categoryBuckets[$cId]['maintenance_count']++;
                }

                if ($isDowntimeType) {
                    $categoryBuckets[$cId]['downtime_seconds'] += $clampedDurationSeconds;
                    if ($status === Notice::STATUS_RESOLVED && $fullDurationSeconds > 0) {
                        $categoryBuckets[$cId]['mttr_samples'][] = $fullDurationSeconds;
                    }
                } elseif ($type === Notice::TYPE_MAINTENANCE) {
                    $categoryBuckets[$cId]['maintenance_seconds'] += $clampedDurationSeconds;
                }

                $categoryBuckets[$cId]['views_count']       += $views;
                $categoryBuckets[$cId]['unique_users_sum']  += $uniqueUsers;
                $categoryBuckets[$cId]['tickets_opened']    += $ticketsOpen;
                $categoryBuckets[$cId]['subscribers_count'] += $subscribers;
            }

            $noticesList[] = [
                'id'                 => $noticeId,
                'name'               => (string) $row['name'],
                'notice_type'        => $type,
                'notice_type_label'  => $typeLabels[$type] ?? $type,
                'severity'           => $severity,
                'severity_label'     => $sevLabels[$severity] ?? $severity,
                'severity_color'     => Notice::getSeverityColor($severity, $type),
                'status'             => $status,
                'status_label'       => $statLabels[$status] ?? $status,
                'ticket_behavior'    => $behavior,
                'behavior_label'     => $behLabels[$behavior] ?? $behavior,
                'categories'         => $categories,
                'categories_text'    => implode(', ', array_column($categories, 'completename')),
                'date_start_fmt'     => $startStr !== '' ? Html::convDateTime($startStr) : '-',
                'date_end_fmt'       => !empty($row['date_end']) ? Html::convDateTime((string) $row['date_end']) : '-',
                'date_resolved_fmt'  => !empty($row['date_resolved']) ? Html::convDateTime((string) $row['date_resolved']) : '-',
                'duration_seconds'   => $fullDurationSeconds,
                'duration_fmt'       => self::formatDuration($fullDurationSeconds),
                'views_count'        => $views,
                'unique_users'       => $uniqueUsers,
                'tickets_opened'     => $ticketsOpen,
                'avoided_estimated'  => $avoided,
                'deflection_rate'    => $deflection,
                'subscribers_count'  => $subscribers,
                'form_url'           => Notice::getFormURLWithID($noticeId),
            ];
        }

        // Compute distinct unique people across all filtered notices
        $overallUniqueViewers = 0;
        if ($noticeIds !== [] && $DB->tableExists(NoticeView::getTable())) {
            $res = $DB->request([
                'SELECT' => [new QueryExpression('COUNT(DISTINCT `users_id`) AS total')],
                'FROM'   => NoticeView::getTable(),
                'WHERE'  => ['plugin_statusboard_notices_id' => $noticeIds],
            ])->current();
            $overallUniqueViewers = (int) ($res['total'] ?? 0);
        }
        if ($overallUniqueViewers === 0 && $totalViews > 0) {
            $overallUniqueViewers = $totalViews;
        }

        // Finalize per-category ranking with uptime %, MTTR and deflection
        $byCategory = [];
        $maxCatDowntime = 1;
        foreach ($categoryBuckets as $bucket) {
            if ($bucket['downtime_seconds'] > $maxCatDowntime) {
                $maxCatDowntime = $bucket['downtime_seconds'];
            }
        }

        foreach ($categoryBuckets as $bucket) {
            $dt         = min($bucket['downtime_seconds'], $periodSeconds);
            $uptimePct  = round(max(0.0, 100.0 - (($dt / $periodSeconds) * 100.0)), 2);
            $mttrSec    = $bucket['mttr_samples'] !== []
                ? (int) round(array_sum($bucket['mttr_samples']) / count($bucket['mttr_samples']))
                : 0;
            $cAvoided   = max(0, $bucket['views_count'] - $bucket['tickets_opened']);
            $cDefl      = $bucket['views_count'] > 0
                ? round(($cAvoided / $bucket['views_count']) * 100, 1)
                : null;

            $byCategory[] = [
                'category_id'         => $bucket['category_id'],
                'category_name'       => $bucket['category_name'],
                'notices_count'       => $bucket['notices_count'],
                'outage_count'        => $bucket['outage_count'],
                'degradation_count'   => $bucket['degradation_count'],
                'maintenance_count'   => $bucket['maintenance_count'],
                'downtime_seconds'    => $bucket['downtime_seconds'],
                'downtime_fmt'        => self::formatDuration($bucket['downtime_seconds']),
                'downtime_bar_pct'    => $bucket['downtime_seconds'] > 0
                    ? max(4, (int) round(($bucket['downtime_seconds'] / $maxCatDowntime) * 100))
                    : 0,
                'maintenance_fmt'     => self::formatDuration($bucket['maintenance_seconds']),
                'uptime_pct'          => $uptimePct,
                'mttr_seconds'        => $mttrSec,
                'mttr_fmt'            => $mttrSec > 0 ? self::formatDuration($mttrSec) : '—',
                'views_count'         => $bucket['views_count'],
                'unique_users'        => $bucket['unique_users_sum'],
                'tickets_opened'      => $bucket['tickets_opened'],
                'avoided_estimated'   => $cAvoided,
                'deflection_rate'     => $cDefl,
                'subscribers_count'   => $bucket['subscribers_count'],
            ];
        }

        usort($byCategory, static function (array $a, array $b): int {
            if ($b['downtime_seconds'] !== $a['downtime_seconds']) {
                return $b['downtime_seconds'] <=> $a['downtime_seconds'];
            }
            return $b['notices_count'] <=> $a['notices_count'];
        });

        // Build chart breakdowns
        $totalNotices = count($noticesList);
        $byType = [];
        $typeColors = [
            Notice::TYPE_OUTAGE      => 'red',
            Notice::TYPE_DEGRADATION => 'orange',
            Notice::TYPE_MAINTENANCE => 'azure',
            Notice::TYPE_INFO        => 'cyan',
        ];
        foreach ($typeLabels as $key => $label) {
            $cnt = $typeCounts[$key] ?? 0;
            $byType[] = [
                'key'   => $key,
                'label' => $label,
                'count' => $cnt,
                'pct'   => $totalNotices > 0 ? round(($cnt / $totalNotices) * 100, 1) : 0,
                'color' => $typeColors[$key] ?? 'blue',
            ];
        }

        $bySeverity = [];
        $sevColors = [
            Notice::SEVERITY_CRITICAL => 'red',
            Notice::SEVERITY_HIGH     => 'orange',
            Notice::SEVERITY_MEDIUM   => 'yellow',
            Notice::SEVERITY_LOW      => 'blue',
        ];
        foreach ([Notice::SEVERITY_CRITICAL, Notice::SEVERITY_HIGH, Notice::SEVERITY_MEDIUM, Notice::SEVERITY_LOW] as $key) {
            $cnt = $severityCounts[$key] ?? 0;
            $bySeverity[] = [
                'key'   => $key,
                'label' => $sevLabels[$key] ?? $key,
                'count' => $cnt,
                'pct'   => $totalNotices > 0 ? round(($cnt / $totalNotices) * 100, 1) : 0,
                'color' => $sevColors[$key] ?? 'blue',
            ];
        }

        $overallMttrSec    = $mttrSamples !== [] ? (int) round(array_sum($mttrSamples) / count($mttrSamples)) : 0;
        $overallAvoided    = max(0, $totalViews - $totalTicketsOpened);
        $overallDeflection = $totalViews > 0 ? round(($overallAvoided / $totalViews) * 100, 1) : null;

        // Available categories for filter dropdown
        $catTable    = ITILCategory::getTable();
        $catWhere    = getEntitiesRestrictCriteria($catTable, 'entities_id', '', true);
        $categoriesOptions = [];
        foreach ($DB->request(['SELECT' => ['id', 'completename'], 'FROM' => $catTable, 'WHERE' => $catWhere, 'ORDER' => ['completename ASC']]) as $cRow) {
            $categoriesOptions[(int) $cRow['id']] = (string) $cRow['completename'];
        }

        return [
            'period' => [
                'date_from' => $dateFrom,
                'date_to'   => $dateTo,
            ],
            'summary' => [
                'total_notices'             => $totalNotices,
                'active_count'              => $activeCount,
                'resolved_count'            => $resolvedCount,
                'scheduled_count'           => $scheduledCount,
                'total_downtime_seconds'    => $totalDowntimeSeconds,
                'total_downtime_fmt'        => self::formatDuration($totalDowntimeSeconds),
                'total_maintenance_seconds' => $totalMaintenanceSeconds,
                'total_maintenance_fmt'     => self::formatDuration($totalMaintenanceSeconds),
                'mttr_seconds'              => $overallMttrSec,
                'mttr_fmt'                  => $overallMttrSec > 0 ? self::formatDuration($overallMttrSec) : '—',
                'total_views'               => $totalViews,
                'unique_viewers'            => $overallUniqueViewers,
                'tickets_opened'            => $totalTicketsOpened,
                'avoided_estimated'         => $overallAvoided,
                'deflection_rate'           => $overallDeflection,
                'total_subscribers'         => $totalSubscribers,
            ],
            'by_category'        => $byCategory,
            'by_type'            => $byType,
            'by_severity'        => $bySeverity,
            'notices'            => $noticesList,
            'categories_options' => $categoriesOptions,
        ];
    }

    private static function sanitizeDate(string $value, string $fallback): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return $value;
        }
        return $fallback;
    }
}
