# Sunshine

Sunshine finds things for a family to do near home.

Once a week, an AI agent (Anthropic's Claude, through the [Laravel AI SDK](https://github.com/laravel/ai), with web search and web fetch) looks for events in the next three weeks near your home and any other places you go, on the days you are free. New finds land on Upcoming, the home page. You can also run an ad hoc search for any place and dates, for a trip or something specific.

You mark what you make of each event, and every later run reads those marks:

- **Interested** moves it to Plans.
- **Not for us** drops it. It can also drop the same thing's other dates and ones like it.
- **Went** keeps it in History, with a rating and a few notes on how it went.
- **Didn't go** closes it out.
- **Can't make it** hides it without saying anything about whether you like it.

## Project status and support

Sunshine is a personal project, shared as-is. It is built for one family's use and changes when that use calls for it.

- There is no support. Issues and pull requests may not get a reply soon, or at all.
- There is no roadmap and no promise that anything will be fixed, added or merged.
- Forks are welcome. If you want it to work differently, forking is the reliable way to get there.

## Features

- A weekly scan on the day you pick, plus "Check now" to run one any time.
- Ad hoc searches for any place and date range.
- Watched pages (Sources): event calendars and venue pages that each scan reads. Pages that only fill in their events with JavaScript can be opened in a headless browser.
- Activities: each thing to do gathers every date it was found on, with notes, photos and a checklist. You can avoid an activity, so it is never suggested again, or merge duplicates.
- A short summary of the family's taste, rewritten about once a week from what you marked.
- A Usage page with the tokens, web searches, pages fetched and estimated cost of every AI run.
- An MCP server, so Claude (on the web, desktop, phone or in Claude Code) can tell you what you have planned today, read your preferences, manage watched pages and run searches for you.

The whole interface is a [Filament](https://filamentphp.com) panel.

## Costs

Every scan and search calls the Anthropic API, with web search and web fetch. That costs real money on your Anthropic account each time it runs. A weekly scan runs once near home and once more for each other place you list.

Sunshine records the tokens, web searches, pages fetched and estimated cost of each run on the Usage page. Costs come from the per-model rates in `config/sunshine.php`. Check those against Anthropic's current pricing. A model that isn't listed there is tracked without a cost.

What affects the cost:

- `ANTHROPIC_MODEL`: the model the main agent (the scout) runs on. This is most of the cost.
- `PAGE_READER_MODEL` and `TASTE_MODEL`: cheaper models for reading pages and summing up taste.
- `READ_PAGES`: when true (the default), Sunshine fetches watched pages itself and has the cheap reader model list their events, so the scout doesn't fetch them. When false, the scout fetches every page.
- `DISCOVERY_DAYS_AHEAD`: how far ahead each scan looks (default 21 days).
- How many other places you list in Preferences. Each one is a run of its own.
- How many watched pages you add. Each run reads the pages for its place.
- How often you press "Check now" or run ad hoc searches.

Set a spending limit on your Anthropic account.

## Requirements

- PHP 8.5, with the extensions Laravel needs, plus `pcntl` (so the queue worker can stop jobs that run too long) and `proc_open` (pages are read in parallel processes). Composer still installs on 8.4, but Sunshine is no longer tested there.
- Composer.
- Node.js 20.19 or newer, for Sunshine's browser (`browser/`, Playwright with headless Chromium).
- MySQL. Sunshine is developed and run on MySQL. The test suite runs on SQLite, but real use on SQLite is untested.
- A queue worker. Every scan and search runs on the queue.
- The scheduler, run by cron every minute. It starts the weekly scans.
- An Anthropic API key.

The interface uses Filament's own built assets, so no front-end build step is needed to run it.

## Self-hosting

### 1. Get the code and dependencies

```bash
git clone https://github.com/philmareu/sunshine.git
cd sunshine
composer install --no-dev --optimize-autoloader
```

Use `--no-dev` in production. The dev dependencies are only for development and testing.

### 2. Configure the environment

```bash
cp .env.example .env
php artisan key:generate
```

Edit `.env`. Set at least:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://sunshine.example.com

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=sunshine
DB_USERNAME=sunshine
DB_PASSWORD=your-password

ANTHROPIC_API_KEY=your-key
```

Sunshine's own settings, from `config/sunshine.php` and `config/ai.php`:

| Variable | Default | What it does |
|---|---|---|
| `ANTHROPIC_API_KEY` | (none) | Your Anthropic API key. Required. |
| `ANTHROPIC_MODEL` | `claude-sonnet-5-5` | The model the scout runs on. |
| `PAGE_READER_MODEL` | `claude-haiku-5-5` | The cheap model that lists the events on each page Sunshine reads itself. |
| `TASTE_MODEL` | `claude-haiku-5-5` | The cheap model that writes the weekly taste summary. |
| `READ_PAGES` | `true` | Read watched pages with the cheap model before the scout runs. `false` leaves every page to the scout's fetch. |
| `PAGES_AT_ONCE` | `6` | How many pages Sunshine reads at once. Each is a PHP process of about 100 MB, so a small server needs fewer: use `2` with 512 MB. Too many gets the server restarted mid-scan, and the scan fails with "attempted too many times". |
| `DISCOVERY_DAYS_AHEAD` | `21` | How many days ahead the weekly scan looks. |
| `PHOTOS_DISK` | `local` | The filesystem disk for activity photos. Keep it private. |
| `BROWSER_NODE` | `node` | The Node binary that runs `browser/render.mjs`. Set a full path if `node` isn't on the worker's `PATH`. |
| `BROWSER_URL` | | The address of Sunshine's browser when it runs somewhere else, such as `https://<app>.fly.dev`. Empty runs Chromium on this server. See [Set up Sunshine's browser](#4-set-up-sunshines-browser). |
| `BROWSER_TOKEN` | | The token Sunshine's browser somewhere else knows Sunshine by: the same value as its own `BROWSER_TOKEN`. |
| `AI_PROVIDER` | `anthropic` | The AI provider. Sunshine is built for Anthropic: the web tool versions, prompt caching and cost tracking are Anthropic-specific, and the reader and taste models default to Anthropic models. Other providers are untested. |
| `ANTHROPIC_URL` | `https://api.anthropic.com/v1` | The Anthropic API base URL. |

Queue setting worth knowing: `DB_QUEUE_RETRY_AFTER` (default `500` in `.env.example`) must stay above the search job's 450-second timeout (`App\Jobs\RunSearch::$timeout`). If it's lower, a long search can be picked up a second time while it is still running, and fail.

The rest of `.env` is standard Laravel. Sessions, cache and the queue use the database by default, so nothing beyond MySQL is needed. Mail isn't used.

### 3. Set up the database

```bash
php artisan migrate --force
php artisan passport:keys
```

`passport:keys` makes the keys that sign Claude's sign-ins (see [Connecting Claude](#connecting-claude)), in `storage/oauth-*.key`. Make them once and keep them: new keys sign everyone out of Claude. If `storage/` doesn't persist between deploys, set `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY` in `.env` instead.

### 4. Set up Sunshine's browser

Some event pages only fill in their events with JavaScript. Sunshine opens those in headless Chromium.

```bash
cd browser
npm ci
npx playwright install chromium
cd ..
```

On a fresh Linux server, also install Chromium's system libraries once:

```bash
cd browser && sudo npx playwright install-deps chromium
```

Run `npx playwright install chromium` as the same user the queue worker runs as. Playwright keeps Chromium in that user's `~/.cache/ms-playwright`. If you put it somewhere else, set `PLAYWRIGHT_BROWSERS_PATH` for the worker.

#### On a small server: run the browser at Fly.io

Chromium takes a core and up to 750 MB while it shows a page, which a small server doesn't have to spare. On Laravel Cloud, the Chromium a build installs also isn't where the running app looks for it. Sunshine's browser can run on a machine of its own at [Fly.io](https://fly.io) instead (`browser/server.mjs`, `browser/Dockerfile`, `browser/fly.toml`). The machine is stopped until Sunshine asks for a page, and Fly.io bills it by the second while it runs.

Skip the steps above, and do this once with [flyctl](https://fly.io/docs/flyctl/install/):

```bash
cd browser
export FLY_APP=<app>                 # a name of your own, not yet taken at Fly.io: the commands below use it
fly apps create $FLY_APP
openssl rand -hex 32                 # a token only Sunshine and its browser know
fly secrets set BROWSER_TOKEN=<the token>
fly deploy --ha=false
```

Then tell Sunshine where its browser is, in `.env`:

```dotenv
BROWSER_URL=https://<app>.fly.dev
BROWSER_TOKEN=<the token>
```

Anyone can reach that address, so the browser shows nothing without the token. It shows pages the way it does on Sunshine's own server: public addresses only, and only the page Sunshine asked for.

The machine is a `performance-1x`, one core of its own with 2 GB. A shared core is too slow: Fly.io holds it to a sixteenth of a core after its first seconds, and a page takes around ten seconds of one. A few minutes after a scan, `fly status -a <app>` should show the machine as `stopped`.

To have GitHub deploy the browser whenever `browser/` changes (`.github/workflows/browser.yml`), save two repository secrets: the app's name as `FLY_APP`, and a deploy token for it as `FLY_API_TOKEN`:

```bash
fly tokens create deploy -a <app>
```

`browser/fly.toml` leaves the app's name out, so a deploy without `FLY_APP` (or `-a <app>`) stops with an error.

### 5. Create the first user

There is no sign-up page. Create users from the command line:

```bash
php artisan make:filament-user
```

It asks for a name, email and password. Every user can sign in and has their own preferences, scans and history. There is no password reset by email and no profile page, so use the same command (or `php artisan tinker`) to manage accounts.

### 6. Run the queue worker

Scans and searches run on the queue. A search can take several minutes. Run a worker under Supervisor or systemd so it restarts if it stops. A Supervisor example:

```ini
[program:sunshine-worker]
command=php /var/www/sunshine/artisan queue:work --sleep=3 --tries=1
directory=/var/www/sunshine
user=www-data
autostart=true
autorestart=true
stopwaitsecs=500
redirect_stderr=true
stdout_logfile=/var/www/sunshine/storage/logs/worker.log
```

`stopwaitsecs` gives a running search time to finish when the worker is stopped. After each deploy, run `php artisan queue:restart` so the worker picks up the new code.

### 7. Run the scheduler

Add one cron entry for the user the app runs as:

```cron
* * * * * cd /var/www/sunshine && php artisan schedule:run >> /dev/null 2>&1
```

The scheduler runs `events:discover` every hour. It starts each user's weekly scan once their landing day has begun in their timezone, unless a scan has already started since then.

### 8. Serve it

Point your web server (Nginx, Caddy, Apache) at the `public` directory, the same as any Laravel app. Serve it over HTTPS. Then cache the configuration:

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan filament:optimize
```

Run `php artisan config:clear` (or `config:cache` again) after changing `.env`.

### Photo storage

Activity photos are family photos, so they go on a private disk and are shown through links that expire after 30 minutes. The default `local` disk keeps them in `storage/app/private` and serves those links itself. Back that directory up along with the database.

To use S3 or a compatible store, install `league/flysystem-aws-s3-v3`, set the `AWS_*` variables, and set `PHOTOS_DISK=s3`. Keep the bucket private.

## First run

Sign in, then:

1. **Preferences.** Set your home location (a town or neighborhood works), your timezone, the days you are free all day and the days you are free only in the evening, and your landing day: the day the weekly scan runs, so new events are waiting that morning. Add interests, things to avoid and a budget if you like. Under "Where you are" you can list other places you go. Each gets a run of its own in every scan.
2. **Sources.** Add pages to watch: a library's event calendar, a venue's listings, a city's events page. Choose where each is checked (near home, or one of your other places). Turn on "Open it in a browser" for pages that only show their events with JavaScript. If a page has one address per day, put `{date}` (or `{date:FORMAT}` with PHP date letters) where the date goes.
3. **Upcoming.** Press "Check now" to run a scan right away. It takes a minute or two for each place. New events appear on Upcoming.
4. Mark what you find. Later runs learn from it.

## Connecting Claude

Sunshine runs an MCP server at `/mcp`. Claude can use it to tell you what you have planned (today, the next few hours or the week, with your notes and checklist for each), list what is on Upcoming, read your preferences, list, check, add and remove watched pages, start and read ad hoc searches, and read scans. It acts as the user who approved it.

Claude signs in with OAuth: you log in to Sunshine and approve it, and it never sees your password. The **Claude** page in Sunshine ("Connect Claude") shows the server URL and the Claude Code command, and lists the apps you have connected, each with a **Disconnect** button.

- **Claude on the web, desktop or phone:** in Claude's settings, add a custom connector and paste the server URL, such as `https://sunshine.example.com/mcp`. Claude sends you to Sunshine to log in and approve it.
- **Claude Code:** run

  ```bash
  claude mcp add --transport http --scope user sunshine https://sunshine.example.com/mcp
  ```

  then use `/mcp` in a Claude Code session to sign in.

Only Claude's own addresses (`claude.ai`, `claude.com`) and local callbacks (`http://localhost`, for Claude Code) can sign in. To allow another MCP client, add its redirect domain to `redirect_domains` in `config/mcp.php`.

## Security notes

- **Sunshine fetches web pages from your server.** The scan reads watched pages, follows their redirects, and can open them in headless Chromium. It only connects to public addresses, checks each redirect, follows robots.txt, and the browser only reaches the web through a proxy that allows public addresses on ports 80 and 443. Even so, run it somewhere where outgoing web requests to arbitrary sites are acceptable. With `BROWSER_URL` set, the browser runs on its own machine, which shows a page only to a request with `BROWSER_TOKEN`: keep that token as you would a password.
- **Accounts.** There is no sign-up page, and every account in the database can use the app. Only create accounts for people you trust with your Anthropic bill.
- **Production settings.** Set `APP_ENV=production`, `APP_DEBUG=false` and `APP_URL` to the address you serve it at, and install with `composer install --no-dev`. Outside the `local` environment, Sunshine only answers requests for `APP_URL`'s host (and its subdomains), except at `/up`, the health check, which answers any host so a hosting platform can check it by the server's own address.
- **HTTPS.** Serve the app over HTTPS. Claude's access tokens are sent as bearer tokens on every request.
- **Secrets.** Keep `.env` out of the web root and out of version control.

## Local development

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan db:seed   # creates test@example.com, with a made-up family's scans, plans and visits
(cd browser && npm ci && npx playwright install chromium)
```

Serve the app however you like (`php artisan serve`, Herd, Valet). Then run:

```bash
composer run dev
```

That starts the queue worker, the scheduler and a log tail. It does not start a web server or Vite.

Log in as `test@example.com` with the password `password`.

Run the tests:

```bash
php artisan test --compact
```

Tests never reach the web or the Anthropic API. The agents and the browser are faked.

Sunshine's browser as a service has tests of its own, which start Chromium once and don't reach the web either:

```bash
(cd browser && node --test)
```

## License

See LICENSE.
