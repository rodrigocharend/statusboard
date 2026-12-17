<?php

/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

use GlpiPlugin\Statusboard\Notice;
use GlpiPlugin\Statusboard\Notice_ITILCategory;

Session::checkRight(Notice::$rightname, UPDATE);

$link = new Notice_ITILCategory();

if (isset($_POST['add'])) {
    $noticeId = (int) ($_POST['plugin_statusboard_notices_id'] ?? 0);
    $catId    = (int) ($_POST['itilcategories_id'] ?? 0);
    $incSubs  = !empty($_POST['include_subcategories']) ? 1 : 0;

    if ($noticeId > 0 && $catId > 0) {
        $notice = new Notice();
        $notice->check($noticeId, UPDATE);

        $link->add([
            'plugin_statusboard_notices_id' => $noticeId,
            'itilcategories_id'             => $catId,
            'include_subcategories'         => $incSubs,
        ]);
    }
    Html::back();
} elseif (isset($_POST['toggle_subcategories'])) {
    $linkId = (int) ($_POST['id'] ?? 0);
    if ($linkId > 0 && $link->getFromDB($linkId)) {
        $notice = new Notice();
        $notice->check((int) $link->fields['plugin_statusboard_notices_id'], UPDATE);
        $link->update([
            'id'                    => $linkId,
            'include_subcategories' => (int) !(bool) $link->fields['include_subcategories'],
        ]);
    }
    Html::back();
} elseif (isset($_POST['purge'])) {
    $linkId = (int) ($_POST['id'] ?? 0);
    if ($linkId > 0 && $link->getFromDB($linkId)) {
        $notice = new Notice();
        $notice->check((int) $link->fields['plugin_statusboard_notices_id'], UPDATE);
        $link->delete(['id' => $linkId], true);
    }
    Html::back();
} else {
    Html::back();
}
