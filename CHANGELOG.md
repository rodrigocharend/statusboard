# Changelog

All notable changes to the **Statusboard** plugin for GLPI 12 will be documented in this file.

## [1.0.0] - 2026-12-17

### Added
- Outage, Degradation, Scheduled Maintenance, and Information notices management (`Notice`) with multi-entity and optional location filtering.
- Many-to-many linking with `ITILCategory` directly in the main notice form and dedicated tab, including automatic inheritance for child subcategories.
- Real-time centered modal pop-up alert on Standard Ticket creation, Simplified Self-Service, and GLPI 12 native Forms (`/Form/Render/{id}`).
- Per-notice configurable ticket behavior (`Informative`, `Require confirmation`, `Block creation`) enforced on both frontend and backend (`Hooks::PRE_ITEM_ADD`), with technician `Bypass` right.
- Optional linking to parent `Ticket`, `Problem`, or `Change` with automatic linking of newly opened tickets (`Ticket_Ticket`).
- Chronological update timeline (`NoticeUpdate`) with automatic parent resolution sync.
- One-click "Notify me when resolved" subscriptions (`NoticeSubscriber`) integrated with GLPI `NotificationTargetNotice` and `QueuedNotification`.
- Native Self-Service top navbar entry via `Hooks::REDEFINE_MENUS` with live active-notice badge.
- Adaptive Home dashboard widget for both Central and Self-Service interfaces.
- Optional Public Status Board (`/plugins/statusboard/public/status`) with optional access token.
- Managerial Reports (`/plugins/statusboard/reports`) with category downtime & estimated uptime (%), MTTR, unique alert viewers (`glpi_plugin_statusboard_views`), tickets opened during active alerts, deflection rate, CSV export (Notices & Categories), and print/PDF support.
- Automated `Lifecycle` GLPI CronTask for scheduled activation and auto-resolution.
- Full localization support: `en_US`, `pt_BR`, `es_ES`, and `fr_FR`.
