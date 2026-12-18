> **Fork `profefolisidro/roadlog` — versión mrkt.alwaysdata.net (español + preciosGNC).**
> El backend Go original sigue en `backend/`. La versión que corre en
> <https://mrkt.alwaysdata.net/roadlog/> es un puerto PHP + SQLite en [`mrkt/`](mrkt/README.md)
> (frontend traducido al español, integración con el panel de precios
> `preciosGNC` y despliegue con `mrkt/deploy.sh`). Ver `mrkt/README.md`.

# 🚗 Roadlog

[![Docker Hub](https://img.shields.io/docker/pulls/stomko11/roadlog?label=Docker%20Hub)](https://hub.docker.com/r/stomko11/roadlog)
[![GitHub Container Registry](https://img.shields.io/badge/ghcr.io-stomko11%2Froadlog-blue)](https://ghcr.io/stomko11/roadlog)
[![GitHub release](https://img.shields.io/github/v/tag/stomko11/roadlog?label=version)](https://github.com/stomko11/roadlog/releases)

A self-hosted vehicle expense tracking system. Track fuel fill-ups, other expenses, and monitor consumption across all your vehicles.

## Why Roadlog?

I've long liked the idea behind self-hosted vehicle trackers, but a handful of annoyances (some I hit with tools like Hammond) kept bugging me — so I built my own take and fixed those rough edges the way I wanted. The other driver was **EVCC**: I run it at home for solar charging, so first-class EVCC integration was something I wanted baked in from the start.

It's a single self-hosted container (Go + embedded frontend + SQLite) — nothing external to run. Not trying to replace anything; just a scratch-my-own-itch project that others might find useful. **PRs and suggestions are very welcome.**

## Screenshots

<table align="center"><tr>
  <td align="center"><img src="screenshots/m-02-dashboard.png" width="180" alt="Dashboard"><br>Dashboard</td>
  <td align="center"><img src="screenshots/m-03-dashboard-cards.png" width="180" alt="Dashboard cards"><br>Dashboard cards</td>
  <td align="center"><img src="screenshots/m-04-dashboard-edit.png" width="180" alt="Editing the dashboard"><br>Edit the dashboard</td>
  <td align="center"><img src="screenshots/m-05-vehicle.png" width="180" alt="Vehicle detail"><br>Vehicle detail</td>
</tr><tr>
  <td align="center"><img src="screenshots/m-06-fillup.png" width="180" alt="New fill-up"><br>New fill-up</td>
  <td align="center"><img src="screenshots/m-07-settings.png" width="180" alt="Settings"><br>Settings</td>
  <td align="center"><img src="screenshots/m-01-login.png" width="180" alt="Login with passkey"><br>Login with passkey</td>
  <td></td>
</tr></table>

<p align="center"><img src="screenshots/d-01-dashboard-dark.png" width="49%" alt="Desktop dashboard, dark"> <img src="screenshots/d-02-dashboard-light.png" width="49%" alt="Desktop dashboard, light"></p>

## Features

- **Multi-vehicle support** — petrol, diesel, LPG, CNG, electric, hybrid, plugin hybrid
- **Plugin Hybrid** — choose fuel or electric per fill-up
- **EVCC integration** — auto-import home charging sessions with solar %, actual cost from dynamic tariffs, and savings vs grid
- **Vehicle lifecycle** — mark vehicles as inactive (won't appear in new entries) or hide from stats
- **Smart fill-up form** — pre-fills last odometer, price, and station (configurable), plus **per-station price memory** (remembers the last price you paid at each saved station; a price you typed yourself is kept). Live hints show the price against your last fill-up and the range the amount gives at your average consumption
- **Saved stations** — per fuel type, with autocomplete suggestions
- **Other expenses** — insurance, service, repair, tires, parking, tolls, purchase, sale etc., with an optional odometer reading. The **categories are editable** (Settings → Expense categories, or "+ New category…" right in the form) and shared by all users. **Negative amounts** are money back, e.g. selling the car: they lower the totals, averages and cost per km
- **Recurring expenses** — monthly, quarterly, every 6 months, yearly, every 2 years or every N months (custom); confirm a payment and the next due date moves on by that interval
- **Reminders for anything** — inspection, vignette, tires, oil change…: due by date and/or odometer, repeating every N months and/or N km, whichever comes first. Start one from an expense (it counts from the expense's date and odometer, also when entered afterwards) or add one on its own with quick picks (1 year, 2 years, 1 year / 15 000 km…); without a due date the first one counts from today and the latest odometer
- **Customizable dashboard** — a grid of cards you arrange yourself: tap the pencil to add, remove and reorder cards, give each a width (¼ to full) and height, rename or hide its title, and set its options. Saved per user. Cards:
  - **Car overview** — one car, with the values you pick (spent, consumption, cost per km, odometer, distance, fill-ups, average price, last fill-up)
  - **Summary** — total, fuel, expenses, distance and fill-ups, with the change against the same period last year
  - **Spending chart** — grouped per-vehicle bars, Cost/Distance view, per-month or per-day buckets, fuel/expense breakdown, values per car or per month
  - **Where the money goes** — spending by category, for all cars or one
  - **Averages** — per month, per day, distance per month and a year forecast
  - **Recent entries**, **Coming up** (payments and reminders further ahead), **Due soon**, **Station prices** (cheapest marked) and **EV charging** (kWh, solar share, cost, savings)
- **History** — a single filterable log of all fill-ups and expenses across every vehicle: filter by type, car, station, period, price and volume
- **Vehicle page** — stat tiles (spent, fill-ups, consumption, distance, cost per km), consumption and price trends, an EV solar/grid monthly charging chart (month/day toggle), and a **year-by-year table** with cost per km and the change against the previous year
- **Multi-user** — shared vehicles, user management; self-registration is closed once the first account exists
- **Receipts** — attach photos or PDFs to fill-ups and expenses
- **Installable app (PWA)** — add to the home screen, with shortcuts for a new fill-up or expense
- **Passkeys** — sign in with Face ID / Touch ID / Windows Hello / password manager; name, rename and remove them in Settings
- **CSV import** — with smart column mapping and auto-guess
- **CSV export & full backup/restore**, plus scheduled auto-backup to WebDAV/local
- **Responsive UI** — on phones a bottom tab bar with a + button for a quick fill-up, expense or reminder; on computers a sidebar with the same buttons. Manual view toggle
- **Languages** — English, Deutsch, Slovenčina, Čeština or Polski, chosen per user (Settings → Language, or follow the browser). Translations live in `backend/static/lang/<code>.json`; texts without a translation fall back to English. `node tools/i18n-keys.mjs` lists the texts to translate in `en-keys.json`, `--check` reports missing ones
- **Theme** — light, dark, or auto (follows the OS)
- **Configurable units & formats** — currency (EUR, USD, GBP, CZK, PLN…), volume (L, gal), distance (km, mi), and date format (DD/MM/YYYY, MM/DD/YYYY, YYYY-MM-DD…)
- **Single container** — Go backend + embedded frontend, SQLite database

## EVCC Integration

Automatically import EV charging sessions from [EVCC](https://evcc.io) with full solar/cost data.

**Setup:**
1. Go to your EV's edit page → EVCC Integration section
2. Enter your EVCC instance URL (e.g. `http://192.168.x.x:7070`)
3. Click "Connect & Discover" — select vehicle and loadpoint
4. Set a label (e.g. "Home"), sync-since date, and optionally enable daily auto-sync
5. Set a fallback price for sessions without tariff data (estimates cost using solar %)

**What gets imported:**
- Charged energy (kWh)
- Actual cost (from dynamic tariffs, accounting for solar share)
- Solar percentage per session
- Odometer reading
- Savings vs full grid price

**Deduplication:** Sessions are tagged with their EVCC session ID — re-syncing never creates duplicates.

**Multiple sources:** You can add multiple EVCC instances per vehicle (e.g. home + parents' house).

## Automatic Backup

Roadlog can automatically back up your data to **WebDAV (Nextcloud)** or a **local path** on a configurable schedule.

Configure in **Settings → Automatic Backup**.

### Schedule Options

- **Daily** — runs at a specific time (default 03:00)
- **Weekly** — runs on a chosen day of the week at a specific time
- **Monthly** — runs on a chosen day of the month (1–28) at a specific time

### WebDAV (Nextcloud) Setup

1. In Nextcloud, create a folder for backups (e.g. `Backups/Roadlog`)
2. Go to **Settings → Security → Devices & sessions**
3. Enter a name (e.g. "Roadlog") and click **Create new app password**
4. Copy the generated token

In Roadlog settings:
- **Type:** WebDAV (Nextcloud)
- **URL:** `https://your-cloud.com/remote.php/dav/files/YOUR_USERNAME/Backups/Roadlog/`
- **Username:** your Nextcloud username (found in Settings → Personal info)
- **Password:** the app password token from step 3

> 💡 Use an app password instead of your main password — it bypasses 2FA and can be revoked independently.

### Local Path

Set a directory path (e.g. `/backups/roadlog`). Mount a volume to that path in Docker:

```yaml
volumes:
  - ./data:/data
  - /mnt/nas/backups/roadlog:/backups/roadlog
```

Roadlog will write timestamped JSON backups and auto-clean old ones based on your retention setting.

### Options

| Setting | Description | Default |
|---------|-------------|---------|
| Schedule | Daily or weekly | Daily |
| Retain | Number of backups to keep | 7 |

You can also click **Run Now** to trigger a backup manually.

## Quick Start

### Unraid

1. In Unraid, go to **Docker → Template Repositories**
2. Add: `https://github.com/stomko11/roadlog`
3. Click **Add Container**, select the **Roadlog** template
4. Click **Apply** — done!

Data is stored in `/mnt/user/appdata/roadlog` by default.

### Docker Compose

```yaml
services:
  roadlog:
    image: stomko11/roadlog:latest
    container_name: roadlog
    ports:
      - "3000:3000"
    volumes:
      - ./data:/data
    restart: unless-stopped
```

```bash
docker compose up -d
```

Open http://localhost:3000

**Default credentials:** `admin@roadlog.local` / `roadlog`

> ⚠️ Change the default password after first login, then add a passkey under **Settings → Passkeys** if you like. Passkeys need HTTPS on your own domain (e.g. behind a reverse proxy or Cloudflare) or `http://localhost`.

### Alternative registries

- Docker Hub: `stomko11/roadlog:latest`
- GitHub Container Registry: `ghcr.io/stomko11/roadlog:latest`

## Environment Variables

| Name | Description | Default |
|------|-------------|---------|
| `JWT_SECRET` | Secret for signing auth tokens. When unset, a random one is generated on first start and stored in `DATA_DIR/jwt_secret` | generated |
| `ALLOW_REGISTRATION` | `true` keeps the public sign-up page open. Otherwise only the very first account can self-register and further users are added under Settings → Users | `false` |
| `ROADLOG_URL` | Public address used for passkeys, e.g. `https://roadlog.example.com`. Optional: without it the address is taken from the request (Host / X-Forwarded-Host, X-Forwarded-Proto) | — |
| `PORT` | Server port | `3000` |
| `DATA_DIR` | Directory for SQLite database | `/data` |

## Build from Source

Requirements: Go 1.26+

```bash
cd backend
go mod tidy
go build -o roadlog .
DATA_DIR=. ./roadlog
```

Open http://localhost:3000

## Tech Stack

- **Backend:** Go, Gin, GORM, SQLite
- **Frontend:** Vanilla JS (embedded single HTML file)
- **Container:** Alpine Linux (~20MB)

## Development

```bash
cd backend
DATA_DIR=. go run main.go
```

The frontend is embedded in `backend/static/index.html`. Changes require rebuilding the Go binary.

## License

MIT
