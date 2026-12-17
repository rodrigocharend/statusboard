<?php

/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Statusboard;

use CommonGLPI;
use Config as CoreConfig;
use Glpi\Application\View\TemplateRenderer;
use Session;

final class Config extends CommonGLPI
{
    public static string $rightname = 'plugin_statusboard_config';

    public const CONTEXT = 'plugin:statusboard';

    public static function getTypeName($nb = 0): string
    {
        return __('Statusboard Settings', 'statusboard');
    }

    public static function getWebPath(bool $full = true): string
    {
        $prefix = $full ? rtrim((string) ($GLOBALS['CFG_GLPI']['root_doc'] ?? ''), '/') : '';
        return $prefix . '/plugins/statusboard';
    }

    /**
     * @return array<string, mixed>
     */
    public static function getDefaults(): array
    {
        return [
            'board_title'             => 'Status Board & Maintenance',
            'public_board_enabled'    => 0,
            'public_board_token'      => '',
            'enable_central_widget'   => 1,
            'enable_form_integration' => 1,
            'show_resolved_days'      => 7,
        ];
    }

    public static function installDefaults(): void
    {
        $current = CoreConfig::getConfigurationValues(self::CONTEXT);
        $toSet   = [];

        foreach (self::getDefaults() as $key => $value) {
            if (!array_key_exists($key, $current)) {
                $toSet[$key] = $value;
            }
        }

        if ($toSet !== []) {
            CoreConfig::setConfigurationValues(self::CONTEXT, $toSet);
        }
    }

    public static function uninstallConfig(): void
    {
        CoreConfig::deleteConfigurationValues(self::CONTEXT, array_keys(self::getDefaults()));
    }

    /**
     * @return array<string, mixed>
     */
    public static function getConfig(): array
    {
        $stored = CoreConfig::getConfigurationValues(self::CONTEXT);
        return array_merge(self::getDefaults(), $stored);
    }

    public static function getValue(string $key, mixed $default = null): mixed
    {
        $config = self::getConfig();
        return $config[$key] ?? $default;
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function saveConfig(array $input): bool
    {
        if (!Session::haveRight(self::$rightname, UPDATE)) {
            return false;
        }

        $defaults = self::getDefaults();
        $values   = [
            'board_title'             => trim((string) ($input['board_title'] ?? $defaults['board_title'])),
            'public_board_enabled'    => !empty($input['public_board_enabled']) ? 1 : 0,
            'public_board_token'      => trim((string) ($input['public_board_token'] ?? '')),
            'enable_central_widget'   => !empty($input['enable_central_widget']) ? 1 : 0,
            'enable_form_integration' => !empty($input['enable_form_integration']) ? 1 : 0,
            'show_resolved_days'      => max(1, min(90, (int) ($input['show_resolved_days'] ?? 7))),
        ];

        CoreConfig::setConfigurationValues(self::CONTEXT, $values);
        return true;
    }

    public function showConfigForm(): void
    {
        if (!Session::haveRight(self::$rightname, READ)) {
            return;
        }

        $config     = self::getConfig();
        $pluginPath = self::getWebPath();
        $publicUrl  = $pluginPath . '/public/status';

        if (!empty($config['public_board_token'])) {
            $tokenParam = rawurlencode((string) $config['public_board_token']);
            $publicUrl .= '?token=' . $tokenParam;
        }

        TemplateRenderer::getInstance()->display('@statusboard/config.html.twig', [
            'config'      => $config,
            'can_edit'    => Session::haveRight(self::$rightname, UPDATE),
            'board_url'   => $pluginPath . '/board',
            'reports_url' => $pluginPath . '/reports',
            'public_url'  => $publicUrl,
            'form_action' => $pluginPath . '/front/config.form.php',
        ]);
    }
}
