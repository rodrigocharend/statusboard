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
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Statusboard\Config;
use GlpiPlugin\Statusboard\HookHandler;
use GlpiPlugin\Statusboard\Notice;
use Html;
use Session;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
final class BoardController extends AbstractController
{
    #[Route('/board', name: 'plugin_statusboard_board', methods: ['GET'])]
    public function index(Request $request): Response
    {
        HookHandler::syncSessionRightIfMissing();

        if (!Session::haveRight(Notice::$rightname, READ)) {
            throw new AccessDeniedHttpException();
        }

        $filters = [
            'notice_type' => $request->query->getString('notice_type', ''),
            'severity'    => $request->query->getString('severity', ''),
            'search'      => trim($request->query->getString('search', '')),
            'category_id' => $request->query->getInt('category_id', 0),
        ];

        $boardData  = Notice::getBoardData(false, $filters);
        $config     = Config::getConfig();
        $pluginPath = Config::getWebPath();

        $publicUrl = $pluginPath . '/public/status';
        if (!empty($config['public_board_token'])) {
            $tokenParam = rawurlencode((string) $config['public_board_token']);
            $publicUrl .= '?token=' . $tokenParam;
        }

        $isHelpdesk = Session::getCurrentInterface() === 'helpdesk';

        ob_start();
        if ($isHelpdesk) {
            Html::helpHeader((string) $config['board_title'], 'statusboard');
        } else {
            Html::header(
                (string) $config['board_title'],
                $pluginPath . '/board',
                'helpdesk',
                Notice::class,
                'board'
            );
        }

        TemplateRenderer::getInstance()->display('@statusboard/board.html.twig', [
            'board_title'       => (string) $config['board_title'],
            'board'             => $boardData,
            'filters'           => $filters,
            'type_labels'       => Notice::getTypeLabels(),
            'severity_labels'   => Notice::getSeverityLabels(),
            'can_create'        => Session::haveRight(Notice::$rightname, CREATE),
            'can_manage'        => Session::haveRight(Notice::$rightname, UPDATE),
            'can_config'        => Session::haveRight(Config::$rightname, UPDATE),
            'public_enabled'    => (bool) $config['public_board_enabled'],
            'board_url'         => $pluginPath . '/board',
            'reports_url'       => $pluginPath . '/reports',
            'add_url'           => $pluginPath . '/front/notice.form.php',
            'list_url'          => $pluginPath . '/front/notice.php',
            'config_url'        => $pluginPath . '/front/config.form.php',
            'public_url'        => $publicUrl,
            'resolved_days'     => (int) $config['show_resolved_days'],
        ]);

        if ($isHelpdesk) {
            Html::helpFooter();
        } else {
            Html::footer();
        }

        $content = (string) ob_get_clean();
        return new Response($content);
    }
}
