# Badminton Shuttle Queue

A mobile-friendly, server-rendered Laravel app for managing three badminton courts, player skill categories, daily queues, fixed pairs, game/shuttle history, and shuttle payments. The interface uses Blade and plain CSS from `public/css/app.css`; it does not require a Node build.

## Requirements

- PHP 8.3 or newer with PDO SQLite enabled
- Composer
- Laravel Herd (recommended for local Windows development)

This project currently uses Laravel 13 and SQLite.

## Run locally with Herd

1. Open this folder in Herd or add it as a Herd site.
2. In PowerShell, from the project folder, install PHP dependencies:

   ```powershell
   composer install
   ```

3. Create the local environment file and application key:

   ```powershell
   Copy-Item .env.example .env
   php artisan key:generate
   ```

4. Edit `.env` and set an admin password that is not used elsewhere:

   ```dotenv
   ADMIN_PASSWORD=use-a-long-unique-password-here
   DB_CONNECTION=sqlite
   ```

   `database/database.sqlite` is the default SQLite file. Create it if it does not exist:

   ```powershell
   if (-not (Test-Path database\database.sqlite)) { New-Item -ItemType File database\database.sqlite }
   ```

5. Create the schema:

   ```powershell
   php artisan migrate
   ```

6. Open the Herd site URL. The public Shuttle Log is the home page. Use **Admin login** to sign in and manage the queue, players, courts, games, and payments.

If Herd is not serving the project, you can use Laravel's local server instead:

```powershell
php artisan serve
```

Then open `http://127.0.0.1:8000`.

No `npm install`, `npm run build`, or Vite server is needed.

## Features and routes

- `/` and `/shuttle-log`: public, read-only shuttle log, filterable by date.
- `/admin/login`: password-only admin login; configure it with `ADMIN_PASSWORD`.
- `/admin`: today's queue, three courts, re-queue controls, and today's game list. Add and queue a new player directly from the page using the **Add player** modal. Review all complete upcoming matchups, edit their members, and optionally set a preferred court. Unassigned matchups can fill any open court; when a preferred court is busy, the next eligible matchup can fill another open court. Matchups automatically refresh when the waiting queue changes, preserving queue-age priority. A game starts with no shuttle charges. While a court is playing, **Add shuttle** records one shuttle charge for each of that game's four players without ending the game.
- `/admin/players`: add, edit, and remove players; shuttle-history players cannot be deleted.
- `/admin/payments`: search for a player, select a date, mark individual/all shuttles paid, and optionally set a price per shuttle.

Game participants are tracked separately from shuttle charges. No shuttle is charged when a game starts; each **Add shuttle** press adds one separately payable record for all four current players. Game edits and shuttle records are changed transactionally. Queue entries and fixed pairs are scoped to the current calendar date; previous games and payment status remain in the shuttle log.
- Removing a waiting player moves them to the Resting list instead of deleting their queue history. Removing one member of a fixed pair rests both members together; re-queueing either member brings the pair back together.
- The Payments search selects one exact name automatically (or a sole partial match). If multiple players remain possible, choose the intended player from the matching-name links.
- Shuttle counts are intentionally omitted from the Players roster; use the Payments page or Shuttle Log for charge history.

## Tests

Run the focused workflow tests:

```powershell
php artisan test --compact tests\Feature
```

Or run all tests:

```powershell
php artisan test
```

## Free hosting and SQLite persistence

SQLite is a file, so it is only safe on a host whose storage survives process restarts and redeploys. A successful deployment command does not prove that a database file is persistent.

### Free options that can preserve the SQLite file

- **Self-hosting on your own always-on computer** costs no hosting fee if you already own the hardware. Keep the app and SQLite file on its local disk, secure the server, and arrange backups. It depends on your internet connection, power, and router, so it is not reliable public hosting by itself.
- **Oracle Cloud Infrastructure (OCI) Always Free VM** includes eligible compute and block-volume resources. SQLite can persist on the VM's boot/block volume across ordinary process restarts. For safer deployments, place the database on a persistent block volume and point `DB_DATABASE` at that mounted path. OCI resource availability depends on the home region and capacity; eligible idle Always Free compute can be reclaimed, so configure backups and do not treat a free VM as a backup plan. See [OCI Always Free resources](https://docs.oracle.com/en-us/iaas/Content/FreeTier/freetier_topic-Always_Free_Resources.htm).

### Hosts that do not preserve SQLite on their free web tier

- **Render Free Web Services have an ephemeral filesystem.** Local SQLite changes are lost on restarts, deploys, and spin-down. Render documents persistent disks for paid web services; do not deploy this app with SQLite to a free Render Web Service and expect the queue or payment history to survive. See [Render free services](https://render.com/docs/free) and [Render disks](https://render.com/docs/disks).
- Free static-site hosts cannot run this Laravel/PHP app. Other free container/PaaS plans may also use ephemeral storage; verify that the exact plan includes a persistent disk before storing SQLite there.

For any public deployment, set `APP_ENV=production`, `APP_DEBUG=false`, a unique `APP_KEY`, `SESSION_SECURE_COOKIE=true` when served over HTTPS, and a strong `ADMIN_PASSWORD` in the host's secret settings. Run `php artisan migrate --force` as part of initial deployment. Point `DB_DATABASE` at the persistent location, ensure the PHP process can write to the file and its parent directory, and back up the SQLite file regularly. Keep `.env` and production secrets out of source control.

## Matchmaking assumptions

- Skill levels are ranked Beginner (0), Intermediate (1), and Advance (2). A fixed pair's skill is the average of its members' ranks; queue order breaks equal-distance ties.
- The first eligible waiting unit is the anchor. An eligible fixed pair uses its earliest queue position and is selected as a two-player unit.
- If only one member of a fixed pair is waiting, neither member can be selected until both are waiting. Re-queueing either resting member re-queues the pair together.
- Pairing a resting player with a waiting player puts both in resting status so one cannot be called alone. Removing a waiting member of a fixed pair moves both members to resting and retains the pair.
- Editing a finished game changes only its shuttle records; it does not rewrite today's queue. Removing players from a live game returns them to the front of that game's date queue.
- Only an explicitly selected fixed pair is shown together as the same side. The app does not assign or store other teams or partners; players decide the remaining sides on court.
- Game-participant and shuttle-charge categories are saved as snapshots; changing a player's category does not rewrite older game rows.
- The court's **Vacate & call next** confirmation shows the next four selected names before it changes courts or queue statuses.
- When at least two skill categories each have enough waiting players, matchmaking groups those complete skill cohorts together and orders groups by the time their fourth eligible player joined. Otherwise, it starts with the oldest eligible waiting unit and fills with the closest skill levels, using queue order to break ties. Every complete waiting group is shown, with an odd or pair-ineligible remainder left waiting.
- Each upcoming matchup has a court assignment. Only the first scheduled matchup can be called, and it can only be started on its assigned court; change its assignment before calling it if players prefer another court.
- Court confirmations and shuttle-added notifications use an accessible modal with a blurred backdrop.
