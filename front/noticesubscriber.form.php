<?php

/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

use GlpiPlugin\Statusboard\Notice;
use GlpiPlugin\Statusboard\NoticeSubscriber;

Session::checkRight(Notice::$rightname, UPDATE);

$sub = new NoticeSubscriber();

if (isset($_POST['add'])) {
    $noticeId = (int) ($_POST['plugin_statusboard_notices_id'] ?? 0);
    $userId   = (int) ($_POST['users_id'] ?? 0);
    $email    = trim((string) ($_POST['email'] ?? ''));

    if ($noticeId > 0) {
        $notice = new Notice();
        $notice->check($noticeId, UPDATE);
        NoticeSubscriber::subscribe($noticeId, $userId, $email);
    }
    Html::back();
} elseif (isset($_POST['purge'])) {
    $id = (int) ($_POST['id'] ?? 0);
    if ($id > 0 && $sub->getFromDB($id)) {
        $notice = new Notice();
        $notice->check((int) $sub->fields['plugin_statusboard_notices_id'], UPDATE);
        $sub->delete(['id' => $id], true);
    }
    Html::back();
} else {
    Html::back();
}
