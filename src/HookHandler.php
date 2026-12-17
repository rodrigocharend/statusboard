<?php

/**
 * -------------------------------------------------------------------------
 * Statusboard plugin for GLPI 12
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Statusboard;

use Glpi\Application\View\TemplateRenderer;
use ProfileRight;
use Session;
use Ticket;
use Ticket_Ticket;

final class HookHandler
{
    /**
     * Ensure existing user sessions pick up newly installed plugin rights without forcing logout
     */
    public static function syncSessionRightIfMissing(): void
    {
        if (
            isset($_SESSION['glpiactiveprofile']['id'])
            && !array_key_exists(Notice::$rightname, $_SESSION['glpiactiveprofile'])
        ) {
            $rights = ProfileRight::getProfileRights(
                (int) $_SESSION['glpiactiveprofile']['id'],
                [Notice::$rightname, Config::$rightname]
            );
            foreach ($rights as $name => $val) {
                $_SESSION['glpiactiveprofile'][$name] = (int) $val;
            }
        }
    }

    /**
     * Add top-level "Quadro de Avisos" link natively to the Self-Service navbar
     *
     * @param array<string, mixed> $menu
     * @return array<string, mixed>
     */
    public static function redefineMenus(array $menu): array
    {
        self::syncSessionRightIfMissing();

        if (
            Session::getCurrentInterface() === 'helpdesk'
            && Session::haveRight(Notice::$rightname, READ)
            && !isset($menu['statusboard'])
        ) {
            $menu['statusboard'] = [
                'default' => Config::getWebPath(false) . '/board',
                'title'   => __('Statusboard', 'statusboard'),
                'icon'    => Notice::getIcon(),
            ];
        }

        return $menu;
    }

    /**
     * Render Central / Self-Service home widget via Hooks::DISPLAY_CENTRAL
     */
    public static function displayCentral(): void
    {
        if (!Session::haveRight(Notice::$rightname, READ)) {
            return;
        }

        if (!(bool) Config::getValue('enable_central_widget', 1)) {
            return;
        }

        $notices = Notice::getCentralNotices();
        if ($notices === []) {
            return;
        }

        TemplateRenderer::getInstance()->display('@statusboard/central_widget.html.twig', [
            'notices'     => $notices,
            'board_url'   => Config::getWebPath() . '/board',
            'board_title' => (string) Config::getValue('board_title', __('Statusboard', 'statusboard')),
            'is_helpdesk' => Session::getCurrentInterface() === 'helpdesk',
        ]);
    }

    /**
     * Server-side enforcement before a Ticket is added:
     * - Blocks creation if an active notice for the selected category has ticket_behavior = 'block'
     *   and user lacks BYPASS_BLOCK right.
     * - Requires confirmation checkbox if ticket_behavior = 'confirm'.
     */
    public static function preItemAddTicket(Ticket $ticket): void
    {
        // Do not interfere with CLI / mailgate / cron automated ticket creation
        if (isCommandLine() || empty($_SESSION['glpiID'])) {
            return;
        }

        $categoryId = (int) ($ticket->input['itilcategories_id'] ?? 0);
        if ($categoryId <= 0) {
            return;
        }

        $entityId   = isset($ticket->input['entities_id']) ? (int) $ticket->input['entities_id'] : null;
        $locationId = isset($ticket->input['locations_id']) ? (int) $ticket->input['locations_id'] : null;
        $notices    = Notice::getActiveNoticesForCategory($categoryId, $entityId, $locationId);

        if ($notices === []) {
            return;
        }

        $canBypass = Notice::canBypassBlock();

        foreach ($notices as $notice) {
            // Pre-notices for future scheduled maintenance never block ticket creation
            if (!empty($notice['is_pre_notice'])) {
                continue;
            }

            if ($notice['ticket_behavior'] === Notice::BEHAVIOR_BLOCK && !$canBypass) {
                Session::addMessageAfterRedirect(
                    sprintf(
                        __('Ticket creation is temporarily blocked due to an active notice: "%s". Check the Statusboard for updates.', 'statusboard'),
                        $notice['name']
                    ),
                    false,
                    ERROR
                );
                $ticket->input = false;
                return;
            }

            if ($notice['ticket_behavior'] === Notice::BEHAVIOR_CONFIRM && !$canBypass) {
                $confirmed = !empty($ticket->input['plugin_statusboard_confirmed'])
                    || !empty($_POST['plugin_statusboard_confirmed']);
                if (!$confirmed) {
                    Session::addMessageAfterRedirect(
                        sprintf(
                            __('Please acknowledge the active notice "%s" before creating this ticket.', 'statusboard'),
                            $notice['name']
                        ),
                        false,
                        WARNING
                    );
                    $ticket->input = false;
                    return;
                }
            }
        }
    }

    /**
     * Post-ticket creation hook:
     * - Increments tickets_opened_count on matching active notices (for deflection metrics)
     * - Auto-links new Ticket to parent Ticket if configured on the notice
     */
    public static function itemAddTicket(Ticket $ticket): void
    {
        $categoryId = (int) ($ticket->fields['itilcategories_id'] ?? 0);
        if ($categoryId <= 0) {
            return;
        }

        $entityId   = (int) ($ticket->fields['entities_id'] ?? 0);
        $locationId = (int) ($ticket->fields['locations_id'] ?? 0);
        $notices    = Notice::getActiveNoticesForCategory($categoryId, $entityId, $locationId > 0 ? $locationId : null);

        if ($notices === []) {
            return;
        }

        $newTicketId = (int) $ticket->getID();

        foreach ($notices as $notice) {
            Notice::incrementTicketsOpened((int) $notice['id']);

            if (
                !empty($notice['auto_link_ticket'])
                && !empty($notice['linked_item'])
                && $notice['linked_item']['itemtype'] === Ticket::class
            ) {
                $parentTicketId = (int) $notice['linked_item']['id'];
                if ($parentTicketId > 0 && $parentTicketId !== $newTicketId) {
                    $link = new Ticket_Ticket();
                    $link->add([
                        'tickets_id_1' => $newTicketId,
                        'tickets_id_2' => $parentTicketId,
                        'link'         => Ticket_Ticket::LINK_TO,
                    ]);
                }
            }
        }
    }
}
