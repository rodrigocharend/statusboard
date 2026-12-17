<?php

/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

use GlpiPlugin\Statusboard\Config;
use GlpiPlugin\Statusboard\Cron;
use GlpiPlugin\Statusboard\Notice;
use GlpiPlugin\Statusboard\NoticeView;
use GlpiPlugin\Statusboard\NotificationTargetNotice;
use GlpiPlugin\Statusboard\Profile;

/**
 * Plugin install process
 */
function plugin_statusboard_install(): bool
{
    global $DB;

    $migration = new Migration(PLUGIN_STATUSBOARD_VERSION);
    $defaultCharset   = DBConnection::getDefaultCharset();
    $defaultCollation = DBConnection::getDefaultCollation();
    $defaultKeySign   = DBConnection::getDefaultPrimaryKeySignOption();

    // 1. Main Notices table
    $noticesTable = 'glpi_plugin_statusboard_notices';
    if (!$DB->tableExists($noticesTable)) {
        $query = "CREATE TABLE `{$noticesTable}` (
            `id` int {$defaultKeySign} NOT NULL AUTO_INCREMENT,
            `entities_id` int {$defaultKeySign} NOT NULL DEFAULT '0',
            `is_recursive` tinyint NOT NULL DEFAULT '0',
            `name` varchar(255) NOT NULL DEFAULT '',
            `content` longtext,
            `notice_type` varchar(32) NOT NULL DEFAULT 'outage',
            `severity` varchar(32) NOT NULL DEFAULT 'high',
            `status` varchar(32) NOT NULL DEFAULT 'active',
            `ticket_behavior` varchar(32) NOT NULL DEFAULT 'informative',
            `show_global_banner` tinyint NOT NULL DEFAULT '0',
            `show_on_central` tinyint NOT NULL DEFAULT '1',
            `is_public` tinyint NOT NULL DEFAULT '1',
            `allow_subscriptions` tinyint NOT NULL DEFAULT '1',
            `auto_link_ticket` tinyint NOT NULL DEFAULT '0',
            `itemtype_linked` varchar(100) DEFAULT NULL,
            `items_id_linked` int {$defaultKeySign} NOT NULL DEFAULT '0',
            `locations_id` int {$defaultKeySign} NOT NULL DEFAULT '0',
            `date_start` timestamp NULL DEFAULT NULL,
            `date_end` timestamp NULL DEFAULT NULL,
            `date_resolved` timestamp NULL DEFAULT NULL,
            `pre_notice_minutes` int {$defaultKeySign} NOT NULL DEFAULT '0',
            `auto_resolve_on_end` tinyint NOT NULL DEFAULT '0',
            `views_count` int {$defaultKeySign} NOT NULL DEFAULT '0',
            `tickets_opened_count` int {$defaultKeySign} NOT NULL DEFAULT '0',
            `users_id` int {$defaultKeySign} NOT NULL DEFAULT '0',
            `is_deleted` tinyint NOT NULL DEFAULT '0',
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `entities_id` (`entities_id`),
            KEY `is_recursive` (`is_recursive`),
            KEY `status` (`status`),
            KEY `notice_type` (`notice_type`),
            KEY `severity` (`severity`),
            KEY `locations_id` (`locations_id`),
            KEY `date_start` (`date_start`),
            KEY `date_end` (`date_end`),
            KEY `is_deleted` (`is_deleted`),
            KEY `item_linked` (`itemtype_linked`, `items_id_linked`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$defaultCharset} COLLATE={$defaultCollation} ROW_FORMAT=DYNAMIC;";
        $DB->doQuery($query);
    }

    // 2. Notice <-> ITILCategory N:N link table
    $catTable = 'glpi_plugin_statusboard_notices_itilcategories';
    if (!$DB->tableExists($catTable)) {
        $query = "CREATE TABLE `{$catTable}` (
            `id` int {$defaultKeySign} NOT NULL AUTO_INCREMENT,
            `plugin_statusboard_notices_id` int {$defaultKeySign} NOT NULL DEFAULT '0',
            `itilcategories_id` int {$defaultKeySign} NOT NULL DEFAULT '0',
            `include_subcategories` tinyint NOT NULL DEFAULT '1',
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`plugin_statusboard_notices_id`, `itilcategories_id`),
            KEY `itilcategories_id` (`itilcategories_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$defaultCharset} COLLATE={$defaultCollation} ROW_FORMAT=DYNAMIC;";
        $DB->doQuery($query);
    }

    // 3. Timeline updates table
    $updatesTable = 'glpi_plugin_statusboard_noticeupdates';
    if (!$DB->tableExists($updatesTable)) {
        $query = "CREATE TABLE `{$updatesTable}` (
            `id` int {$defaultKeySign} NOT NULL AUTO_INCREMENT,
            `plugin_statusboard_notices_id` int {$defaultKeySign} NOT NULL DEFAULT '0',
            `users_id` int {$defaultKeySign} NOT NULL DEFAULT '0',
            `update_status` varchar(32) NOT NULL DEFAULT 'update',
            `content` longtext,
            `is_public` tinyint NOT NULL DEFAULT '1',
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `plugin_statusboard_notices_id` (`plugin_statusboard_notices_id`),
            KEY `date_creation` (`date_creation`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$defaultCharset} COLLATE={$defaultCollation} ROW_FORMAT=DYNAMIC;";
        $DB->doQuery($query);
    }

    // 4. Subscribers table ("Me avise quando normalizar")
    $subsTable = 'glpi_plugin_statusboard_subscribers';
    if (!$DB->tableExists($subsTable)) {
        $query = "CREATE TABLE `{$subsTable}` (
            `id` int {$defaultKeySign} NOT NULL AUTO_INCREMENT,
            `plugin_statusboard_notices_id` int {$defaultKeySign} NOT NULL DEFAULT '0',
            `users_id` int {$defaultKeySign} NOT NULL DEFAULT '0',
            `email` varchar(255) NOT NULL DEFAULT '',
            `notified_at` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`plugin_statusboard_notices_id`, `users_id`, `email`),
            KEY `plugin_statusboard_notices_id` (`plugin_statusboard_notices_id`),
            KEY `users_id` (`users_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$defaultCharset} COLLATE={$defaultCollation} ROW_FORMAT=DYNAMIC;";
        $DB->doQuery($query);
    }

    // 5. Unique viewer tracking table (for Reports)
    NoticeView::ensureTableExists();

    $migration->executeMigration();

    // Default plugin configuration
    Config::installDefaults();

    // Initialize default profile rights
    Profile::installRights();

    // Register GLPI CronTask for automated scheduling & auto-resolution
    CronTask::register(
        Cron::class,
        'Lifecycle',
        MINUTE_TIMESTAMP * 5,
        [
            'comment' => __('Automatically activates scheduled maintenances, auto-resolves expired notices, and notifies subscribers.', 'statusboard'),
            'mode'    => CronTask::MODE_EXTERNAL,
        ]
    );

    // Install default notification template and notifications
    plugin_statusboard_install_notifications();

    return true;
}

