# WordPress Cron

Runs WP-Cron from an outside scheduler such as cron-job.org. The WordPress counterpart of
the sync module's `/sync-cron/{key}`.

`GET /cron-runner/{key}` answers in milliseconds with a 202 and starts
`wp cron event run --due-now` as a detached (`setsid`) process. The request holds no PHP
worker, and the run isn't a child of the host's cron runner.

**Why:** Pantheon runs cron hourly, only on live, and kills a long run without logging it.
Point a scheduler at this URL every 5 minutes and cron runs on time, on any environment the
scheduler can reach. Work that takes minutes should still be split into slices that each
fit the host's limit: this sets the pace, it doesn't lift the limit.

## Setup

1. `composer require augustash/wordpress-cron` and activate the plugin.
2. Set a key, at least 32 random characters (`openssl rand -hex 24`):
   - Pantheon: `terminus secret:site:set <site> cron_runner_key <key> --type=runtime --scope=web,user`.
     An environment-specific key (`<site>.<env>`) needs the site-wide one to exist first.
   - Elsewhere: `define( 'CRON_RUNNER_KEY', '<key>' );` in wp-config.
   - Or the `cron_runner_key` filter, added in an mu-plugin or wp-config (the plugin reads the
     key as it loads, before other plugins and the theme).
3. Schedule `https://<primary domain>/cron-runner/<key>` every 5 minutes. Use the primary
   domain, since a redirect may not be followed.
4. Set `DISABLE_WP_CRON` so page views stop spawning `wp-cron.php`.

## Responses

| Status | Body | Meaning |
|---|---|---|
| 202 | `started` | A run started. |
| 202 | `running` | The last run hasn't finished (lock `cron_runner_lock`, 10-minute TTL). |
| 404 | | Wrong key, or no key configured. |
| 500 | `no wp-cli` | WP-CLI wasn't found on the server. |

The last run's output is in `wp-content/uploads/private/cron-runner.log`, ending in
`exit <code> <time>` when it finished. Keep `uploads/private` out of public reach (Pantheon
already does).

## Requirements

WP-CLI and `setsid` on the server, and `exec`/`shell_exec` allowed in PHP. Pantheon has
all three.
