<?php

/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Statusboard;

use CommonGLPI;
use Glpi\Application\View\TemplateRenderer;
use Profile as CoreProfile;
use ProfileRight;
use Session;

final class Profile extends CommonGLPI
{
    public const RIGHT_BYPASS_BLOCK = 128;

    public static function getAllRights(string $interface = ''): array
    {
        return [
            [
                'itemtype' => Notice::class,
                'label'    => __('Outage & Maintenance Notices', 'statusboard'),
                'field'    => Notice::$rightname,
                'rights'   => [
                    READ                     => __('View', 'statusboard'),
                    CREATE                   => __('Create', 'statusboard'),
                    UPDATE                   => __('Update / Resolve', 'statusboard'),
                    DELETE                   => __('Move to trash', 'statusboard'),
                    PURGE                    => __('Purge', 'statusboard'),
                    self::RIGHT_BYPASS_BLOCK => __('Bypass ticket creation block', 'statusboard'),
                ],
            ],
            [
                'itemtype' => Config::class,
                'label'    => __('Statusboard Settings', 'statusboard'),
                'field'    => Config::$rightname,
                'rights'   => [
                    READ   => __('View', 'statusboard'),
                    UPDATE => __('Edit settings', 'statusboard'),
                ],
            ],
        ];
    }

    public static function installRights(): void
    {
        global $DB;

        $rightNames    = [Notice::$rightname, Config::$rightname];
        $missingRights = [];
        foreach ($rightNames as $rightName) {
            if (countElementsInTable(ProfileRight::getTable(), ['name' => $rightName]) === 0) {
                $missingRights[] = $rightName;
            }
        }
        if ($missingRights !== []) {
            ProfileRight::addProfileRights($missingRights);
        }

        $profiles = $DB->request(['FROM' => CoreProfile::getTable()]);
        foreach ($profiles as $profile) {
            $profileId   = (int) $profile['id'];
            $profileName = strtolower(trim((string) ($profile['name'] ?? '')));

            // Default for all profiles (Observer, Self-Service, Hotliner, Supervisor, etc.): READ only
            $noticeRight = READ;
            $configRight = 0;

            $isSuperAdmin = in_array($profileName, ['super-admin', 'superadmin', 'super admin'], true);
            $isTechnician = in_array($profileName, ['technician', 'tecnico', 'técnico'], true);

            if ($isSuperAdmin) {
                $noticeRight = ALLSTANDARDRIGHT | self::RIGHT_BYPASS_BLOCK;
                $configRight = READ | UPDATE;
            } elseif ($isTechnician) {
                $noticeRight = READ | CREATE | UPDATE | DELETE | self::RIGHT_BYPASS_BLOCK;
                $configRight = 0;
            }

            ProfileRight::updateProfileRights($profileId, [
                Notice::$rightname => $noticeRight,
                Config::$rightname => $configRight,
            ]);
        }

        // Reload active session rights if logged in
        if (isset($_SESSION['glpiactiveprofile']['id'])) {
            $currentProfile = new CoreProfile();
            if ($currentProfile->getFromDB((int) $_SESSION['glpiactiveprofile']['id'])) {
                $_SESSION['glpiactiveprofile'] = $currentProfile->fields;
            }
        }
    }

    public static function uninstallRights(): void
    {
        ProfileRight::deleteProfileRights([
            Notice::$rightname,
            Config::$rightname,
        ]);
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0): string
    {
        if ($item instanceof CoreProfile && $item->getID() > 0) {
            return self::createTabEntry(
                __('Statusboard', 'statusboard'),
                0,
                $item::getType(),
                'ti ti-broadcast'
            );
        }

        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0): bool
    {
        if (!$item instanceof CoreProfile) {
            return false;
        }

        $canEdit = Session::haveRight(CoreProfile::$rightname, UPDATE);
        $profile = new CoreProfile();
        $profile->getFromDB($item->getID());

        $rights = [];
        foreach (self::getAllRights() as $rightDef) {
            $fieldValue = (int) ($profile->fields[$rightDef['field']] ?? 0);
            $rights[]   = [
                'field'  => $rightDef['field'],
                'label'  => $rightDef['label'],
                'rights' => $rightDef['rights'],
                'value'  => $fieldValue,
            ];
        }

        TemplateRenderer::getInstance()->display('@statusboard/profile.html.twig', [
            'profile'  => $profile,
            'can_edit' => $canEdit,
            'rights'   => $rights,
        ]);

        return true;
    }
}
