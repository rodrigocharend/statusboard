<?php

/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Statusboard;

use Change;
use CommonDBTM;
use Glpi\Application\View\TemplateRenderer;
use Glpi\DBAL\QueryExpression;
use Glpi\RichText\RichText;
use Html;
use ITILCategory;
use Location;
use NotificationEvent;
use Plugin;
use Problem;
use Session;
use Ticket;

final class Notice extends CommonDBTM
{
    public static string $rightname = 'plugin_statusboard_notice';
    public bool $dohistory          = true;

    public const TYPE_OUTAGE      = 'outage';
    public const TYPE_DEGRADATION = 'degradation';
    public const TYPE_MAINTENANCE = 'maintenance';
    public const TYPE_INFO        = 'info';

    public const SEVERITY_LOW      = 'low';
    public const SEVERITY_MEDIUM   = 'medium';
    public const SEVERITY_HIGH     = 'high';
    public const SEVERITY_CRITICAL = 'critical';

    public const STATUS_DRAFT     = 'draft';
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_ACTIVE    = 'active';
    public const STATUS_RESOLVED  = 'resolved';
    public const STATUS_CANCELLED = 'cancelled';

    public const BEHAVIOR_INFORMATIVE = 'informative';
    public const BEHAVIOR_CONFIRM     = 'confirm';
    public const BEHAVIOR_BLOCK       = 'block';

    public static function getTable($classname = null): string
    {
        return 'glpi_plugin_statusboard_notices';
    }

    public static function getTypeName($nb = 0): string
    {
        return _n('Outage Notice', 'Outage Notices', $nb, 'statusboard');
    }

    public static function getIcon(): string
    {
        return 'ti ti-broadcast';
    }

    /**
     * @return array<string, mixed>
     */
    public static function getMenuContent(): array
    {
        $menu = [];
        if (Session::haveRight(self::$rightname, READ)) {
            $webDir    = Config::getWebPath(false);
            $canManage = Session::haveRight(self::$rightname, CREATE)
                || Session::haveRight(self::$rightname, UPDATE);

            $menu = [
                'title'   => __('Statusboard', 'statusboard'),
                'page'    => $webDir . '/board',
                'icon'    => self::getIcon(),
                'links'   => [],
                'options' => [
                    'board' => [
                        'title' => __('Statusboard (Overview)', 'statusboard'),
                        'page'  => $webDir . '/board',
                        'icon'  => 'ti ti-layout-dashboard',
                    ],
                ],
            ];

            if ($canManage) {
                $menu['links']['search']     = $webDir . '/front/notice.php';
                $menu['options']['manage']   = [
                    'title' => __('Manage Notices', 'statusboard'),
                    'page'  => $webDir . '/front/notice.php',
                    'icon'  => 'ti ti-list',
                    'links' => [
                        'search' => $webDir . '/front/notice.php',
                    ],
                ];
                $menu['options']['reports']  = [
                    'title' => __('Reports', 'statusboard'),
                    'page'  => $webDir . '/reports',
                    'icon'  => 'ti ti-chart-bar',
                ];
            }

            if (Session::haveRight(self::$rightname, CREATE)) {
                $menu['links']['add']                        = $webDir . '/front/notice.form.php';
                $menu['options']['manage']['links']['add']   = $webDir . '/front/notice.form.php';
            }

            if (Session::haveRight(Config::$rightname, UPDATE)) {
                $menu['links']['config'] = $webDir . '/front/config.form.php';
            }
        }

        return $menu;
    }

