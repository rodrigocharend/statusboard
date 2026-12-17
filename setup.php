<?php

/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12
 * -------------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of Statusboard.
 *
 * Statusboard is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

use Glpi\Plugin\Hooks;
use GlpiPlugin\Statusboard\Config;
use GlpiPlugin\Statusboard\Cron;
use GlpiPlugin\Statusboard\HookHandler;
use GlpiPlugin\Statusboard\Notice;
use GlpiPlugin\Statusboard\Notice_ITILCategory;
use GlpiPlugin\Statusboard\NoticeSubscriber;
use GlpiPlugin\Statusboard\NoticeUpdate;
use GlpiPlugin\Statusboard\Profile;

define('PLUGIN_STATUSBOARD_VERSION', '1.0.0');
define('PLUGIN_STATUSBOARD_MIN_GLPI', '12.0.0');
define('PLUGIN_STATUSBOARD_MAX_GLPI', '12.9.99');

/**
 * Init the hooks of the plugins - Needed
 */
function plugin_init_statusboard(): void
{
    global $PLUGIN_HOOKS;

    $pluginKey = 'statusboard';

    // Register plugin classes
    Plugin::registerClass(Profile::class, ['addtabon' => [\Profile::class]]);
    Plugin::registerClass(Notice::class, [
        'notificationtemplates_types' => true,
    ]);
    Plugin::registerClass(Notice_ITILCategory::class, [
        'addtabon' => [Notice::class, ITILCategory::class],
    ]);
    Plugin::registerClass(NoticeUpdate::class, [
        'addtabon' => [Notice::class],
    ]);
    Plugin::registerClass(NoticeSubscriber::class, [
        'addtabon' => [Notice::class],
    ]);
    Plugin::registerClass(Cron::class);

    if (!Plugin::isPluginActive($pluginKey)) {
        return;
    }

    // Configuration page link in Setup > Plugins
    if (Session::haveRight(Config::$rightname, UPDATE)) {
        $PLUGIN_HOOKS[Hooks::CONFIG_PAGE][$pluginKey] = 'front/config.form.php';
    }

    // Menu entry under Helpdesk / Assistance (central)
    if (Session::haveRight(Notice::$rightname, READ)) {
        $PLUGIN_HOOKS[Hooks::MENU_TOADD][$pluginKey] = [
            'helpdesk' => Notice::class,
        ];
    }

    // Top-level Self-Service navbar entry (checked at render time inside HookHandler::redefineMenus)
    $PLUGIN_HOOKS[Hooks::REDEFINE_MENUS][$pluginKey] = [
        HookHandler::class,
        'redefineMenus',
    ];

    // Frontend assets (resolved relative to plugins/statusboard/public/)
    $PLUGIN_HOOKS[Hooks::ADD_CSS][$pluginKey] = [
        'css/statusboard.css',
    ];

    $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT][$pluginKey] = [
        'js/statusboard.js',
    ];

    // Central / Home dashboard widget
    $PLUGIN_HOOKS[Hooks::DISPLAY_CENTRAL][$pluginKey] = [
        HookHandler::class,
        'displayCentral',
    ];

    // Ticket lifecycle hooks: server-side block/confirmation check & parent auto-link
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_ADD][$pluginKey] = [
        Ticket::class => [HookHandler::class, 'preItemAddTicket'],
    ];

    $PLUGIN_HOOKS[Hooks::ITEM_ADD][$pluginKey] = [
        Ticket::class => [HookHandler::class, 'itemAddTicket'],
    ];
}

/**
 * Get the name and the version of the plugin - Needed
 *
 * @return array<string, mixed>
 */
function plugin_version_statusboard(): array
{
    return [
        'name'         => __('Statusboard (Outages & Maintenance)', 'statusboard'),
        'version'      => PLUGIN_STATUSBOARD_VERSION,
        'author'       => 'Rodrigo Charão Arend',
        'license'      => 'GPLv3+',
        'homepage'     => 'https://github.com/rodrigocharend/statusboard',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_STATUSBOARD_MIN_GLPI,
                'max' => PLUGIN_STATUSBOARD_MAX_GLPI,
            ],
            'php' => [
                'min' => '8.3',
            ],
        ],
    ];
}

/**
 * Check prerequisites before install
 */
function plugin_statusboard_check_prerequisites(): bool
{
    if (version_compare(PHP_VERSION, '8.3.0', '<')) {
        echo 'This plugin requires PHP >= 8.3.0';
        return false;
    }

    return true;
}

/**
 * Check configuration process for plugin
 */
function plugin_statusboard_check_config(bool $verbose = false): bool
{
    return true;
}
