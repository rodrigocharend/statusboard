<?php

/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Statusboard\Controller;

use Glpi\Controller\AbstractController;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Statusboard\Config;
use GlpiPlugin\Statusboard\FormHelper;
use GlpiPlugin\Statusboard\HookHandler;
use GlpiPlugin\Statusboard\Notice;
use GlpiPlugin\Statusboard\NoticeSubscriber;
use GlpiPlugin\Statusboard\NoticeView;
use Session;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
final class ApiController extends AbstractController
{
    #[Route('/api/category-alerts/{categoryId}', name: 'plugin_statusboard_api_category_alerts', requirements: ['categoryId' => '\d+'], methods: ['GET'])]
    public function categoryAlerts(int $categoryId, Request $request): JsonResponse
    {
        HookHandler::syncSessionRightIfMissing();

        if (!Session::haveRight(Notice::$rightname, READ)) {
            return new JsonResponse(['notices' => [], 'can_bypass_block' => false], Response::HTTP_FORBIDDEN);
        }

        $entityId   = $request->query->has('entities_id') ? $request->query->getInt('entities_id') : null;
        $locationId = $request->query->has('locations_id') ? $request->query->getInt('locations_id') : null;
        $trackView  = $request->query->getBoolean('track', true);

        $notices = Notice::getActiveNoticesForCategory(
            $categoryId,
            $entityId !== null && $entityId >= 0 ? $entityId : null,
            $locationId !== null && $locationId > 0 ? $locationId : null
        );

        // Track views once per session/category/notice to avoid inflating counts on repeated renders
        if ($trackView && $notices !== []) {
            if (!isset($_SESSION['plugin_statusboard_viewed'])) {
                $_SESSION['plugin_statusboard_viewed'] = [];
            }

            foreach ($notices as $notice) {
                $key = $notice['id'] . ':' . $categoryId;
                if (empty($_SESSION['plugin_statusboard_viewed'][$key])) {
                    Notice::incrementViews((int) $notice['id']);
                    NoticeView::recordView((int) $notice['id'], (int) Session::getLoginUserID(), $categoryId);
                    $_SESSION['plugin_statusboard_viewed'][$key] = time();
                }
            }
        }

        $effectiveBehavior = Notice::BEHAVIOR_INFORMATIVE;
        foreach ($notices as $notice) {
            if (!empty($notice['is_pre_notice'])) {
                continue;
            }
            if ($notice['ticket_behavior'] === Notice::BEHAVIOR_BLOCK) {
                $effectiveBehavior = Notice::BEHAVIOR_BLOCK;
                break;
            }
            if ($notice['ticket_behavior'] === Notice::BEHAVIOR_CONFIRM) {
                $effectiveBehavior = Notice::BEHAVIOR_CONFIRM;
            }
        }

        return new JsonResponse([
            'category_id'        => $categoryId,
            'notices'            => $notices,
            'effective_behavior' => $effectiveBehavior,
            'can_bypass_block'   => Notice::canBypassBlock(),
            'board_url'          => Config::getWebPath() . '/board',
            'i18n'               => self::getJsTranslations(),
        ]);
    }

    /**
     * Localized strings consumed by statusboard.js
     *
     * @return array<string, string>
     */
    private static function getJsTranslations(): array
    {
        return [
            'statusboard'          => __('Statusboard', 'statusboard'),
            'view_full_board'      => __('View full board', 'statusboard'),
            'view_alert'           => __('View alert', 'statusboard'),
            'active_notice'        => __('Active notice:', 'statusboard'),
            'active_notices'       => __('active notices:', 'statusboard'),
            'creation_blocked'     => __('Creation blocked:', 'statusboard'),
            'confirm_pending'      => __('Confirmation required:', 'statusboard'),
            'confirmed_label'      => __('Acknowledged:', 'statusboard'),
            'modal_title_single'   => __('Active notice for the selected category', 'statusboard'),
            'modal_title_multi'    => __('Active notices for this category', 'statusboard'),
            'modal_subtitle'       => __('Please review the information below before creating your ticket.', 'statusboard'),
            'pre_notice_badge'     => __('Scheduled maintenance starting soon', 'statusboard'),
            'latest_update'        => __('Latest update', 'statusboard'),
            'severity'             => __('Severity', 'statusboard'),
            'start'                => __('Start', 'statusboard'),
            'eta'                  => __('ETA', 'statusboard'),
            'ref'                  => __('Ref.', 'statusboard'),
            'notify_me'            => __('Notify me when resolved', 'statusboard'),
            'subscribed'           => __('Subscribed', 'statusboard'),
            'block_title'          => __('Ticket creation is blocked for this category', 'statusboard'),
            'block_desc'           => __('Our team is already working on this incident/maintenance. Click "Notify me when resolved" above to be notified automatically once service is restored.', 'statusboard'),
            'block_close'          => __('Understood (close alert)', 'statusboard'),
            'bypass_title'         => __('Technician Mode (Bypass):', 'statusboard'),
            'bypass_desc'          => __('this category is blocked for end users due to an active notice, but your profile is allowed to proceed.', 'statusboard'),
            'bypass_continue'      => __('Proceed (Technician Mode)', 'statusboard'),
            'confirm_checkbox'     => __('I acknowledge the active notice above and still need to open this ticket.', 'statusboard'),
            'confirm_continue'     => __('Acknowledge and continue', 'statusboard'),
            'close'                => __('Close', 'statusboard'),
            'continue_opening'     => __('Understood, continue', 'statusboard'),
            'view_board_btn'       => __('Open Statusboard', 'statusboard'),
            'submit_blocked_tip'   => __('Ticket creation is blocked due to an active notice for this category.', 'statusboard'),
            'submit_confirm_tip'   => __('Open the alert and acknowledge it before submitting the ticket.', 'statusboard'),
        ];
    }

