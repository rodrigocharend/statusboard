<?php

/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

use GlpiPlugin\Statusboard\Config;
use GlpiPlugin\Statusboard\Notice;

Session::checkRight(Notice::$rightname, READ);

if (!Session::haveRight(Notice::$rightname, CREATE) && !Session::haveRight(Notice::$rightname, UPDATE)) {
    Html::redirect(Config::getWebPath() . '/board');
}

Html::header(
    Notice::getTypeName(Session::getPluralNumber()),
    $_SERVER['PHP_SELF'],
    'helpdesk',
    Notice::class,
    'manage'
);

Search::show(Notice::class);

Html::footer();
