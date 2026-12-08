# VENDO Sales — Classic Basic Payment

## Purpose

The orange **VENDO** button in the Classic Basic Payment toolbar opens a read-only searchable view of Piso WiFi Vendo sales. Its companion **Manage PPP** action is visually reduced to a gear icon in Basic mode; the existing PPP actions and payment data are unchanged.

## Router setup

1. In **BETA → Connections**, save a MikroTik RouterOS API connection whose **Host** is exactly `10.13.88.251`.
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
- Confirm PHP can reach 10.13.88.251 with the configured API port.
- Verify 34, 334, 435 and 0 values against System → Scripts → Source.
- Confirm TotalDailySales and TotalMonthlySales scripts exist and are numeric.
- Confirm Cash/GCash and Manage PPP remain unaffected when toggling VENDO.
- Confirm the view works on both WordPress admin and Classic frontend app.
- Run the repository PHP lint and JavaScript syntax checks before production rollout.

**Not yet validated against the live core** because this conversation cannot directly access the private router.