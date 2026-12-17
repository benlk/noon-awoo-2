# Noon Awoo 2

A PHP cronjob that posts messages to Bluesky based on Recurrence Rules.

This replaces [an earlier attempt](https://github.com/benlk/noon-awoo) at simple Bluesky posting, which failed because GitHub's cron actions are not reliably scheduled. Unlike that script, this script does require you to have an environment running PHP and `cron` somewhere, like a cheap VPS or shared host.

## Setup

### Dependencies

- PHP needs the Intl, JSON, PDO, and PDO SQLite extensions.
- `composer`
- `php` > 8.3

Most of that will get caught when you run `composer install`.

### Installation

First, clone this repository someplace that doesn't have a public web presence.

```bash
composer install
cp config/messages.json.example config/messages.json
(umask 077; cp .env.example .env)
chmod 600 .env
chmod 700 data
```

Replace the placeholders in `.env` with a Bluesky handle and app password, and make sure its permissions are set to only `u+rw`. This is a security measure so that other people can't read your .env file. If you're running backups, exclude this from backups, or limit access to backups.

If an existing `.env` file was exposed, rotate the app password.

SQLite state and cache files are stored under `data/` by default. Ensure `data/` is owned by the account running cron, because it may contain secrets. The cache contains Bluesky session tokens, so its directory must be private to the service account, including when `CACHE_DIR` already exists. If `data/cache` already exists, make sure it is owned by the cron account and run `chmod 700 data/cache`. The script will reject a cache directory with group or other permission bits.

### Security reminders

- `.env` should have `600` permissions
- `data/` should have `700` permissions on the directory and `600` permissions on its contents

Generally restrict access control lists and backups, and keep the project and its files outside any public web root.

## Scheduling and failures

Each message in `config/messages.json` has:
- an IANA `timezone`
- an ISO 8601 `dtstart`
- one or more [RRULE](https://www.icalendar.org/iCalendar-RFC-5545/3-8-5-3-recurrence-rule.html)s.
- (optional) an array of `rdates`
- (optional) an array of `exdates`

Date-times without a `Z` suffix use the message's timezone.

This script is written on the assumption that `cron` runs no more frequently than on the minute mark of the clock. Secondly rules and nonzero `BYSECOND` values are rejected. If the configuration is invalid, then the message is not posted.

If your `cron` is late, or was skipped for some reason, or there was an error posting a previous message, then nothing will happen. The script does not post catch-up messages that were missed during downtime.

If the the script receives an HTTP 429 response, it will retry up to three times during the same run.

Other posting errors and interrupted in-progress attempts are not retried automatically because the post may already exist. Check the Bluesky account and the SQLite occurrence record in `data/` before manually reconciling such an outcome. Or just let it keep running.

Logs in `data/post-messages.log` will include the issue, but not the text of the exception, as that might contain secrets.

## Commands

```bash
composer run lint
composer run analyze
composer run test
composer run check
composer run dry-run -- --dry-run
composer run dry-run -- --run-at=2026-01-14T12:00:00-05:00 --dry-run
```

## Cron

Run once per minute:

```cron
* * * * * cd /srv/noon-awoo && /usr/bin/php bin/post-messages.php >> /var/log/noon-awoo.log 2>&1
```

Cron triggers this script, but doesn't determine if something gets posted. The RRULE in `config/messages.json` decides whether a message is due to be posted.

If you know that your messages will only be output at certain times, you can set up your cron job to run then.

## AI Usage

This was independently implementable by hand. However, AI usage facilitated additional flexibility in the following ways:

1. Instead of using a plain cronjob script, Copilot made it waaaaay easier to implement the feature-added goal of RRULE-based scheduling of posts.
2. The tests were entirely Copilot's implementation.
3. This is not a WordPress project, but I'm using WordPress-style PHP formatting. The `phpcs.xml` file is based on some rules that I had on other projects, but contains some added fixes where Copilot saved time by defining new rules.

Given the heavy use of AI, and the lack of real creative expression in the code aspects of this project, I'm releasing it into the public domain under [CC0](./LICENSE.txt). Take, and eat.