/**
 * Install GLPI notification templates and default notifications for Statusboard
 */
function plugin_statusboard_install_notifications(): void
{
    global $DB;

    $template = new NotificationTemplate();
    $existing = $DB->request([
        'FROM'  => NotificationTemplate::getTable(),
        'WHERE' => ['itemtype' => Notice::class],
    ]);

    $templateId = 0;
    if (count($existing) === 0) {
        $templateId = (int) $template->add([
            'name'     => 'Statusboard Notice',
            'itemtype' => Notice::class,
            'comment'  => 'Default notification template for Statusboard notices',
        ]);

        if ($templateId > 0) {
            $translation = new NotificationTemplateTranslation();
            $translation->add([
                'notificationtemplates_id' => $templateId,
                'language'                 => '',
                'subject'                  => '[##notice.type##] ##notice.name## - ##notice.status##',
                'content_text'             => "##notice.name##\n\n"
                    . "Status: ##notice.status##\n"
                    . "Type: ##notice.type##\n"
                    . "Severity: ##notice.severity##\n"
                    . "ETA: ##notice.date_end##\n\n"
                    . "##notice.content##\n\n"
                    . "Latest update:\n##notice.last_update##\n\n"
                    . "View on Statusboard: ##notice.url##",
                'content_html'             => '<h2>##notice.name##</h2>'
                    . '<p><strong>Status:</strong> ##notice.status## | '
                    . '<strong>Type:</strong> ##notice.type## | '
                    . '<strong>Severity:</strong> ##notice.severity##</p>'
                    . '<p><strong>Estimated recovery (ETA):</strong> ##notice.date_end##</p>'
                    . '<div>##notice.content##</div>'
                    . '<hr>'
                    . '<p><strong>Latest update:</strong><br>##notice.last_update##</p>'
                    . '<p><a href="##notice.url##">View on Statusboard</a></p>',
            ]);
        }
    } else {
        $row = $existing->current();
        $templateId = (int) $row['id'];
    }

    if ($templateId <= 0) {
        return;
    }

    $events = [
        'resolved' => 'Statusboard - Notice Resolved',
        'update'   => 'Statusboard - New Notice Update',
    ];

    foreach ($events as $event => $label) {
        $found = $DB->request([
            'FROM'  => Notification::getTable(),
            'WHERE' => [
                'itemtype' => Notice::class,
                'event'    => $event,
            ],
        ]);

        if (count($found) === 0) {
            $notification = new Notification();
            $notifId = (int) $notification->add([
                'name'         => $label,
                'entities_id'  => 0,
                'is_recursive' => 1,
                'is_active'    => 1,
                'itemtype'     => Notice::class,
                'event'        => $event,
            ]);

            if ($notifId > 0) {
                $link = new Notification_NotificationTemplate();
                $link->add([
                    'notifications_id'         => $notifId,
                    'mode'                     => Notification_NotificationTemplate::MODE_MAIL,
                    'notificationtemplates_id' => $templateId,
                ]);

                $target = new NotificationTarget();
                $target->add([
                    'notifications_id' => $notifId,
                    'type'             => Notification::USER_TYPE,
                    'items_id'         => NotificationTargetNotice::SUBSCRIBERS_TARGET,
                ]);
            }
        }
    }
}

/**
 * Plugin uninstall process
 */
function plugin_statusboard_uninstall(): bool
{
    global $DB;

    $tables = [
        'glpi_plugin_statusboard_views',
        'glpi_plugin_statusboard_subscribers',
        'glpi_plugin_statusboard_noticeupdates',
        'glpi_plugin_statusboard_notices_itilcategories',
        'glpi_plugin_statusboard_notices',
    ];

    foreach ($tables as $table) {
        if ($DB->tableExists($table)) {
            $DB->doQuery("DROP TABLE `{$table}`");
        }
    }

    // Remove plugin configs
    Config::uninstallConfig();

    // Remove profile rights
    Profile::uninstallRights();

    // Remove CronTasks
    CronTask::unregister('statusboard');

    // Remove notification definitions
    $DB->delete(Notification::getTable(), ['itemtype' => Notice::class]);
    $DB->delete(NotificationTemplate::getTable(), ['itemtype' => Notice::class]);

    return true;
}
