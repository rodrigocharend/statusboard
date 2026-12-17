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
use Html;
use Plugin;
use QueuedNotification;
use Session;
use User;
use UserEmail;

final class NoticeSubscriber extends CommonDBChild
{
    public static string $itemtype  = Notice::class;
    public static string $items_id  = 'plugin_statusboard_notices_id';
    public static string $rightname = 'plugin_statusboard_notice';

    public static function getTable($classname = null): string
    {
        return 'glpi_plugin_statusboard_subscribers';
    }

    public static function getTypeName($nb = 0): string
    {
        return _n('Subscriber', 'Subscribers', $nb, 'statusboard');
    }

    public static function countForNotice(int $noticeId): int
    {
        return countElementsInTable(self::getTable(), [
            'plugin_statusboard_notices_id' => $noticeId,
        ]);
    }

    public static function isSubscribed(int $noticeId, int $userId, string $email = ''): bool
    {
        global $DB;

        $where = ['plugin_statusboard_notices_id' => $noticeId];
        if ($userId > 0) {
            $where['users_id'] = $userId;
        } elseif ($email !== '') {
            $where['email'] = strtolower(trim($email));
        } else {
            return false;
        }

        $it = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => $where,
            'LIMIT' => 1,
        ]);

        return count($it) > 0;
    }

    public static function subscribe(int $noticeId, int $userId = 0, string $email = ''): bool
    {
        $notice = new Notice();
        if (!$notice->getFromDB($noticeId) || !(bool) $notice->fields['allow_subscriptions']) {
            return false;
        }

        $resolvedEmail = strtolower(trim($email));
        if ($userId > 0 && $resolvedEmail === '') {
            $resolvedEmail = strtolower(trim((string) UserEmail::getDefaultForUser($userId)));
        }

        if ($userId <= 0 && !filter_var($resolvedEmail, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        if (self::isSubscribed($noticeId, $userId, $resolvedEmail)) {
            return true;
        }

        $sub = new self();
        return (bool) $sub->add([
            'plugin_statusboard_notices_id' => $noticeId,
            'users_id'                      => $userId,
            'email'                         => $resolvedEmail,
            'date_creation'                 => Session::getCurrentTime(),
        ]);
    }

    public static function unsubscribe(int $noticeId, int $userId = 0, string $email = ''): bool
    {
        global $DB;

        $where = ['plugin_statusboard_notices_id' => $noticeId];
        if ($userId > 0) {
            $where['users_id'] = $userId;
        } elseif ($email !== '') {
            $where['email'] = strtolower(trim($email));
        } else {
            return false;
        }

        return (bool) $DB->delete(self::getTable(), $where);
    }

    /**
     * Queue resolution notifications for all not-yet-notified subscribers
     */
    public static function notifyResolved(Notice $notice): int
    {
        global $DB, $CFG_GLPI;

        $noticeId = (int) $notice->getID();
        if ($noticeId <= 0) {
            return 0;
        }

        $iterator = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => [
                'plugin_statusboard_notices_id' => $noticeId,
                'notified_at'                   => null,
            ],
        ]);

        $sentCount = 0;
        $now       = Session::getCurrentTime();
        $boardUrl  = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/')
            . Config::getWebPath(false)
            . '/board#notice-' . $noticeId;

        $subject = sprintf(
            __('[Resolved] %s', 'statusboard'),
            (string) $notice->fields['name']
        );

        $latestUpdates = NoticeUpdate::getUpdatesForNotice($noticeId, true);
        $latestText    = $latestUpdates[0]['content_text'] ?? '';

        $bodyText = sprintf(
            __("The notice \"%s\" has been marked as resolved.\n\n%s\n\nView on Statusboard: %s", 'statusboard'),
            (string) $notice->fields['name'],
            $latestText !== '' ? __('Latest update: ', 'statusboard') . $latestText : '',
            $boardUrl
        );

        $bodyHtml = '<p>' . sprintf(
            __('The notice <strong>%s</strong> has been marked as <strong>resolved</strong>.', 'statusboard'),
            htmlspecialchars((string) $notice->fields['name'], ENT_QUOTES, 'UTF-8')
        ) . '</p>';

        if ($latestText !== '') {
            $bodyHtml .= '<p><strong>' . __('Latest update:', 'statusboard') . '</strong><br>'
                . nl2br(htmlspecialchars($latestText, ENT_QUOTES, 'UTF-8')) . '</p>';
        }
        $bodyHtml .= '<p><a href="' . htmlspecialchars($boardUrl, ENT_QUOTES, 'UTF-8') . '">'
            . __('Open Statusboard', 'statusboard') . '</a></p>';

        foreach ($iterator as $sub) {
            $recipientEmail = trim((string) ($sub['email'] ?? ''));
            $recipientName  = '';

            if ((int) $sub['users_id'] > 0) {
                if ($recipientEmail === '') {
                    $recipientEmail = trim((string) UserEmail::getDefaultForUser((int) $sub['users_id']));
                }
                $recipientName = User::getFriendlyNameById((int) $sub['users_id']);
            }

            if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            $queued = new QueuedNotification();
            $added  = $queued->add([
                'itemtype'        => Notice::class,
                'items_id'        => $noticeId,
                'entities_id'     => (int) ($notice->fields['entities_id'] ?? 0),
                'mode'            => 'mailing',
                'sender'          => (string) ($CFG_GLPI['from_email'] ?? $CFG_GLPI['admin_email'] ?? ''),
                'sendername'      => (string) ($CFG_GLPI['from_email_name'] ?? 'GLPI Statusboard'),
                'recipient'       => $recipientEmail,
                'recipientname'   => $recipientName,
                'name'            => $subject,
                'body_text'       => $bodyText,
                'body_html'       => $bodyHtml,
                'send_time'       => $now,
            ]);

            if ($added) {
                $DB->update(
                    self::getTable(),
                    ['notified_at' => $now],
                    ['id' => (int) $sub['id']]
                );
                $sentCount++;
            }
        }

        return $sentCount;
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0): string
    {
        if ($item instanceof Notice && $item->getID() > 0) {
            $count = self::countForNotice($item->getID());
            return self::createTabEntry(
                __('Subscribers', 'statusboard'),
                $count,
                $item::getType(),
                'ti ti-bell'
            );
        }

        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0): bool
    {
        global $DB;

        if (!$item instanceof Notice) {
            return false;
        }

        $noticeId = (int) $item->getID();
        $iterator = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['plugin_statusboard_notices_id' => $noticeId],
            'ORDER' => ['date_creation DESC'],
        ]);

        $subscribers = [];
        foreach ($iterator as $row) {
            $subscribers[] = [
                'id'            => (int) $row['id'],
                'users_id'      => (int) $row['users_id'],
                'user_name'     => (int) $row['users_id'] > 0 ? User::getFriendlyNameById((int) $row['users_id']) : '-',
                'email'         => (string) ($row['email'] ?? ''),
                'date_fmt'      => !empty($row['date_creation']) ? Html::convDateTime((string) $row['date_creation']) : '',
                'notified_fmt'  => !empty($row['notified_at']) ? Html::convDateTime((string) $row['notified_at']) : '',
            ];
        }

        TemplateRenderer::getInstance()->display('@statusboard/notice_subscribers.html.twig', [
            'notice'      => $item,
            'subscribers' => $subscribers,
            'can_edit'    => $item->can($noticeId, UPDATE),
            'form_action' => Config::getWebPath() . '/front/noticesubscriber.form.php',
        ]);

        return true;
    }
}
