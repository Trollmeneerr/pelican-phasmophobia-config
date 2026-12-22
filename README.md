# Phasmophobia Config

A Pelican plugin that adds a **Phasmophobia Config** page to servers running the
[Phasmophobia Private Server egg](https://github.com/Trollmeneerr/pelican-phasmophobia-egg).

## Install

Copy this folder to the panel's `plugins/phasmophobia-config`, then enable it under Admin > Plugins
(or `php artisan p:plugin:install phasmophobia-config`).

## What it does

- Edits `remote-config.json` (the path in the server's `REMOTE_CONFIG` variable): active event, event tasks and rewards,
  seasonal targets and end dates, crossplay, game versions, map rotation per weekday, Twitch drops, plus JSON editors for the
  rest. The server reads the file on every request, so a save applies without a restart.
- Keys the form doesn't show are kept. Before every save a copy goes to `remote-config-backups/` (the last 20 are kept;
  `PHASMO_BACKUPS_KEPT`). The header's More menu has Edit raw JSON, Restore backup, Download and Reset to defaults.
- **Badges:** "Every player has every badge" writes `badge-unlocks.json` next to `badges.json`. Every player then gets the
  listed badges plus every badge anyone earned on the server. Needs a server build from
  [pelican-phasmophobia-egg](https://github.com/Trollmeneerr/pelican-phasmophobia-egg) from 13 December 2026 or later
  (reinstall the server once to update).
- Access: `file.read-content` to see the page, `file.create` + `file.update` to save. Root admins and the owner always can.
- Which servers get the page: `config/phasmophobia-config.php` (`PHASMO_EGG_IDS`, `PHASMO_STARTUP_CONTAINS`,
  `PHASMO_EGG_NAME_CONTAINS`).

`resources/defaults/remote-config.json` is a copy of the egg's default `remote-config.json`, used by Reset to defaults.
