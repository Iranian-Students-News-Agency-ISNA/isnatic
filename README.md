# Isnatic (ایسناتیک)

A Telegram news assistant for [ISNA](https://www.isna.ir) (Iranian Students' News
Agency). Users pick the news services and sub-services they care about, and can
add keyword-based **topic alerts**; the bot delivers matching ISNA stories to
their chat shortly after publication.

Live bot: [@Isnanewsbot](https://t.me/Isnanewsbot)

> The bot's user-facing text is in Persian. Code, comments and documentation are
> in English.

## Features

- **Services and sub-services** — choose from ISNA's eight top-level services
  (science, politics, culture, economy, society, world, sports, provinces) and,
  optionally, narrow each one down to specific sub-services.
- **Topic alerts** — watch any words (e.g. "dollar", "AI"); a story matches when
  its title or summary contains *any* or *all* of them. Alerts work across all
  services, and each delivered message states which word triggered it.
- **Guided onboarding** — step-by-step setup with contextual help on every screen.
- **Single-panel UI** — one inline-keyboard message that is edited in place.
- **Admin dashboard** — users, onboarding funnel, popular services/topics, news
  throughput and cron health (`admin.php`).
- **No database** — everything is stored in small JSON files, guarded by `flock`.

## How it works

```
 ISNA RSS ──► cron_fetch.php ──► data/news.json ─┐
 (8 feeds)       │  dedupe via data/guids.json    │ match services / topics
                 ▼                                ▼
          sendNewsToUsers() ───────────────► Telegram Bot API ──► users

 Telegram ──webhook──► index.php ──► data/users.json  (preferences)
```

| File | Role |
| --- | --- |
| `index.php` | Webhook: handles messages and inline-button callbacks. |
| `functions.php` | Shared library: Telegram client, JSON storage, panels, topic matching. |
| `cron_fetch.php` | Polls the RSS feeds, de-duplicates and delivers new items. |
| `cron_clear.php` | Daily cleanup of `news.json` (keeps `guids.json`). |
| `admin.php` | Admin dashboard and JSON API. |
| `config.example.php` | Configuration template, including the news service catalogue. |
| `data/` | Runtime storage (git-ignored, web access denied). |

## Requirements

- PHP 7.4+ with the `curl`, `json`, `mbstring` and `simplexml` extensions
- A web server reachable over **HTTPS** (Telegram webhooks require it)
- The ability to schedule cron jobs
- A bot token from [@BotFather](https://t.me/BotFather)

## Installation

1. **Upload** the project to your host.
2. **Configure:** copy `config.example.php` to `config.php` and set `BOT_TOKEN`.
3. **Permissions:** make `data/` writable by the web server and cron user.
   Keep `data/.htaccess` in place (Apache). On nginx, deny access to `/data/`
   in the server config instead.
4. **Register the webhook** (once):

   ```
   https://api.telegram.org/bot<TOKEN>/setWebhook?url=https://your-domain.example/path/index.php
   ```

5. **Schedule the jobs:**

   ```cron
   # Fetch and deliver new items — every 5 minutes
   */5 * * * * php /path/to/isnatic/cron_fetch.php >> /path/to/isnatic/data/cron.log 2>&1

   # Clear the news cache — daily at midnight
   0 0 * * * php /path/to/isnatic/cron_clear.php >> /path/to/isnatic/data/cron.log 2>&1
   ```

6. Send `/start` to your bot.

## Customisation

- **News services:** edit the `$SERVICES` catalogue in `config.php`. Sub-service
  selections are stored by index, so only ever *append* new entries.
- **Social links:** edit the `$SOCIALS` list in `functions.php`.
- **Limits:** `MAX_TOPICS` and `MAX_TOPIC_WORDS` in `functions.php`.

## Security and privacy

- `config.php` (bot token) and everything in `data/` are git-ignored. **Never
  commit them.** If a token is ever exposed, revoke it with `/revoke` in
  @BotFather.
- User records contain Telegram chat ids, usernames and preferences. Keep
  `data/` private and back it up like any other personal data.
- **The admin dashboard is open by default.** Anyone with the URL can see user
  names and ids. Before exposing it, set `ADMIN_PASSWORD_HASH` in `admin.php`,
  protect the file with web-server authentication, or remove it.
- Webhook authenticity: consider setting a `secret_token` in `setWebhook` and
  verifying the `X-Telegram-Bot-Api-Secret-Token` header.

## Data files

| File | Content |
| --- | --- |
| `data/users.json` | Per-user state: preferences, onboarding stage, topic alerts. |
| `data/news.json` | Items fetched today (cleared daily). |
| `data/guids.json` | Seen-item registry (7-day retention) preventing duplicates. |
| `data/cron.log` | Cron output, read by the dashboard. |

## License

[MIT](LICENSE)
