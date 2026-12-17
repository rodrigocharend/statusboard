<?php

/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Statusboard;

use Html;
use NotificationTarget;
use Plugin;

final class NotificationTargetNotice extends NotificationTarget
{
    public const SUBSCRIBERS_TARGET = 101;

    public function getEvents(): array
    {
        return [
            'resolved' => __('Notice resolved', 'statusboard'),
            'update'   => __('New update on notice timeline', 'statusboard'),
        ];
    }

    public function addAdditionalTargets($event = ''): void
    {
        $this->addTarget(
            self::SUBSCRIBERS_TARGET,
            __('Notice subscribers ("Notify me when resolved")', 'statusboard')
        );
    }

    public function addSpecificTargets($data, $options): void
    {
        global $DB;

        if ((int) ($data['items_id'] ?? 0) !== self::SUBSCRIBERS_TARGET) {
            return;
        }

        $noticeId = (int) ($this->obj->fields['id'] ?? 0);
        if ($noticeId <= 0) {
            return;
        }

        $iterator = $DB->request([
            'FROM'  => NoticeSubscriber::getTable(),
            'WHERE' => [
                'plugin_statusboard_notices_id' => $noticeId,
                'notified_at'                   => null,
            ],
        ]);

        foreach ($iterator as $sub) {
            if (!empty($sub['email'])) {
                $this->addToRecipientsList([
                    'email'    => (string) $sub['email'],
                    'language' => 'pt_BR',
                ]);
            }
        }
    }

    public function addDataForTemplate($event, $options = []): void
    {
        global $CFG_GLPI;

        $obj      = $this->obj;
        $noticeId = (int) ($obj->fields['id'] ?? 0);
        $updates  = NoticeUpdate::getUpdatesForNotice($noticeId, true);
        $latest   = $updates[0]['content_text'] ?? '';

        $typeLabels = Notice::getTypeLabels();
        $sevLabels  = Notice::getSeverityLabels();
        $statLabels = Notice::getStatusLabels();

        $type     = (string) ($obj->fields['notice_type'] ?? '');
        $severity = (string) ($obj->fields['severity'] ?? '');
        $status   = (string) ($obj->fields['status'] ?? '');

        $this->data['##notice.id##']          = (string) $noticeId;
        $this->data['##notice.name##']        = (string) ($obj->fields['name'] ?? '');
        $this->data['##notice.content##']     = (string) ($obj->fields['content'] ?? '');
        $this->data['##notice.type##']        = $typeLabels[$type] ?? $type;
        $this->data['##notice.severity##']    = $sevLabels[$severity] ?? $severity;
        $this->data['##notice.status##']      = $statLabels[$status] ?? $status;
        $this->data['##notice.date_start##']  = !empty($obj->fields['date_start']) ? Html::convDateTime((string) $obj->fields['date_start']) : '-';
        $this->data['##notice.date_end##']    = !empty($obj->fields['date_end']) ? Html::convDateTime((string) $obj->fields['date_end']) : '-';
        $this->data['##notice.last_update##'] = $latest !== '' ? $latest : '-';
        $this->data['##notice.url##']         = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/')
            . Config::getWebPath(false)
            . '/board#notice-' . $noticeId;
    }

    public function getTags(): void
    {
        $tags = [
            'notice.id'          => __('Notice ID', 'statusboard'),
            'notice.name'        => __('Notice Title', 'statusboard'),
            'notice.content'     => __('Description', 'statusboard'),
            'notice.type'        => __('Type', 'statusboard'),
            'notice.severity'    => __('Severity', 'statusboard'),
            'notice.status'      => __('Status', 'statusboard'),
            'notice.date_start'  => __('Start date', 'statusboard'),
            'notice.date_end'    => __('Estimated recovery (ETA)', 'statusboard'),
            'notice.last_update' => __('Latest update', 'statusboard'),
            'notice.url'         => __('Statusboard URL', 'statusboard'),
        ];

        foreach ($tags as $tag => $label) {
            $this->addTagToList([
                'tag'   => $tag,
                'label' => $label,
                'value' => true,
            ]);
        }
    }
}
