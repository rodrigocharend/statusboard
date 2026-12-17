<?php

/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

use GlpiPlugin\Statusboard\Notice;

Session::checkRight(Notice::$rightname, READ);

$notice = new Notice();
$id     = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);

if (isset($_POST['add'])) {
    $notice->check(-1, CREATE, $_POST);
    $newId = $notice->add($_POST);
    if ($newId) {
        Html::redirect($notice->getFormURLWithID($newId));
    } else {
        Html::back();
    }
} elseif (isset($_POST['update'])) {
    $notice->check($id, UPDATE, $_POST);
    $notice->update($_POST);
    Html::back();
} elseif (isset($_POST['delete'])) {
    $notice->check($id, DELETE);
    $notice->delete($_POST);
    $notice->redirectToList();
} elseif (isset($_POST['restore'])) {
    $notice->check($id, DELETE);
    $notice->restore($_POST);
    $notice->redirectToList();
} elseif (isset($_POST['purge'])) {
    $notice->check($id, PURGE);
    $notice->delete($_POST, true);
    $notice->redirectToList();
} else {
    $menus = ['helpdesk', Notice::class, 'manage'];
    Notice::displayFullPageForItem($id, $menus, $_GET);
}
