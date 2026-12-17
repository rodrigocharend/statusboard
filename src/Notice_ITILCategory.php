<?php

/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Statusboard;

use CommonDBRelation;
use CommonGLPI;
use Glpi\Application\View\TemplateRenderer;
use ITILCategory;
use Plugin;
use Session;

final class Notice_ITILCategory extends CommonDBRelation
{
    public static ?string $itemtype_1 = Notice::class;
    public static ?string $items_id_1 = 'plugin_statusboard_notices_id';

    public static ?string $itemtype_2 = ITILCategory::class;
    public static ?string $items_id_2 = 'itilcategories_id';

    public static string $rightname = 'plugin_statusboard_notice';

    public static function getTable($classname = null): string
    {
        return 'glpi_plugin_statusboard_notices_itilcategories';
    }

    public static function getTypeName($nb = 0): string
    {
        return _n('Affected Category', 'Affected Categories', $nb, 'statusboard');
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0): string
    {
        if ($item instanceof Notice && $item->getID() > 0) {
            $count = self::countForNotice($item->getID());
            return self::createTabEntry(
                __('Affected Categories', 'statusboard'),
                $count,
                $item::getType(),
                'ti ti-category'
            );
        }

        if ($item instanceof ITILCategory && $item->getID() > 0 && Session::haveRight(Notice::$rightname, READ)) {
            $count = count(Notice::getActiveNoticesForCategory($item->getID()));
            return self::createTabEntry(
                __('Outage Notices', 'statusboard'),
                $count,
                $item::getType(),
                Notice::getIcon()
            );
        }

        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0): bool
    {
        if ($item instanceof Notice) {
            self::showForNotice($item);
            return true;
        }

        if ($item instanceof ITILCategory) {
            self::showForCategory($item);
            return true;
        }

        return false;
    }

    public static function countForNotice(int $noticeId): int
    {
        return countElementsInTable(self::getTable(), [
            'plugin_statusboard_notices_id' => $noticeId,
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function getCategoriesForNotice(int $noticeId): array
    {
        global $DB;

        $table    = self::getTable();
        $catTable = ITILCategory::getTable();

        $iterator = $DB->request([
            'SELECT' => [
                "{$table}.id AS link_id",
                "{$table}.itilcategories_id",
                "{$table}.include_subcategories",
                "{$catTable}.name",
                "{$catTable}.completename",
            ],
            'FROM' => $table,
            'INNER JOIN' => [
                $catTable => [
                    'ON' => [
                        $table    => 'itilcategories_id',
                        $catTable => 'id',
                    ],
                ],
            ],
            'WHERE' => [
                "{$table}.plugin_statusboard_notices_id" => $noticeId,
            ],
            'ORDER' => ["{$catTable}.completename ASC"],
        ]);

        $rows = [];
        foreach ($iterator as $row) {
            $rows[] = [
                'link_id'               => (int) $row['link_id'],
                'itilcategories_id'     => (int) $row['itilcategories_id'],
                'include_subcategories' => (bool) $row['include_subcategories'],
                'name'                  => (string) $row['name'],
                'completename'          => (string) $row['completename'],
            ];
        }

        return $rows;
    }

    public static function showForNotice(Notice $notice): void
    {
        $noticeId   = (int) $notice->getID();
        $categories = self::getCategoriesForNotice($noticeId);
        $usedIds    = array_column($categories, 'itilcategories_id');

        TemplateRenderer::getInstance()->display('@statusboard/notice_categories.html.twig', [
            'notice'      => $notice,
            'categories'  => $categories,
            'used_ids'    => $usedIds,
            'can_edit'    => $notice->can($noticeId, UPDATE),
            'form_action' => Config::getWebPath() . '/front/notice_itilcategory.form.php',
        ]);
    }

    public static function showForCategory(ITILCategory $category): void
    {
        $notices = Notice::getActiveNoticesForCategory((int) $category->getID());

        TemplateRenderer::getInstance()->display('@statusboard/category_notices.html.twig', [
            'category'   => $category,
            'notices'    => $notices,
            'can_create' => Session::haveRight(Notice::$rightname, CREATE),
            'add_url'    => Config::getWebPath() . '/front/notice.form.php',
            'board_url'  => Config::getWebPath() . '/board',
        ]);
    }
}
