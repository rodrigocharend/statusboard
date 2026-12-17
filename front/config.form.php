<?php

/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

use GlpiPlugin\Statusboard\Config;

Session::checkRight(Config::$rightname, READ);

$config = new Config();

if (isset($_POST['update'])) {
    Session::checkRight(Config::$rightname, UPDATE);
    if (Config::saveConfig($_POST)) {
        Session::addMessageAfterRedirect(
            __('Settings saved successfully.', 'statusboard'),
            false,
            INFO
        );
    }
    Html::back();
}

Html::header(
    Config::getTypeName(1),
    $_SERVER['PHP_SELF'],
    'config',
    'plugins'
);

$config->showConfigForm();

Html::footer();
