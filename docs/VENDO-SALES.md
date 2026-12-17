# VENDO Sales — Classic Basic Payment

## Purpose

The orange **VENDO** button in the Classic Basic Payment toolbar opens a read-only searchable view of Piso WiFi Vendo sales. Its companion **Manage PPP** action is visually reduced to a gear icon in Basic mode; the existing PPP actions and payment data are unchanged.

## Router setup

1. In **BETA → Connections**, save a MikroTik RouterOS API connection whose **Host** is exactly `10.13.88.254`.
2. Set a dedicated, least-privilege RouterOS username and password with permission to read `/system/script/print`; the plugin reads those credentials from the existing encrypted BETA Secret Store. No credentials are embedded in this module or JavaScript.
3. Ensure the **WordPress/PHP server** can reach this internal IP on the saved API/API-SSL port. Client browser access to the private IP is not required.
4. Open Classic Basic Payment and select VENDO. A clear setup error appears if there is no saved connection.

Only exact named scripts are read; no RouterOS scripts are run or modified. The module never sends raw script source to the browser. It parses plain numbers such as `13822` or `2,341` (optional PHP/₱ prefix) from each script's Source. Non-numeric source is shown as unavailable.

## Script mapping

For Vendo number `N`:

- Daily: `AirFiber - Centralize N - Daily`
- Monthly: `AirFiber - Centralize N - Monthly`

**4xx exception:** Vendo 435 reads script 35, Vendo 434 reads script 34. All other numbers are used as-is: e.g. Vendo 334 reads script 334. If a 4xx owner is not explicitly in the supplied directory, it is displayed as unverified rather than assuming the owner of xx.

Aggregate script names:

- `TotalDailySales`
- `TotalMonthlySales`

These are read, not calculated by summing the individual scripts.

## Netwatch status in Basic VENDO search

A second admin-only, nonce-protected, read-only AJAX endpoint retrieves RouterOS `/tool/netwatch/print` once (rather than one request per Vendo). It shows green **Online** for `up`, red **Offline** for `down`, and **Unknown** when there is no matching monitor. The `Since` field reports the RouterOS Netwatch state timestamp without inventing local time conversions.

- `10.0.41.251` maps to Vendo 41 (third octet).
- `10.3.32.251` normally maps to Vendo 332 (300 + third octet).
- **Explicit operator exception:** `10.3.23.251` also maps to Vendo 332, per the supplied inventory.
- Search `down` or `offline` to list offline Vendos; search `up` or `online` for active monitors.
- A Netwatch entry in a down state is distinct from a missing monitor; unknown is never automatically labelled offline.
- Disabled Netwatch entries are excluded, and duplicate mappings are shown as Unknown to avoid false certainty.
- This is a live snapshot cached for 20 seconds, **not a historical uptime database**. The `Since` field comes directly from Netwatch and may refer to an earlier status change.

The PHP server must have read permission for `/tool/netwatch/print` on the same saved 10.13.88.254 connection. If an exception creates overlapping mappings, reconcile the host records on the router.

## Search-result coin totals

Each VENDO dropdown result displays **Today's Coins** and **Monthly Coins** alongside the owner/location and Netwatch status. The values come from the existing read-only daily/monthly numeric RouterOS scripts, not new counters or calculations. No click-through is required. The displayed results are requested through one admin-only, nonce-protected AJAX batch call (up to 30 Vendo IDs). All uncached script reads reuse one RouterOS connection, and each two-script pair shares the existing 20-second server cache. The browser cache also expires after 20 seconds.

Missing, nonnumeric, or inaccessible values show an unavailable/blank indicator rather than ₱0. This is a live counter display only, not historical collection or date-range reporting.

## Period definitions

- Daily source is reset at 00:01, per the existing MikroTik schedule.
- Monthly source is reset on the 20th of each month.
- Displayed values are a current snapshot, not a historical database. Reads are cached for 20 seconds. The module never tries to reset or modify MikroTik sales values.

## Owner directory

`data/vendo-owners.txt` contains the owner/number/location information supplied for the first implementation. Unspecified numbers are still searchable by exact numeric ID, but their owner appears as Not mapped. Some rows in the source inventory were blank or had unknown names; they are represented as unknown.

## Files

- `includes/class-afc-vendo-sales.php` — authenticated read-only AJAX adapter using the saved BETA RouterOS connection.
- `assets/js/vendo-sales.js` — Basic Payment VENDO mode, owner search, and sales cards.
- `assets/css/vendo-sales.css` — orange button, responsive read-only sales view, gear Manage presentation.
- `data/vendo-owners.txt` — user-supplied number, owner, location directory.
- `airfiber-centralized.php` — class registration and version bump.

## Verification checklist

- Test WordPress administrator access and rejection of non-admin requests.
- Confirm PHP can reach 10.13.88.254 with the configured API port.
- Verify 34, 334, 435 and 0 values against System → Scripts → Source.
- Confirm TotalDailySales and TotalMonthlySales scripts exist and are numeric.
- Confirm Cash/GCash and Manage PPP remain unaffected when toggling VENDO.
- Confirm the view works on both WordPress admin and Classic frontend app.
- Run the repository PHP lint and JavaScript syntax checks before production rollout.

**Not yet validated against the live core** because this conversation cannot directly access the private router.
## Range controls and offline count (2.16.2)

