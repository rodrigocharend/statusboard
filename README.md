<p align="center">
  <img src="logo.png" alt="Statusboard logo" width="110" />
</p>

<h1 align="center">Statusboard for GLPI 12</h1>

<p align="center">
  <strong>Outage &amp; Scheduled Maintenance Status Board linked to ITIL Categories — with real-time alerts on ticket creation, subscriptions, and availability reports.</strong>
</p>

<p align="center">
  <a href="https://github.com/rodrigocharend/statusboard/releases"><img src="https://img.shields.io/github/v/release/rodrigocharend/statusboard?color=2f3f64" alt="Release"></a>
  <img src="https://img.shields.io/badge/GLPI-12.0%2B-fec95c?labelColor=2f3f64" alt="GLPI 12">
  <img src="https://img.shields.io/badge/PHP-%3E%3D%208.3-777bb4" alt="PHP 8.3+">
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-GPLv3%2B-blue" alt="License GPLv3+"></a>
</p>

<p align="center">
  <em>Available languages:</em> 🇺🇸 English · 🇧🇷 <a href="README.pt_BR.md">Português (Brasil)</a> · 🇪🇸 Español · 🇫🇷 Français
</p>

---

## Overview

During major incidents (ERP outage, network link failure, email degradation) or scheduled maintenance windows, IT Service Desks are flooded with duplicate tickets. **Statusboard** solves this natively inside **GLPI 12** (PHP 8.3+, Symfony Controllers, Twig/Tabler, Firewall strategies) without modifying any GLPI core files.

---

## Key Features

- **Outage & Maintenance Notices**: manage *Outage*, *Degradation / Slowness*, *Scheduled Maintenance*, and *Information* notices with severities (*Low*, *Medium*, *High*, *Critical*), start/ETA dates, pre-notice minutes, multi-entity (`entities_id` / `is_recursive`), and optional `Location` filtering.
- **Many-to-Many ITIL Category Linking + Subcategory Inheritance**: bind one or more `ITILCategory` items directly in the main notice form (and in a dedicated tab) with optional automatic propagation to child subcategories.
- **Real-Time Centered Modal Pop-Up on Ticket Creation**:
  - Standard Ticket form (`front/ticket.form.php`);
  - Simplified / Self-Service Ticket form (`front/helpdesk.public.php`);
  - **GLPI 12 Native Forms** (`/Form/Render/{id}`) containing `ITILCategory` dropdown questions.
- **Configurable Behavior per Notice** (enforced on both frontend and backend via `Hooks::PRE_ITEM_ADD`):
  - **Informative**: displays the modal alert and lets the user continue;
  - **Require confirmation**: requires explicit user acknowledgment in the modal before submitting;
  - **Block creation**: prevents opening tickets on affected categories while active (technicians with the `Bypass` right can still proceed).
- **Optional Parent Ticket / Problem / Change Link**: display a parent reference link and optionally **auto-link newly opened tickets** (`Ticket_Ticket`) to the parent Ticket.
- **Update Timeline & "Notify Me When Resolved" Subscriptions**: post chronological updates (*Investigating*, *Cause Identified*, *Monitoring*, *Resolved*) and notify subscribed users automatically via GLPI's `NotificationTarget` / `QueuedNotification`.
- **Native Self-Service Navbar & Adaptive Home Widget**: adds a top-level **Statusboard** link to the Self-Service navbar via `Hooks::REDEFINE_MENUS` (with live active-notice badge) and an adaptive dashboard card on both Central (`col-xl-6`) and Self-Service (`col-12`).
- **Managerial Reports (`/plugins/statusboard/reports`)** *(Super-Admin & Technician)*:
  - Period filters (7d / 30d / 90d / This year / custom range), Category, Type, and Status;
  - Executive KPIs: total notices, total downtime, **MTTR**, **unique alert viewers** (`glpi_plugin_statusboard_views`), total views, **tickets opened during active alerts**, and **estimated deflection rate (%)**;
  - **Downtime & Estimated Uptime (%) ranking per ITIL Category**;
  - Type & Severity distribution charts, detailed notices table, **CSV export** (Notices & Categories), and clean **Print / PDF** view.
- **Automated Lifecycle (`CronTask`)**: automatically activates scheduled notices at start time and auto-resolves active notices when configured.
- **Optional Public Status Board** (`/plugins/statusboard/public/status`): disabled by default; can be enabled in settings with an optional `?token=...` access token.

---

## Requirements

- **GLPI**: `12.0.0` – `12.9.99`
- **PHP**: `>= 8.3`

---

## Installation

### From GLPI Marketplace
Search for **Statusboard** in **Setup > Plugins > Marketplace**, click **Download**, **Install**, and **Enable**.

### Manual / Docker (`glpi/glpi:12.x`)
1. Download the latest `statusboard-x.y.z.tar.gz` (or `.zip`) from [GitHub Releases](https://github.com/rodrigocharend/statusboard/releases) and extract it into `<glpi>/plugins/statusboard/`.
2. Ensure web server ownership (UID `33:33` / `www-data` on official Docker image):
   ```bash
   chown -R 33:33 plugins/statusboard
   ```
3. Install, activate, and clear cache:
   ```bash
   php bin/console plugin:install statusboard
   php bin/console plugin:activate statusboard
   php bin/console cache:clear
   ```

---

## Default Profile Permissions

Managed in **Administration > Profiles > [Profile] > Statusboard tab**:

| Profile | View Board & Alerts | Create / Update Notices | Delete / Purge | Bypass Ticket Block | Plugin Settings |
|---|:---:|:---:|:---:|:---:|:---:|
| **Super-Admin** | Yes | Yes | Yes | Yes | Yes |
| **Technician** | Yes | Yes | Trash | Yes | No |
| **Observer / Self-Service / Others** | Yes | No | No | No | No |

---

## License

Licensed under the **GNU General Public License v3.0 or later** ([LICENSE](LICENSE)).

Author: **Rodrigo Charão Arend** ([@rodrigocharend](https://github.com/rodrigocharend))
