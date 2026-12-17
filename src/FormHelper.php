<?php

/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Statusboard;

use ITILCategory;

/**
 * Helper to inspect native GLPI 11/12 Form questions targeting ITILCategory
 */
final class FormHelper
{
    /**
     * Return question IDs belonging to a GLPI native Form that use ITILCategory dropdowns.
     * Gracefully returns empty array if form tables are not available.
     *
     * @return array<int, array{id: int, name: string, uuid: string}>
     */
    public static function getCategoryQuestionsForForm(int $formId): array
    {
        global $DB;

        if ($formId <= 0 || !(bool) Config::getValue('enable_form_integration', 1)) {
            return [];
        }

        $questionsTable = 'glpi_forms_questions';
        $sectionsTable  = 'glpi_forms_sections';

        if (!$DB->tableExists($questionsTable) || !$DB->tableExists($sectionsTable)) {
            return [];
        }

        $iterator = $DB->request([
            'SELECT' => [
                "{$questionsTable}.id",
                "{$questionsTable}.name",
                "{$questionsTable}.uuid",
                "{$questionsTable}.type",
                "{$questionsTable}.extra_data",
            ],
            'FROM' => $questionsTable,
            'INNER JOIN' => [
                $sectionsTable => [
                    'ON' => [
                        $questionsTable => 'forms_sections_id',
                        $sectionsTable  => 'id',
                    ],
                ],
            ],
            'WHERE' => [
                "{$sectionsTable}.forms_forms_id" => $formId,
            ],
        ]);

        $matches = [];
        foreach ($iterator as $row) {
            $type      = (string) ($row['type'] ?? '');
            $extraRaw  = (string) ($row['extra_data'] ?? '');
            $extraData = json_decode($extraRaw, true);

            $isCategoryType = stripos($type, 'ItemDropdown') !== false
                || stripos($type, 'Item') !== false
                || stripos($type, 'ITILCategory') !== false;

            $targetsCategory = false;
            if (is_array($extraData)) {
                $itemtype = (string) ($extraData['itemtype'] ?? '');
                if ($itemtype === ITILCategory::class) {
                    $targetsCategory = true;
                }
            } elseif (stripos($extraRaw, ITILCategory::class) !== false) {
                $targetsCategory = true;
            }

            if ($isCategoryType && $targetsCategory) {
                $matches[] = [
                    'id'   => (int) $row['id'],
                    'name' => (string) ($row['name'] ?? ''),
                    'uuid' => (string) ($row['uuid'] ?? ''),
                ];
            }
        }

        return $matches;
    }
}