- The VENDO header now includes a Wi-Fi-off icon with the current Netwatch offline count alongside the Sales History chart icon. Clicking toggles the offline-only search filter; clicking again restores normal search. Missing Netwatch records never count as offline.
- The compact totals strip starts with a **Live Sales** selector. Live mode continues to show the current MikroTik combined Daily and Monthly counters.
- **1 Month · 15th–14th** shows a report for the current operator billing cycle, calculated from the saved WordPress counter history. It **does not** change the router's own script reset on the 20th.
- **Custom…** is a permanent selector entry. Admins can add named date presets (From/To), edit via the ⋯ button, and delete them. Presets are stored in each administrator's WordPress user meta `afcn_vendo_saved_ranges`, with nonce and capability protection, no router writes. Up to 30 presets, max 367 days each.
- Selecting any historical date range changes the summary to **Recorded Sales** and **Coverage**. These figures are derived from `afcn_vendo_history`, not the live router counters. Partial/missing dates and ambiguous reset intervals are disclosed. A missing value is never displayed as a verified zero.
- The selector intentionally changes the **summary totals**, while per-Vendo search result coins remain the existing live counters.


## Print all VENDO sales (2.16.3)

An icon-only printer button now appears at the **right end of the compact totals/range strip**, separate from the chart icon that opens the on-screen history. Clicking it opens a print-preview dialog for the currently selected dropdown entry:

- **Live Sales** prints current daily and monthly coin counters for all Vendos, fetched once via the existing read-only MikroTik snapshot reader. These are live balances, not historical income.
- **1 Month (15th–14th)** and saved **Custom** ranges print the current selected period from the **WordPress historical snapshot database**, not the live scripts.
- Rows include Vendo number, mapped owner and location, numeric sales and any incomplete-coverage markers. Unknown/missing data are printed as em dashes, never as fake zero revenue.
- Source aliases, including 4xx-to-xx, are grouped by underlying script to prevent double-counting. The combined All Vendos amount always comes from the separately tracked router total counter, **not** the sum of individual Vendo rows.
- Historic totals are observed increments only, so opening balances, resets and missed collection periods may be missing. The printed footer explicitly warns when the period is incomplete.
- The print-preview report is one administrator-only nonce-protected AJAX request. The historical mode runs one SQL aggregation query rather than separate requests for each Vendo. It is read-only and does not modify scheduler, router scripts, source values, payment records, or history.
- The browser's Print button prints only the report preview with A4-friendly table pagination.

Files: `next/features/vendo-history/class-vendo-history.php`, `bootstrap.php`, `ranges.js`, new `print.js`, `history.css`, and `includes/class-afc-vendo-sales.php`.

**Testing:** JavaScript syntax and merge marker checks performed; actual PHP lint and browser rendering still require an environment with repository source and WordPress runtime. Validate live snapshot, saved custom period, no-data partial history, and multi-page printing before production use.

## Quick Entry and sheet resets (2.17.4)

Open VENDO > Quick Entry to preview the latest dated Vendo 2026 tab through today in Manila. The amount field follows matched blank Original cells in sheet order. Enter queues a collection and advances immediately. Ctrl+Enter skips without saving. Use search for manual selection. Check the queue for save or sync failures. Editing the preview date affects imports and bulk resets only. New collections use their collection date.

For already entered positive amounts, review the devices, select them and confirm Reset Current + Total. Keep the page open. Stop takes effect between devices. This clears all current and lifetime sales, including any coins received since collection. Opening Quick Entry and importing do not send batch resets. New-entry auto-reset is a separate opt-in.

The AJAX handler checks administrator permission and nonce, re-reads Original and VENDO MAC, compares signed device rows, and double-reads the ESP. Shared addresses are grouped. Conflicts require review. Date and device claims in non-autoloaded afcn_both_MMDDYY_NUMBER options prevent repeats and retain before/after readings. Treat interrupted attempts as unresolved until manually inspected. Prior verified owner labels apply only to that collection. Use the CLI tests listed in CONTINUE-HERE.md without contacting devices.

## VENDO Directory (2.17.5)

In VENDO Sales open VENDO Directory to edit, add, or Sync now. The connected Vendo 2026 workbook must contain VENDO Directory with columns Owner, Vendo #, Location, Aliases (separate with |), Notes. Keep the header and use plain values. Use one row per device. Include previous collection names as aliases when renaming. To retire a mapping clear the owner and aliases in Sheets. Editing a name does not change existing collection tabs or historical records. The old VENDO MAC tab is no longer polled.

Editing from AIRFIBER checks the sheet version, writes one row with RAW values and reads it back. Refresh if a stale edit is rejected. Avoid simultaneously sorting or changing rows during a save. Search uses a workbook-specific non-autoloaded WordPress option. Opening VENDO or its directory refreshes that cache. The afcn_directory_poll WP-Cron event runs approximately every five minutes when WordPress receives traffic. Imports, Quick Entry sync and resets require a fresh read. An unavailable sheet blocks these operations. A duplicated number blocks both rows. An ambiguous name blocks that label. Notes are informational. Trusted workbook editors control device mappings, so restrict workbook edit access accordingly.

Test with php tests/vendo-directory.php, php tests/vendo-sheet-reset.php and node tests/quick-entry.js. Do not run reset actions to check directory sync.
