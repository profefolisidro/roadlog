# Changelog

## v0.14.0 (2026-12-18)

- Languages: the app can be shown in English, Deutsch, Slovenčina, Čeština or Polski, chosen per user under Settings → Language (or follow the browser). Every text goes through one translation table (`backend/static/lang/<code>.json`, English is built in); missing translations fall back to English. `node tools/i18n-keys.mjs` writes the list of texts to translate (`en-keys.json`), `--check` reports missing ones. Dates use month and weekday names of the chosen language
- Expense categories are editable under Settings → Expense categories (add, rename, reorder, remove, reset) and shared by all users; "+ New category…" in the expense form adds one on the spot. New built-in categories Purchase and Sale. Renaming or removing a category never changes saved expenses
- Negative expense amounts for money back, e.g. selling the car (hint and a ± button under the amount). They lower totals, averages, the year forecast, cost per km and the year table; "Where the money goes" lists them last without a bar and chart bars stay at zero. The new-expense form now accepts a decimal comma (`12,50`) like the edit form
- Recurring expenses: new intervals every 6 months, every 2 years and a custom "every N months" (1–120). Confirming a payment moves the next due date on by that interval. The new-expense form shows the next due date when "Already paid today" is on, and "Coming up" shows the interval
- Reminders are no longer service-only: the block in the expense form is now "Remind me again" (title defaults to the notes, else the category), "This expense takes care of a reminder" closes an open one, and reminders created from an expense are marked "from an expense"
- Standalone reminders get the same quick picks (1 year, 2 years, 1 year / 15 000 km, 2 years / 30 000 km, 30 000 km); without a due date or odometer the first one counts from today and the latest known odometer (shown before saving)
- The + menu (phone) and the sidebar (computer) have a third choice, Reminder: it asks for the car when there are several and opens its reminder form
- Fix: changing the auto-backup type (WebDAV / local path) no longer fails with an error, and saving keeps the settings of the other type

## v0.13.0 (2026-12-02)

- Expenses can record the odometer reading (optional, for your records - no distance or consumption is calculated from it). Shown in the expense list and included in the expense CSV export and import
- Service reminders from an expense: when you log a service, set the next one as every N months and/or every N km, whichever comes first (quick picks: 1 year, 2 years, 1 year / 15 000 km, 1 year / 20 000 km, 2 years / 30 000 km, 30 000 km). It counts from the expense's date and odometer, so a service entered afterwards still lands right; without an odometer the last known reading is used. A new service can close the reminder it takes care of. Editing the expense updates its reminder, deleting it removes the open reminder
- Km-based reminders now really become due: "Due soon", notifications and "Coming up" use the latest odometer from fill-ups and expenses, with a configurable "remind me N km before" (default 1 000). Before, only reminders with a date showed up in "Due soon"
- Marking a reminder done starts the next interval from today and the current odometer, not from the old due date
- Reminder list shows when it is due by date and/or km, how far away that is, and highlights overdue ones

## v0.12.2 (2026-11-30)

- Car overview card: choose whether the cost is shown per 1 km / mi or per 100 km / mi
- Tapping a Car overview card on a phone no longer selects its text before opening the car

## v0.12.1 (2026-11-30)

- Cost per km is split in two: **fuel / km** (or **charging / km** for electric cars) counts only fill-ups or charging, **total / km** adds all other expenses (insurance, service, tires…). Before, "per km" was always the total, which made an electric and a petrol car look almost the same. Shown on the vehicle page tiles, in the year-by-year table and as two separate values in the Car overview card

## v0.12.0 (2026-11-30)

