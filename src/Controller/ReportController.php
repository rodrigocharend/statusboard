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
use GlpiPlugin\Statusboard\Report;
use Html;
use Session;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
final class ReportController extends AbstractController
{
    private function checkReportRight(): void
    {
        HookHandler::syncSessionRightIfMissing();

        $canReport = Session::haveRight(Notice::$rightname, CREATE)
            || Session::haveRight(Notice::$rightname, UPDATE);

        if (!$canReport) {
            throw new AccessDeniedHttpException();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function extractFilters(Request $request): array
    {
        $preset = $request->query->getString('preset', '');
        $dateFrom = $request->query->getString('date_from', '');
        $dateTo   = $request->query->getString('date_to', '');

        if ($preset !== '') {
            $dateTo = date('Y-m-d');
            $dateFrom = match ($preset) {
                '7d'   => date('Y-m-d', strtotime('-7 days')),
                '30d'  => date('Y-m-d', strtotime('-30 days')),
                '90d'  => date('Y-m-d', strtotime('-90 days')),
                'year' => date('Y-01-01'),
                default => date('Y-m-d', strtotime('-30 days')),
            };
        }

        return [
            'date_from'   => $dateFrom,
            'date_to'     => $dateTo,
            'notice_type' => $request->query->getString('notice_type', ''),
            'severity'    => $request->query->getString('severity', ''),
            'status'      => $request->query->getString('status', ''),
            'category_id' => $request->query->getInt('category_id', 0),
        ];
    }

    #[Route('/reports', name: 'plugin_statusboard_reports', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->checkReportRight();

        $filters    = $this->extractFilters($request);
        $report     = Report::generate($filters);
        $pluginPath = Config::getWebPath();
        $queryStr   = http_build_query([
            'date_from'   => $report['period']['date_from'],
            'date_to'     => $report['period']['date_to'],
            'notice_type' => $filters['notice_type'],
            'severity'    => $filters['severity'],
            'status'      => $filters['status'],
            'category_id' => $filters['category_id'],
        ]);

        ob_start();
        Html::header(
            __('Reports — Statusboard', 'statusboard'),
            $pluginPath . '/reports',
            'helpdesk',
            Notice::class,
            'reports'
        );

        TemplateRenderer::getInstance()->display('@statusboard/reports.html.twig', [
            'report'                => $report,
            'filters'               => array_merge($filters, $report['period']),
            'type_labels'           => Notice::getTypeLabels(),
            'severity_labels'       => Notice::getSeverityLabels(),
            'status_labels'         => Notice::getStatusLabels(),
            'reports_url'           => $pluginPath . '/reports',
            'board_url'             => $pluginPath . '/board',
            'export_notices_url'    => $pluginPath . '/reports/export?scope=notices&' . $queryStr,
            'export_categories_url' => $pluginPath . '/reports/export?scope=categories&' . $queryStr,
        ]);

        Html::footer();

        return new Response((string) ob_get_clean());
    }

    #[Route('/reports/export', name: 'plugin_statusboard_reports_export', methods: ['GET'])]
    public function exportCsv(Request $request): Response
    {
        $this->checkReportRight();

        $filters = $this->extractFilters($request);
        $scope   = $request->query->getString('scope', 'notices');
        $report  = Report::generate($filters);

        $stream = fopen('php://temp', 'r+');
        // UTF-8 BOM so Microsoft Excel (PT-BR) renders accents cleanly
        fwrite($stream, "\xEF\xBB\xBF");

        if ($scope === 'categories') {
            $filename = sprintf(
                'statusboard_category_downtime_%s_to_%s.csv',
                $report['period']['date_from'],
                $report['period']['date_to']
            );
            fputcsv($stream, [
                __('ITIL Category', 'statusboard'),
                __('Notices in Period', 'statusboard'),
                __('Outages', 'statusboard'),
                __('Degradations', 'statusboard'),
                __('Maintenances', 'statusboard'),
                __('Downtime', 'statusboard'),
                __('Maintenance Time', 'statusboard'),
                __('Estimated Uptime (%)', 'statusboard'),
                __('Average MTTR', 'statusboard'),
                __('People Reached', 'statusboard'),
                __('Alert Views', 'statusboard'),
                __('Tickets Opened', 'statusboard'),
                __('Estimated Avoided', 'statusboard'),
                __('Deflection (%)', 'statusboard'),
                __('Subscribers', 'statusboard'),
            ], ';');

            foreach ($report['by_category'] as $cat) {
                fputcsv($stream, [
                    $cat['category_name'],
                    $cat['notices_count'],
                    $cat['outage_count'],
                    $cat['degradation_count'],
                    $cat['maintenance_count'],
                    $cat['downtime_fmt'],
                    $cat['maintenance_fmt'],
                    number_format((float) $cat['uptime_pct'], 2, ',', ''),
                    $cat['mttr_fmt'],
                    $cat['unique_users'],
                    $cat['views_count'],
                    $cat['tickets_opened'],
                    $cat['avoided_estimated'],
                    $cat['deflection_rate'] !== null ? number_format((float) $cat['deflection_rate'], 1, ',', '') : '-',
                    $cat['subscribers_count'],
                ], ';');
            }
        } else {
            $filename = sprintf(
                'statusboard_notices_report_%s_to_%s.csv',
                $report['period']['date_from'],
                $report['period']['date_to']
            );
            fputcsv($stream, [
                __('ID', 'statusboard'),
                __('Title', 'statusboard'),
                __('Type', 'statusboard'),
                __('Severity', 'statusboard'),
                __('Status', 'statusboard'),
                __('Behavior', 'statusboard'),
                __('Affected Categories', 'statusboard'),
                __('Start date', 'statusboard'),
                __('Estimated recovery (ETA)', 'statusboard'),
                __('Resolved at', 'statusboard'),
                __('Duration', 'statusboard'),
                __('Unique Viewers', 'statusboard'),
                __('Total Views', 'statusboard'),
                __('Tickets Opened', 'statusboard'),
                __('Estimated Avoided', 'statusboard'),
                __('Deflection (%)', 'statusboard'),
                __('Subscribers', 'statusboard'),
            ], ';');

            foreach ($report['notices'] as $n) {
                fputcsv($stream, [
                    $n['id'],
                    $n['name'],
                    $n['notice_type_label'],
                    $n['severity_label'],
                    $n['status_label'],
                    $n['behavior_label'],
                    $n['categories_text'],
                    $n['date_start_fmt'],
                    $n['date_end_fmt'],
                    $n['date_resolved_fmt'],
                    $n['duration_fmt'],
                    $n['unique_users'],
                    $n['views_count'],
                    $n['tickets_opened'],
                    $n['avoided_estimated'],
                    $n['deflection_rate'] !== null ? number_format((float) $n['deflection_rate'], 1, ',', '') : '-',
                    $n['subscribers_count'],
                ], ';');
            }
        }

        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return new Response($csv, Response::HTTP_OK, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control'       => 'no-store, no-cache',
        ]);
    }
}
