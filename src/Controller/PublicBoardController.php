<?php

/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Statusboard\Controller;

use Glpi\Application\View\TemplateRenderer;
use Glpi\Controller\AbstractController;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\DisableCsrfChecks;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Statusboard\Config;
use GlpiPlugin\Statusboard\Notice;
use GlpiPlugin\Statusboard\NoticeSubscriber;
use Plugin;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[SecurityStrategy(Firewall::STRATEGY_NO_CHECK)]
final class PublicBoardController extends AbstractController
{
    private function checkPublicAccess(Request $request): ?Response
    {
        $config = Config::getConfig();

        if (!(bool) $config['public_board_enabled']) {
            return new Response(
                '<h1>403 - Public Board Disabled</h1><p>Enable the Public Board in Statusboard plugin settings.</p>',
                Response::HTTP_FORBIDDEN
            );
        }

        $expectedToken = trim((string) ($config['public_board_token'] ?? ''));
        if ($expectedToken !== '') {
            $providedToken = $request->query->getString('token', $request->headers->get('X-Statusboard-Token', ''));
            if (!hash_equals($expectedToken, $providedToken)) {
                return new Response(
                    '<h1>403 - Invalid Token</h1><p>Please provide a valid access token in the URL (?token=...).</p>',
                    Response::HTTP_FORBIDDEN
                );
            }
        }

        return null;
    }

    #[Route('/public/status', name: 'plugin_statusboard_public_status', methods: ['GET'])]
    public function statusPage(Request $request): Response
    {
        $denied = $this->checkPublicAccess($request);
        if ($denied !== null) {
            return $denied;
        }

        $config     = Config::getConfig();
        $token      = $request->query->getString('token', '');
        $pluginPath = Config::getWebPath();
        $dataUrl    = $pluginPath . '/public/status/data' . ($token !== '' ? '?token=' . rawurlencode($token) : '');
        $subUrl     = $pluginPath . '/public/subscribe' . ($token !== '' ? '?token=' . rawurlencode($token) : '');

        $html = TemplateRenderer::getInstance()->render('@statusboard/public_board.html.twig', [
            'board_title'     => (string) $config['board_title'],
            'board'           => Notice::getBoardData(true),
            'refresh_seconds' => 60,
            'resolved_days'   => (int) $config['show_resolved_days'],
            'data_url'        => $dataUrl,
            'subscribe_url'   => $subUrl,
            'css_url'         => $pluginPath . '/css/statusboard.css',
        ]);

        return new Response($html);
    }

    #[Route('/public/status/data', name: 'plugin_statusboard_public_status_data', methods: ['GET'])]
    public function statusData(Request $request): Response
    {
        $denied = $this->checkPublicAccess($request);
        if ($denied !== null) {
            return new JsonResponse(['error' => 'forbidden'], Response::HTTP_FORBIDDEN);
        }

        return new JsonResponse(Notice::getBoardData(true));
    }

    #[DisableCsrfChecks]
    #[Route('/public/subscribe', name: 'plugin_statusboard_public_subscribe', methods: ['POST'])]
    public function publicSubscribe(Request $request): Response
    {
        $denied = $this->checkPublicAccess($request);
        if ($denied !== null) {
            return new JsonResponse(['success' => false, 'message' => 'Acesso negado.'], Response::HTTP_FORBIDDEN);
        }

        $payload  = json_decode((string) $request->getContent(), true);
        if (!is_array($payload)) {
            $payload = $request->request->all();
        }

        $noticeId = (int) ($payload['notice_id'] ?? 0);
        $email    = trim((string) ($payload['email'] ?? ''));

        if ($noticeId <= 0 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return new JsonResponse([
                'success' => false,
                'message' => __('Please enter a valid email address.', 'statusboard'),
            ], Response::HTTP_BAD_REQUEST);
        }

        $notice = new Notice();
        if (!$notice->getFromDB($noticeId) || !(bool) $notice->fields['is_public']) {
            return new JsonResponse([
                'success' => false,
                'message' => __('Public notice not found.', 'statusboard'),
            ], Response::HTTP_NOT_FOUND);
        }

        $ok = NoticeSubscriber::subscribe($noticeId, 0, $email);

        return new JsonResponse([
            'success'           => $ok,
            'subscribers_count' => NoticeSubscriber::countForNotice($noticeId),
            'message'           => $ok
                ? __('Subscription confirmed! You will receive an email once resolved.', 'statusboard')
                : __('Could not complete subscription.', 'statusboard'),
        ], $ok ? Response::HTTP_OK : Response::HTTP_BAD_REQUEST);
    }
}