- Passkeys: sign in with Face ID, Touch ID, Windows Hello or a password manager. Add, rename and remove your passkeys under Settings → Passkeys; each shows when it was added and last used. Passwords keep working. Passkeys need HTTPS on your own domain (or http://localhost); the address is taken from the request, or from `ROADLOG_URL` when set
- New look: softer cards and inputs, icons instead of emoji, light and dark themes refreshed
- Mobile: bottom tab bar (Home, Vehicles, History, Settings) with a central + that opens Fill-up / Expense; desktop sidebar gets the same two buttons
- Vehicle page: Fill-up and Expense as the two main buttons, everything else (edit, EVCC sync, CSV import/export) under ⋯; compact stat tiles with icons, plus cost per km
- Fuller dashboard: change against the same period last year next to total, fuel and expenses; a card per car (period cost, consumption, cost per km, odometer, last fill-up); where the money goes by category; averages per month / day / distance with a year forecast; the 5 latest entries; payments and reminders coming up after the next 30 days; collapsible station prices for the last 90 days (cheapest marked) and EVCC charging (kWh, solar share, cost, savings)
- Editable dashboard (pencil next to the period): the dashboard is a grid you put cards into. Add a card, pick its settings, its width (¼, ⅓, ½, ⅔, ¾ or full on a computer; phones stack them) and height, then reorder or remove cards. Cards: Due soon, Summary (with or without the year comparison), Spending chart, Car overview (pick the car and which values it shows; add one per car or several), Where the money goes (all cars or one), Averages (pick values), Recent (count, type, car), Coming up (count, car), Station prices (time span) and EV charging. Every card can get its own title or hide it. The layout is saved per user on the server
- Year-by-year table per vehicle: total, fuel, other expenses, distance, cost per km and the change against the previous year
- Fill-up form: units inside the fields, live hints for the price against your last fill-up and the range this amount gives at your average consumption
- Receipts: attach photos or PDFs to fill-ups and expenses (photos are shrunk to ~1600 px before upload); a paperclip marks entries that have one. Files are stored in `DATA_DIR/attachments` and are not part of the JSON backup
- Dashboard chart: choose the values on the bars under ⚙ → Values on bars: each car (default, as before), monthly total, or none. Vehicle charts show their single value horizontally; tapping a bar on a phone shows its tooltip
- Installable as an app (PWA) with home-screen shortcuts for a new fill-up or expense
- Docker build uses Go 1.26

## v0.11.1 (2026-11-30)

- Security: self-registration is closed once any user exists (set `ALLOW_REGISTRATION=true` to reopen it). Vehicles are shared between users, so an open sign-up page on a public instance gave every newcomer all data. New users are added under Settings → Users
- Security: without `JWT_SECRET` the server used a fixed key that is public in this repository, so anyone could sign a valid login token. A random key is now generated on first start and kept in `DATA_DIR/jwt_secret`. Everybody is logged out once after the update
- Tokens are only accepted when signed with HS256
- The login limit (5 per 15 minutes) now counts failed attempts only; successful sign-ins no longer lock you out
- New fill-up: a price you typed yourself is no longer replaced by the remembered station price when you pick the station afterwards. The remembered price still fills in while the field holds the pre-filled value or is empty

## v0.11.0 (2026-11-14)

- Fix: a recurring expense entered as already paid (e.g. a yearly tax paid in the past) now counts in the dashboard spending overview and in History. Before, only the vehicle page counted it. All three use the same rule now: only a future-only recurring template is left out (#1)
- Money is formatted the way each currency is written - `1.234,56 €`, `$1,234.56`, `1 234,56 Kč` - instead of number + symbol; Chilean peso (CLP) added (#1)
- Pure-Go SQLite driver (no cgo): Docker images are now built for amd64, arm64 and arm/v7 (Raspberry Pi 2/3, 32-bit). Existing databases work unchanged: dates are written in the same format as before (#1)

## v0.10.2 (2026-09-13)

- Dashboard filters (period, cost/distance, breakdown, hidden cars, show-days, show-values) now persist across page refresh

## v0.10.1 (2026-09-13)

- History filters reworked into compact dropdowns: multi-select Type / Cars / Stations (with All/None), a Period selector (like the dashboard), and </>/between range filters for price-per-unit, total, and volume
- Responsive fixes: nav wraps instead of overflowing on narrow screens, dashboard title/period aligned, summary stacks cleanly on mobile; added a Mobile/Desktop/Auto view toggle
- Chart polish: rotated per-bar value labels with room above tall bars, tooltips honour the date format and show real (unrounded) values, "<1" for tiny nonzero values, "0" on empty months
- Per-vehicle Consumption/Price-trend and EV Monthly-charging charts use the bucketed style with a Month/Day toggle
- Currency shown as a suffix everywhere (e.g. `12.34€`); date/time inputs use local time (not UTC)

## v0.10.0 (2026-09-13)

- **History page** — one filterable log of all fill-ups + expenses across all vehicles (filter by type, car, station, period, price, volume); rows are clickable to edit
- **Dashboard redesign** — compact summary strip; grouped per-vehicle bars (side-by-side); Cost/Distance view toggle; per-month or per-day buckets; cost-type breakdown (fuel/expense); clickable legend to show/hide cars; per-bar value labels; chart options moved to a cog menu
- **Per-station price memory** — the fill-up form pre-fills the last price paid at a chosen saved station (toggle in Settings)
- **Per-vehicle charts** restyled to the same bucketed look, with a Month/Day toggle; EV monthly charging shows solar/grid split
- **Responsive desktop layout** — left sidebar on wide screens, plus a manual Mobile/Desktop/Auto view toggle
- **Theme** — light / dark / auto (follows OS); removed the separate Settings theme row
- **Date format** setting (DD/MM/YYYY, MM/DD/YYYY, YYYY-MM-DD, …); currency shown as a suffix (e.g. `12.34€`)
- Collapsible Settings sections
- Fixes: local-time (not UTC) in date/time inputs; correct period date ranges; contiguous month buckets (no gaps); merged-rule/EVCC station-name cleanups

## v0.9.1 (2026-06-30)

- Time-based backup scheduling: pick exact time for daily, day+time for weekly, day-of-month+time for monthly
- Fix: backup failures no longer mark last_run as successful (prevents missed backups)
- Add backup scheduler logging (visible in docker logs)

## v0.9.0 (2026-06-29)

- Automatic backup to WebDAV (Nextcloud) or local path with daily/weekly schedule
- Configurable retention (keep last N backups)
- "Run Now" button for manual trigger
- Rename dashboard chart from "Monthly Spending" to "Spending Overview"
- Remove redundant "Spending by Vehicle" section (info already in stacked chart)

## v0.4.0 (2026-06-27)

- Fix backup download (was failing with "file not available")
- Backup filename now includes timestamp
- Add favicon
- Pagination for fill-up and expense lists (10 per page, compact ← 1 … 5 … 18 → navigation)
- Fix CSV import: robust unit stripping (kWh, KWH, Kwh, ltr, gallon, all currencies, case-insensitive)
- Mobile button layout improvements on vehicle detail page

## v0.3.0 (2026-06-27)

- Expense CSV export
- Backup/restore now includes expenses
- Plugin Hybrid vehicle type (supports both L and kWh)
- Bulk delete for fill-ups and expenses
- Floating action button (FAB) on dashboard for quick-add

## v0.2.0 (2026-06-27)

- CSV import for expenses (same flow as fill-ups)
- Single Import button with type selection (Fill-ups or Expenses)
- Dashboard chart shows fuel vs expenses as stacked bars
- Legend shows per-vehicle breakdown (fuel + expenses)
- Auto-create DATA_DIR if it doesn't exist (fixes Unraid startup crash)

## v0.1.0

- Initial release
