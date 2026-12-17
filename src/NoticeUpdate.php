<?php

/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Statusboard;

use CommonDBChild;
use CommonGLPI;
use Glpi\Application\View\TemplateRenderer;
use Glpi\RichText\RichText;
use Html;
use NotificationEvent;
use Plugin;
use Session;
use User;

final class NoticeUpdate extends CommonDBChild
{
    public static string $itemtype  = Notice::class;
    public static string $items_id  = 'plugin_statusboard_notices_id';
    public static string $rightname = 'plugin_statusboard_notice';

    public const UPDATE_INVESTIGATING = 'investigating';
    public const UPDATE_IDENTIFIED    = 'identified';
    public const UPDATE_MONITORING    = 'monitoring';
    public const UPDATE_RESOLVED      = 'resolved';
    public const UPDATE_GENERAL       = 'update';

    public static function getTable($classname = null): string
    {
        return 'glpi_plugin_statusboard_noticeupdates';
    }

    public static function getTypeName($nb = 0): string
    {
        return _n('Notice Update', 'Updates Timeline', $nb, 'statusboard');
    }

    /**
     * @return array<string, string>
     */
    public static function getUpdateStatusLabels(): array
    {
        return [
            self::UPDATE_INVESTIGATING => __('Investigating', 'statusboard'),
            self::UPDATE_IDENTIFIED    => __('Cause Identified', 'statusboard'),
            self::UPDATE_MONITORING    => __('Monitoring', 'statusboard'),
            self::UPDATE_GENERAL       => __('Update', 'statusboard'),
            self::UPDATE_RESOLVED      => __('Resolved', 'statusboard'),
        ];
    }

    public function prepareInputForAdd($input): array|false
    {
        if (empty($input['plugin_statusboard_notices_id']) || trim((string) ($input['content'] ?? '')) === '') {
            Session::addMessageAfterRedirect(
                __('Please enter the update message.', 'statusboard'),
                false,
                ERROR
            );
            return false;
        }

        $input['users_id']      = (int) ($input['users_id'] ?? Session::getLoginUserID());
        $input['date_creation'] = $input['date_creation'] ?? Session::getCurrentTime();
        $input['is_public']     = isset($input['is_public']) ? (int) (bool) $input['is_public'] : 1;

        return $input;
    }

    public function post_addItem(): void
    {
        $notice = new Notice();
        $noticeId = (int) $this->fields['plugin_statusboard_notices_id'];
        if (!$notice->getFromDB($noticeId)) {
            return;
        }

        // If the timeline update marks the notice as resolved, synchronize parent status
        if (($this->fields['update_status'] ?? '') === self::UPDATE_RESOLVED && ($notice->fields['status'] ?? '') !== Notice::STATUS_RESOLVED) {
            $notice->update([
                'id'            => $noticeId,
                'status'        => Notice::STATUS_RESOLVED,
                'date_resolved' => Session::getCurrentTime(),
            ]);
            return;
        }

        // Otherwise fire update event
        NotificationEvent::raiseEvent('update', $notice);
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0): string
    {
        if ($item instanceof Notice && $item->getID() > 0) {
            $count = countElementsInTable(self::getTable(), [
                'plugin_statusboard_notices_id' => $item->getID(),
            ]);
            return self::createTabEntry(
                __('Updates Timeline', 'statusboard'),
                $count,
                $item::getType(),
                'ti ti-timeline'
            );
        }

        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0): bool
    {
        if (!$item instanceof Notice) {
            return false;
        }

        $noticeId = (int) $item->getID();
        TemplateRenderer::getInstance()->display('@statusboard/notice_updates.html.twig', [
            'notice'        => $item,
            'updates'       => self::getUpdatesForNotice($noticeId, false),
            'status_labels' => self::getUpdateStatusLabels(),
            'can_edit'      => $item->can($noticeId, UPDATE),
            'form_action'   => Config::getWebPath() . '/front/noticeupdate.form.php',
        ]);

        return true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function getUpdatesForNotice(int $noticeId, bool $publicOnly = false): array
    {
        global $DB;

        $where = ['plugin_statusboard_notices_id' => $noticeId];
        if ($publicOnly) {
            $where['is_public'] = 1;
        }

        $iterator = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => $where,
            'ORDER' => ['date_creation DESC', 'id DESC'],
        ]);

        $labels  = self::getUpdateStatusLabels();
        $results = [];

        foreach ($iterator as $row) {
            $author = '';
            if ((int) ($row['users_id'] ?? 0) > 0) {
                $author = User::getFriendlyNameById((int) $row['users_id']);
            }
            $st = (string) ($row['update_status'] ?? self::UPDATE_GENERAL);

            $results[] = [
                'id'               => (int) $row['id'],
                'update_status'    => $st,
                'status_label'     => $labels[$st] ?? $st,
                'content_html'     => RichText::getSafeHtml((string) ($row['content'] ?? '')),
                'content_text'     => RichText::getTextFromHtml((string) ($row['content'] ?? '')),
                'is_public'        => (bool) ($row['is_public'] ?? true),
                'author'           => $author,
                'date_creation'    => $row['date_creation'] ?? null,
                'date_fmt'         => !empty($row['date_creation']) ? Html::convDateTime((string) $row['date_creation']) : '',
            ];
        }

        return $results;
    }
}