    /**
     * @return array<string, string>
     */
    public static function getTypeLabels(): array
    {
        return [
            self::TYPE_OUTAGE      => __('Outage', 'statusboard'),
            self::TYPE_DEGRADATION => __('Degradation / Slowness', 'statusboard'),
            self::TYPE_MAINTENANCE => __('Scheduled Maintenance', 'statusboard'),
            self::TYPE_INFO        => __('Information', 'statusboard'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function getSeverityLabels(): array
    {
        return [
            self::SEVERITY_LOW      => __('Low', 'statusboard'),
            self::SEVERITY_MEDIUM   => __('Medium', 'statusboard'),
            self::SEVERITY_HIGH     => __('High', 'statusboard'),
            self::SEVERITY_CRITICAL => __('Critical', 'statusboard'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function getStatusLabels(): array
    {
        return [
            self::STATUS_DRAFT     => __('Draft', 'statusboard'),
            self::STATUS_SCHEDULED => __('Scheduled', 'statusboard'),
            self::STATUS_ACTIVE    => __('Active', 'statusboard'),
            self::STATUS_RESOLVED  => __('Resolved', 'statusboard'),
            self::STATUS_CANCELLED => __('Cancelled', 'statusboard'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function getBehaviorLabels(): array
    {
        return [
            self::BEHAVIOR_INFORMATIVE => __('Informative only (shows alert)', 'statusboard'),
            self::BEHAVIOR_CONFIRM     => __('Require confirmation before creating ticket', 'statusboard'),
            self::BEHAVIOR_BLOCK       => __('Block ticket creation for this category', 'statusboard'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function getLinkedItemTypes(): array
    {
        return [
            ''            => __('None', 'statusboard'),
            Ticket::class => Ticket::getTypeName(1),
            Problem::class => Problem::getTypeName(1),
            Change::class => Change::getTypeName(1),
        ];
    }

    public static function canBypassBlock(): bool
    {
        return Session::haveRight(self::$rightname, Profile::RIGHT_BYPASS_BLOCK);
    }

    public function defineTabs($options = []): array
    {
        $ong = [];
        $this->addDefaultFormTab($ong);
        $this->addStandardTab(Notice_ITILCategory::class, $ong, $options);
        $this->addStandardTab(NoticeUpdate::class, $ong, $options);
        $this->addStandardTab(NoticeSubscriber::class, $ong, $options);
        $this->addStandardTab(\Log::class, $ong, $options);

        return $ong;
    }

    public function prepareInputForAdd($input): array|false
    {
        if (empty($input['name'])) {
            Session::addMessageAfterRedirect(
                __('Notice title is required.', 'statusboard'),
                false,
                ERROR
            );
            return false;
        }

        $input['users_id'] = (int) ($input['users_id'] ?? Session::getLoginUserID());
        $input             = $this->normalizeDatesAndEnums($input);

        return $input;
    }

    public function prepareInputForUpdate($input): array|false
    {
        $input = $this->normalizeDatesAndEnums($input);

        if (($input['status'] ?? '') === self::STATUS_RESOLVED && empty($input['date_resolved']) && empty($this->fields['date_resolved'])) {
            $input['date_resolved'] = Session::getCurrentTime();
        }

        return $input;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function normalizeDatesAndEnums(array $input): array
    {
        foreach (['date_start', 'date_end', 'date_resolved'] as $dateField) {
            if (array_key_exists($dateField, $input) && ($input[$dateField] === '' || $input[$dateField] === 'NULL')) {
                $input[$dateField] = null;
            }
        }

        if (isset($input['itemtype_linked']) && !in_array($input['itemtype_linked'], ['', Ticket::class, Problem::class, Change::class], true)) {
            $input['itemtype_linked'] = '';
            $input['items_id_linked'] = 0;
        }

        if (empty($input['itemtype_linked'])) {
            $input['items_id_linked'] = 0;
        }

        return $input;
    }

    public function post_addItem(): void
    {
        $this->syncCategoriesFromInput($this->input);
    }

    public function post_updateItem($history = 1): void
    {
        if (!empty($this->input['sync_notice_categories'])) {
            $this->syncCategoriesFromInput($this->input);
        }

        $statusChanged = in_array('status', $this->updates, true);
        if ($statusChanged && ($this->fields['status'] ?? '') === self::STATUS_RESOLVED) {
            NoticeSubscriber::notifyResolved($this);
            NotificationEvent::raiseEvent('resolved', $this);
        }
    }

    /**
     * Synchronize linked ITILCategories directly from main notice form submission
     *
     * @param array<string, mixed> $input
     */
    private function syncCategoriesFromInput(array $input): void
    {
        global $DB;

        $noticeId = (int) $this->getID();
        if ($noticeId <= 0 || !array_key_exists('sync_notice_categories', $input)) {
            return;
        }

        $rawCategories = $input['notice_categories'] ?? [];
        if (!is_array($rawCategories)) {
            $rawCategories = $rawCategories !== '' ? [$rawCategories] : [];
        }

        $selectedIds = array_values(array_unique(array_filter(
            array_map('intval', $rawCategories),
            static fn(int $id): bool => $id > 0
        )));

        $includeSubs = !empty($input['include_subcategories']) ? 1 : 0;
        $linkTable   = Notice_ITILCategory::getTable();

        // Remove categories unselected in the main form
        if ($selectedIds === []) {
            $DB->delete($linkTable, ['plugin_statusboard_notices_id' => $noticeId]);
            return;
        }

        $existing = Notice_ITILCategory::getCategoriesForNotice($noticeId);
        $existingByCatId = [];
        foreach ($existing as $row) {
            $existingByCatId[(int) $row['itilcategories_id']] = (int) $row['link_id'];
        }

        foreach ($existingByCatId as $catId => $linkId) {
            if (!in_array($catId, $selectedIds, true)) {
                $DB->delete($linkTable, ['id' => $linkId]);
            }
        }

        $link = new Notice_ITILCategory();
        foreach ($selectedIds as $catId) {
            if (isset($existingByCatId[$catId])) {
                $link->update([
                    'id'                    => $existingByCatId[$catId],
                    'include_subcategories' => $includeSubs,
                ]);
            } else {
                $link->add([
                    'plugin_statusboard_notices_id' => $noticeId,
                    'itilcategories_id'             => $catId,
                    'include_subcategories'         => $includeSubs,
                ]);
            }
        }
    }

    public function showForm($ID, array $options = []): bool
    {
        global $DB;

        $this->initForm($ID, $options);

        $defaults = [
            'notice_type'         => self::TYPE_OUTAGE,
            'severity'            => self::SEVERITY_HIGH,
            'status'              => self::STATUS_ACTIVE,
            'ticket_behavior'     => self::BEHAVIOR_INFORMATIVE,
            'show_global_banner'  => 0,
            'show_on_central'     => 1,
            'is_public'           => 1,
            'allow_subscriptions' => 1,
            'auto_link_ticket'    => 0,
            'pre_notice_minutes'  => 60,
            'auto_resolve_on_end' => 0,
            'itemtype_linked'     => '',
            'items_id_linked'     => 0,
            'locations_id'        => 0,
        ];

        $fields = array_merge($defaults, $this->fields);

        // Load available ITILCategories for direct multi-select in the main form
        $entityId    = (int) ($fields['entities_id'] ?? $_SESSION['glpiactive_entity'] ?? 0);
        $catTable    = ITILCategory::getTable();
        $catWhere    = getEntitiesRestrictCriteria($catTable, 'entities_id', $entityId, true);
        $catIterator = $DB->request([
            'SELECT' => ['id', 'completename'],
            'FROM'   => $catTable,
            'WHERE'  => $catWhere,
            'ORDER'  => ['completename ASC'],
        ]);

        $availableCategories = [];
        foreach ($catIterator as $catRow) {
            $availableCategories[(int) $catRow['id']] = (string) $catRow['completename'];
        }

        $linkedCats            = $ID > 0 ? Notice_ITILCategory::getCategoriesForNotice((int) $ID) : [];
        $selectedCategoryIds   = array_map(static fn(array $r): int => (int) $r['itilcategories_id'], $linkedCats);
        $defaultIncludeSubs    = $linkedCats === [] ? true : (bool) ($linkedCats[0]['include_subcategories'] ?? true);

        TemplateRenderer::getInstance()->display('@statusboard/notice_form.html.twig', [
            'item'                         => $this,
            'fields'                       => $fields,
            'params'                       => $options,
            'type_labels'                  => self::getTypeLabels(),
            'severity_labels'              => self::getSeverityLabels(),
            'status_labels'                => self::getStatusLabels(),
            'behavior_labels'              => self::getBehaviorLabels(),
            'linked_itemtypes'             => self::getLinkedItemTypes(),
            'available_categories'         => $availableCategories,
            'selected_category_ids'        => $selectedCategoryIds,
            'default_include_subcategories' => $defaultIncludeSubs,
            'subscribers_count'            => $ID > 0 ? NoticeSubscriber::countForNotice((int) $ID) : 0,
            'categories_count'             => count($linkedCats),
            'deflection_rate'              => $this->computeDeflectionRate(),
        ]);

        return true;
    }

    public function computeDeflectionRate(): ?int
    {
        $views  = (int) ($this->fields['views_count'] ?? 0);
        $opened = (int) ($this->fields['tickets_opened_count'] ?? 0);
        if ($views <= 0) {
            return null;
        }
        $avoided = max(0, $views - $opened);
        return (int) round(($avoided / $views) * 100);
    }

    /**
     * @return array<int|string, mixed>
     */
    public function rawSearchOptions(): array
    {
        $tab = parent::rawSearchOptions();

        $tab[] = [
            'id'            => '2',
            'table'         => self::getTable(),
            'field'         => 'id',
            'name'          => __('ID'),
            'datatype'      => 'number',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'       => '3',
            'table'    => self::getTable(),
            'field'    => 'notice_type',
            'name'     => __('Type', 'statusboard'),
            'datatype' => 'specific',
        ];

        $tab[] = [
            'id'       => '4',
            'table'    => self::getTable(),
            'field'    => 'severity',
            'name'     => __('Severity', 'statusboard'),
            'datatype' => 'specific',
        ];

        $tab[] = [
            'id'       => '5',
            'table'    => self::getTable(),
            'field'    => 'status',
            'name'     => __('Status', 'statusboard'),
            'datatype' => 'specific',
        ];

        $tab[] = [
            'id'       => '6',
            'table'    => self::getTable(),
            'field'    => 'ticket_behavior',
            'name'     => __('Ticket Behavior', 'statusboard'),
            'datatype' => 'specific',
        ];

        $tab[] = [
            'id'       => '7',
            'table'    => self::getTable(),
            'field'    => 'date_start',
            'name'     => __('Start date', 'statusboard'),
            'datatype' => 'datetime',
        ];

        $tab[] = [
            'id'       => '8',
            'table'    => self::getTable(),
            'field'    => 'date_end',
            'name'     => __('Estimated recovery (ETA)', 'statusboard'),
            'datatype' => 'datetime',
        ];

        $tab[] = [
            'id'       => '10',
            'table'    => self::getTable(),
            'field'    => 'is_public',
            'name'     => __('Visible on Public Board', 'statusboard'),
            'datatype' => 'bool',
        ];

        $tab[] = [
            'id'            => '11',
            'table'         => self::getTable(),
            'field'         => 'views_count',
            'name'          => __('Alert Views', 'statusboard'),
            'datatype'      => 'number',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '12',
            'table'         => self::getTable(),
            'field'         => 'tickets_opened_count',
            'name'          => __('Tickets Opened', 'statusboard'),
            'datatype'      => 'number',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'       => '80',
            'table'    => 'glpi_entities',
            'field'    => 'completename',
            'name'     => \Entity::getTypeName(1),
            'datatype' => 'dropdown',
        ];

        return $tab;
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = []): string
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }

        return match ($field) {
            'notice_type'     => self::getTypeLabels()[$values[$field] ?? ''] ?? (string) ($values[$field] ?? ''),
            'severity'        => self::getSeverityLabels()[$values[$field] ?? ''] ?? (string) ($values[$field] ?? ''),
            'status'          => self::getStatusLabels()[$values[$field] ?? ''] ?? (string) ($values[$field] ?? ''),
            'ticket_behavior' => self::getBehaviorLabels()[$values[$field] ?? ''] ?? (string) ($values[$field] ?? ''),
            default           => parent::getSpecificValueToDisplay($field, $values, $options),
        };
    }

    /**
     * Find all active (or pre-notice scheduled) notices affecting a given ITILCategory,
     * including notices bound to ancestor categories with include_subcategories = 1.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getActiveNoticesForCategory(
        int $categoryId,
        ?int $entityId = null,
        ?int $locationId = null
    ): array {
        global $DB;

        if ($categoryId <= 0) {
            return [];
        }

        $ancestorIds = array_values(array_filter(
            array_map('intval', getAncestorsOf(ITILCategory::getTable(), $categoryId)),
            static fn(int $id): bool => $id > 0 && $id !== $categoryId
        ));

        $catCondition = [
            ['link.itilcategories_id' => $categoryId],
        ];
        if ($ancestorIds !== []) {
            $catCondition[] = [
                'link.itilcategories_id'     => $ancestorIds,
                'link.include_subcategories' => 1,
            ];
        }

        $table     = self::getTable();
        $linkTable = Notice_ITILCategory::getTable();
        $entities  = $entityId !== null ? $entityId : ($_SESSION['glpiactiveentities'] ?? 0);

        $where = [
            "{$table}.is_deleted" => 0,
            ['OR' => [
                "{$table}.status" => self::STATUS_ACTIVE,
                [
                    "{$table}.status"             => self::STATUS_SCHEDULED,
                    "{$table}.pre_notice_minutes" => ['>', 0],
                    new QueryExpression(
                        "(`{$table}`.`date_start` IS NOT NULL AND NOW() >= DATE_SUB(`{$table}`.`date_start`, INTERVAL `{$table}`.`pre_notice_minutes` MINUTE))"
                    ),
                ],
            ]],
            ['OR' => $catCondition],
        ];

        $entityCriteria = getEntitiesRestrictCriteria($table, 'entities_id', $entities, true);
        if (!empty($entityCriteria)) {
            $where[] = $entityCriteria;
        }

        if ($locationId !== null && $locationId > 0) {
            $where[] = ["{$table}.locations_id" => [0, $locationId]];
        }

        $iterator = $DB->request([
            'SELECT'   => ["{$table}.*"],
            'DISTINCT' => true,
            'FROM'     => $table,
            'INNER JOIN' => [
                "{$linkTable} AS link" => [
                    'ON' => [
                        'link' => 'plugin_statusboard_notices_id',
                        $table => 'id',
                    ],
                ],
            ],
            'WHERE' => $where,
            'ORDER' => [
                new QueryExpression("FIELD(`{$table}`.`severity`, 'critical', 'high', 'medium', 'low')"),
                "{$table}.date_start DESC",
                "{$table}.id DESC",
            ],
        ]);

        $results = [];
        $userId  = (int) Session::getLoginUserID();

        foreach ($iterator as $row) {
            $results[] = self::formatNoticePayload($row, $userId);
        }

        return $results;
    }

    /**
     * Global banner notices (active + show_global_banner = 1)
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getActiveGlobalBanners(): array
    {
        global $DB;

        if (!(bool) Config::getValue('enable_global_banner', 1)) {
            return [];
        }

        $table = self::getTable();
        $where = [
            "{$table}.is_deleted"         => 0,
            "{$table}.status"             => self::STATUS_ACTIVE,
            "{$table}.show_global_banner" => 1,
        ];

        $entityCriteria = getEntitiesRestrictCriteria($table, 'entities_id', '', true);
        if (!empty($entityCriteria)) {
            $where[] = $entityCriteria;
        }

        $iterator = $DB->request([
            'FROM'  => $table,
            'WHERE' => $where,
            'ORDER' => [
                new QueryExpression("FIELD(`severity`, 'critical', 'high', 'medium', 'low')"),
                'date_start DESC',
            ],
            'LIMIT' => 5,
        ]);

        $userId  = (int) Session::getLoginUserID();
        $results = [];
        foreach ($iterator as $row) {
            $results[] = self::formatNoticePayload($row, $userId);
        }

        return $results;
    }

    /**
     * Notices displayed on Central / Self-Service home widget
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getCentralNotices(): array
    {
        global $DB;

        if (!(bool) Config::getValue('enable_central_widget', 1)) {
            return [];
        }

        $table = self::getTable();
        $where = [
            "{$table}.is_deleted"      => 0,
            "{$table}.show_on_central" => 1,
            ['OR' => [
                "{$table}.status" => self::STATUS_ACTIVE,
                [
                    "{$table}.status" => self::STATUS_SCHEDULED,
                    new QueryExpression("(`{$table}`.`date_start` IS NULL OR `{$table}`.`date_start` <= DATE_ADD(NOW(), INTERVAL 7 DAY))"),
                ],
            ]],
        ];

        $entityCriteria = getEntitiesRestrictCriteria($table, 'entities_id', '', true);
        if (!empty($entityCriteria)) {
            $where[] = $entityCriteria;
        }

        $iterator = $DB->request([
            'FROM'  => $table,
            'WHERE' => $where,
            'ORDER' => [
                new QueryExpression("FIELD(`status`, 'active', 'scheduled')"),
                new QueryExpression("FIELD(`severity`, 'critical', 'high', 'medium', 'low')"),
                'date_start ASC',
            ],
            'LIMIT' => 10,
        ]);

        $userId  = (int) Session::getLoginUserID();
        $results = [];
        foreach ($iterator as $row) {
            $results[] = self::formatNoticePayload($row, $userId);
        }

        return $results;
    }

    /**
     * Full board payload (for authenticated Status Board and Public/TV NOC Board)
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public static function getBoardData(bool $publicOnly = false, array $filters = []): array
    {
        global $DB;

        $table        = self::getTable();
        $resolvedDays = (int) Config::getValue('show_resolved_days', 7);
        $baseWhere    = [
            "{$table}.is_deleted" => 0,
        ];

        if ($publicOnly) {
            $baseWhere["{$table}.is_public"] = 1;
        } else {
            $entityCriteria = getEntitiesRestrictCriteria($table, 'entities_id', '', true);
            if (!empty($entityCriteria)) {
                $baseWhere[] = $entityCriteria;
            }
        }

        if (!empty($filters['notice_type'])) {
            $baseWhere["{$table}.notice_type"] = (string) $filters['notice_type'];
        }
        if (!empty($filters['severity'])) {
            $baseWhere["{$table}.severity"] = (string) $filters['severity'];
        }
        if (!empty($filters['search'])) {
            $term        = '%' . $DB->escape((string) $filters['search']) . '%';
            $baseWhere[] = [
                'OR' => [
                    ["{$table}.name"    => ['LIKE', $term]],
                    ["{$table}.content" => ['LIKE', $term]],
                ],
            ];
        }

        $query = [
            'SELECT'   => ["{$table}.*"],
            'DISTINCT' => true,
            'FROM'     => $table,
            'WHERE'    => array_merge($baseWhere, [
                ['OR' => [
                    "{$table}.status" => [self::STATUS_ACTIVE, self::STATUS_SCHEDULED],
                    [
                        "{$table}.status" => self::STATUS_RESOLVED,
                        new QueryExpression(
                            "COALESCE(`{$table}`.`date_resolved`, `{$table}`.`date_mod`) >= DATE_SUB(NOW(), INTERVAL {$resolvedDays} DAY)"
                        ),
                    ],
                ]],
            ]),
            'ORDER' => [
                new QueryExpression("FIELD(`{$table}`.`severity`, 'critical', 'high', 'medium', 'low')"),
                "{$table}.date_start DESC",
                "{$table}.id DESC",
            ],
        ];

        if (!empty($filters['category_id'])) {
            $catId     = (int) $filters['category_id'];
            $linkTable = Notice_ITILCategory::getTable();
            $ancestors = array_values(array_filter(
                array_map('intval', getAncestorsOf(ITILCategory::getTable(), $catId)),
                static fn(int $id): bool => $id > 0 && $id !== $catId
            ));

            $query['INNER JOIN'] = [
                "{$linkTable} AS link" => [
                    'ON' => [
                        'link' => 'plugin_statusboard_notices_id',
                        $table => 'id',
                    ],
                ],
            ];

            $catOr = [['link.itilcategories_id' => $catId]];
            if ($ancestors !== []) {
                $catOr[] = [
                    'link.itilcategories_id'     => $ancestors,
                    'link.include_subcategories' => 1,
                ];
            }
            $query['WHERE'][] = ['OR' => $catOr];
        }

        $active    = [];
        $scheduled = [];
        $resolved  = [];
        $userId    = $publicOnly ? 0 : (int) Session::getLoginUserID();

        foreach ($DB->request($query) as $row) {
            $formatted = self::formatNoticePayload($row, $userId, !$publicOnly);
            match ($row['status']) {
                self::STATUS_ACTIVE    => $active[]    = $formatted,
                self::STATUS_SCHEDULED => $scheduled[] = $formatted,
                self::STATUS_RESOLVED  => $resolved[]  = $formatted,
                default                => null,
            };
        }

        // Compute overall health indicator
        $overallStatus = 'operational';
        $overallLabel  = __('All services are operating normally', 'statusboard');

        foreach ($active as $item) {
            if ($item['notice_type'] === self::TYPE_OUTAGE || $item['severity'] === self::SEVERITY_CRITICAL) {
                $overallStatus = 'outage';
                $overallLabel  = __('Active service outage in progress', 'statusboard');
                break;
            }
            if ($item['notice_type'] === self::TYPE_DEGRADATION) {
                $overallStatus = 'degraded';
                $overallLabel  = __('Partial service degradation', 'statusboard');
            } elseif ($overallStatus === 'operational' && $item['notice_type'] === self::TYPE_MAINTENANCE) {
                $overallStatus = 'maintenance';
                $overallLabel  = __('Scheduled maintenance in progress', 'statusboard');
            }
        }

        return [
            'overall_status' => $overallStatus,
            'overall_label'  => $overallLabel,
            'active'         => $active,
            'scheduled'      => $scheduled,
            'resolved'       => $resolved,
            'counts'         => [
                'active'    => count($active),
                'scheduled' => count($scheduled),
                'resolved'  => count($resolved),
            ],
            'generated_at'   => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * Format a DB row into a rich API/Template-ready array
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function formatNoticePayload(array $row, int $userId = 0, bool $includeInternal = true): array
    {
        $noticeId    = (int) $row['id'];
        $typeLabels  = self::getTypeLabels();
        $sevLabels   = self::getSeverityLabels();
        $statLabels  = self::getStatusLabels();
        $behLabels   = self::getBehaviorLabels();

        $categories  = Notice_ITILCategory::getCategoriesForNotice($noticeId);
        $updates     = NoticeUpdate::getUpdatesForNotice($noticeId, !$includeInternal);
        $latest      = $updates[0] ?? null;

        $linkedItem = null;
        if ($includeInternal && !empty($row['itemtype_linked']) && (int) ($row['items_id_linked'] ?? 0) > 0) {
            $itemtype = (string) $row['itemtype_linked'];
            $itemId   = (int) $row['items_id_linked'];
            if (class_exists($itemtype) && is_subclass_of($itemtype, CommonDBTM::class)) {
                $obj = new $itemtype();
                if ($obj->getFromDB($itemId)) {
                    $linkedItem = [
                        'itemtype' => $itemtype,
                        'id'       => $itemId,
                        'name'     => (string) $obj->getName(),
                        'url'      => $obj->getFormURLWithID($itemId),
                    ];
                }
            }
        }

        $locationName = '';
        if ((int) ($row['locations_id'] ?? 0) > 0) {
            $loc = new Location();
            if ($loc->getFromDB((int) $row['locations_id'])) {
                $locationName = (string) $loc->fields['completename'];
            }
        }

        $type     = (string) ($row['notice_type'] ?? self::TYPE_OUTAGE);
        $severity = (string) ($row['severity'] ?? self::SEVERITY_HIGH);
        $status   = (string) ($row['status'] ?? self::STATUS_ACTIVE);
        $behavior = (string) ($row['ticket_behavior'] ?? self::BEHAVIOR_INFORMATIVE);

        $isPreNotice = ($status === self::STATUS_SCHEDULED);

        return [
            'id'                  => $noticeId,
            'name'                => (string) ($row['name'] ?? ''),
            'content_html'        => RichText::getSafeHtml((string) ($row['content'] ?? '')),
            'content_text'        => RichText::getTextFromHtml((string) ($row['content'] ?? '')),
            'notice_type'         => $type,
            'notice_type_label'   => $typeLabels[$type] ?? $type,
            'severity'            => $severity,
            'severity_label'      => $sevLabels[$severity] ?? $severity,
            'severity_color'      => self::getSeverityColor($severity, $type),
            'type_icon'           => self::getTypeIcon($type),
            'status'              => $status,
            'status_label'        => $statLabels[$status] ?? $status,
            'is_pre_notice'       => $isPreNotice,
            'ticket_behavior'     => $behavior,
            'behavior_label'      => $behLabels[$behavior] ?? $behavior,
            'show_global_banner'  => (bool) ($row['show_global_banner'] ?? false),
            'allow_subscriptions' => (bool) ($row['allow_subscriptions'] ?? false),
            'auto_link_ticket'    => (bool) ($row['auto_link_ticket'] ?? false),
            'date_start'          => $row['date_start'] ?? null,
            'date_start_fmt'      => !empty($row['date_start']) ? Html::convDateTime((string) $row['date_start']) : '',
            'date_end'            => $row['date_end'] ?? null,
            'date_end_fmt'        => !empty($row['date_end']) ? Html::convDateTime((string) $row['date_end']) : '',
            'date_resolved'       => $row['date_resolved'] ?? null,
            'date_resolved_fmt'   => !empty($row['date_resolved']) ? Html::convDateTime((string) $row['date_resolved']) : '',
            'location_name'       => $locationName,
            'categories'          => $categories,
            'updates'             => $updates,
            'latest_update'       => $latest,
            'linked_item'         => $linkedItem,
            'subscribers_count'   => NoticeSubscriber::countForNotice($noticeId),
            'is_subscribed'       => $userId > 0 ? NoticeSubscriber::isSubscribed($noticeId, $userId) : false,
            'views_count'         => (int) ($row['views_count'] ?? 0),
            'tickets_opened_count' => (int) ($row['tickets_opened_count'] ?? 0),
            'form_url'            => $includeInternal ? self::getFormURLWithID($noticeId) : null,
            'board_url'           => Config::getWebPath() . '/board#notice-' . $noticeId,
        ];
    }

    public static function getSeverityColor(string $severity, string $type = ''): string
    {
        if ($type === self::TYPE_MAINTENANCE && $severity !== self::SEVERITY_CRITICAL) {
            return 'azure';
        }
        if ($type === self::TYPE_INFO) {
            return 'cyan';
        }

        return match ($severity) {
            self::SEVERITY_CRITICAL => 'red',
            self::SEVERITY_HIGH     => 'orange',
            self::SEVERITY_MEDIUM   => 'yellow',
            default                 => 'blue',
        };
    }

    public static function getTypeIcon(string $type): string
    {
        return match ($type) {
            self::TYPE_OUTAGE      => 'ti ti-alert-octagon',
            self::TYPE_DEGRADATION => 'ti ti-alert-triangle',
            self::TYPE_MAINTENANCE => 'ti ti-tool',
            default                => 'ti ti-info-circle',
        };
    }

    public static function incrementViews(int $noticeId): void
    {
        global $DB;
        if ($noticeId <= 0) {
            return;
        }

        $DB->update(
            self::getTable(),
            ['views_count' => new QueryExpression('`views_count` + 1')],
            ['id' => $noticeId]
        );
    }

    public static function incrementTicketsOpened(int $noticeId): void
    {
        global $DB;
        if ($noticeId <= 0) {
            return;
        }

        $DB->update(
            self::getTable(),
            ['tickets_opened_count' => new QueryExpression('`tickets_opened_count` + 1')],
            ['id' => $noticeId]
        );
    }
}