    #[Route('/api/central-widget', name: 'plugin_statusboard_api_central_widget', methods: ['GET'])]
    public function centralWidget(): JsonResponse
    {
        HookHandler::syncSessionRightIfMissing();

        if (!Session::haveRight(Notice::$rightname, READ)) {
            return new JsonResponse(['notices' => []]);
        }

        return new JsonResponse([
            'notices'     => Notice::getCentralNotices(),
            'board_title' => (string) Config::getValue('board_title', __('Statusboard', 'statusboard')),
            'board_url'   => Config::getWebPath() . '/board',
            'i18n'        => self::getJsTranslations(),
        ]);
    }

    #[Route('/api/form-category-questions/{formId}', name: 'plugin_statusboard_api_form_questions', requirements: ['formId' => '\d+'], methods: ['GET'])]
    public function formCategoryQuestions(int $formId): JsonResponse
    {
        HookHandler::syncSessionRightIfMissing();

        if (!Session::haveRight(Notice::$rightname, READ)) {
            return new JsonResponse(['questions' => []]);
        }

        return new JsonResponse([
            'form_id'   => $formId,
            'enabled'   => (bool) Config::getValue('enable_form_integration', 1),
            'questions' => FormHelper::getCategoryQuestionsForForm($formId),
        ]);
    }

    #[Route('/api/subscribe/{noticeId}', name: 'plugin_statusboard_api_subscribe', requirements: ['noticeId' => '\d+'], methods: ['POST'])]
    public function subscribe(int $noticeId): JsonResponse
    {
        HookHandler::syncSessionRightIfMissing();

        $userId = (int) Session::getLoginUserID();
        if ($userId <= 0 || !Session::haveRight(Notice::$rightname, READ)) {
            return new JsonResponse([
                'success' => false,
                'message' => __('Invalid session or insufficient permissions.', 'statusboard'),
            ], Response::HTTP_FORBIDDEN);
        }

        $ok = NoticeSubscriber::subscribe($noticeId, $userId);

        return new JsonResponse([
            'success'           => $ok,
            'subscribed'        => $ok,
            'subscribers_count' => NoticeSubscriber::countForNotice($noticeId),
            'message'           => $ok
                ? __('You will be notified as soon as service is restored.', 'statusboard')
                : __('Could not subscribe to this notice.', 'statusboard'),
        ], $ok ? Response::HTTP_OK : Response::HTTP_BAD_REQUEST);
    }

    #[Route('/api/unsubscribe/{noticeId}', name: 'plugin_statusboard_api_unsubscribe', requirements: ['noticeId' => '\d+'], methods: ['POST'])]
    public function unsubscribe(int $noticeId): JsonResponse
    {
        HookHandler::syncSessionRightIfMissing();

        $userId = (int) Session::getLoginUserID();
        if ($userId <= 0 || !Session::haveRight(Notice::$rightname, READ)) {
            return new JsonResponse([
                'success' => false,
                'message' => __('Invalid session or insufficient permissions.', 'statusboard'),
            ], Response::HTTP_FORBIDDEN);
        }

        $ok = NoticeSubscriber::unsubscribe($noticeId, $userId);

        return new JsonResponse([
            'success'           => $ok,
            'subscribed'        => false,
            'subscribers_count' => NoticeSubscriber::countForNotice($noticeId),
            'message'           => $ok
                ? __('Subscription removed successfully.', 'statusboard')
                : __('Could not remove subscription.', 'statusboard'),
        ]);
    }
}
