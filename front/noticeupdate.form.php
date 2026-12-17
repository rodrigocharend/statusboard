<?php

/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

use GlpiPlugin\Statusboard\Notice;
use GlpiPlugin\Statusboard\NoticeUpdate;

Session::checkRight(Notice::$rightname, UPDATE);

$update = new NoticeUpdate();

if (isset($_POST['add'])) {
    $noticeId = (int) ($_POST['plugin_statusboard_notices_id'] ?? 0);
    if ($noticeId > 0) {
        $notice = new Notice();
        $notice->check($noticeId, UPDATE);
        $update->add([
            'plugin_statusboard_notices_id' => $noticeId,
            'update_status'                 => (string) ($_POST['update_status'] ?? NoticeUpdate::UPDATE_GENERAL),
            'content'                       => (string) ($_POST['content'] ?? ''),
            'is_public'                     => !empty($_POST['is_public']) ? 1 : 0,
        ]);
    }
    Html::back();
} elseif (isset($_POST['purge'])) {
    $id = (int) ($_POST['id'] ?? 0);
    if ($id > 0 && $update->getFromDB($id)) {
        $notice = new Notice();
        $notice->check((int) $update->fields['plugin_statusboard_notices_id'], UPDATE);
        $update->delete(['id' => $id], true);
    }
    Html::back();
} else {
    Html::back();
}
