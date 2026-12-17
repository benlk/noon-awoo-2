# Noon Awoo 2

A PHP cronjob that posts text messages to Bluesky based on Recurrence Rules, using [potibm/phluesky](https://github.com/potibm/phluesky).

This replaces [an earlier attempt](https://github.com/benlk/noon-awoo) at simple Bluesky posting, which failed because GitHub's cron actions are not reliably scheduled. Unlike that script, this script does require you to have an environment running PHP and `cron` somewhere, like a cheap VPS or shared host.

## Setup

### Dependencies

- PHP needs the Intl, JSON, PDO, and PDO SQLite extensions.
- `composer` required for deployment and development, but not for runtime.
- `php` > 8.3
- `cron`
- (optional) `rsync` if you're using `deploy.bash`

Most of that will get caught when you run `composer install`.

### Installation and configuration.

#### Local installation

1. Clone this repo
2. Proceed to the configuration steps below

#### Server-side deployments

This repository comes with a handy rsync-based deployment script: `deploy.bash`

1. Clone this repo
2. Create a file `.deploy.env` with the contents `DEPLOY_DESTINATION='user@example.com:/path/to/noon-awoo/` and permissions `chmod 600`. Run `bash -n .deploy.env` to make sure that it contains no syntax errors.
3. Run `deploy.bash`. This will create a temporary staging directory containing the files in `.deploy_includes`, excluding any local secrets or configuration files.
2. Proceed to the configuration steps below

#### Configuration

In the environment where you'll be running this:

```bash
composer install
cp config/messages.json.example config/messages.json
(umask 077; cp .env.example .env)
chmod 600 .env
chmod 700 data
```

Replace the placeholders in `.env` with a Bluesky handle and app password, and make sure its permissions are set to only `u+rw`. This is a security measure so that other people can't read your .env file. If you're running backups, exclude this from backups, or limit access to backups.

If an existing `.env` file was exposed, rotate the app password.

SQLite state and cache files are stored under `data/` by default, though this can be changed in your `.env` file. Ensure this directory is owned by the account cron runs under, because it may contain secrets. The cache contains Bluesky session tokens, so its directory must be private. If `data/cache` already exists, make sure it is owned by the cron account and run `chmod 700 data/cache`. The script will refuse to run with a cache directory that has `group` or `other` permissions.

### Security reminders

> [!CAUTION]
> Limit access to secrets and log files to just the cron user.
> Do not put this software in a directory accessible from the Internet.

- `.env` should have `600` permissions
- `data/` (or your configured directory) should have `700` permissions on the directory and `600` permissions on its contents

Generally restrict access control lists and access to backups. Keep the project and its files outside any public web root.

## Scheduling and failures

Each message in `config/messages.json` has:

- an `id`, used for logging which messages run when
- a `text`, which is the content of the message and can contain URLs and hashtags
- `enabled`: boolean for whether this message is enabled, in case you want to keep something your config but not run it
- an IANA `timezone`, like `America/New_York`
- a `recurrence` object:
	- an ISO 8601 `dtstart`:
		- The date is the first date this will occur.
		- The time affects all occurrence. For example, `"dtstart": "2027-03-24T09:50:00"` will always occur at 9:50 a.m. in the event's time zone.
	- one or more [RRULE](https://www.icalendar.org/iCalendar-RFC-5545/3-8-5-3-recurrence-rule.html)s. Examples:
		- "FREQ=WEEKLY;BYDAY=WE"
	- (optional) an array of `rdates` for specific dates and times when this event will be called, even if they don't match an RRULE
	- (optional) an array of `exdates` for dates and times to _not_ run this event, overriding the RRULE.

Date-times without a `Z` suffix use the message's `timezone`.

This script is written on the assumption that `cron` runs no more frequently than on the minute mark of the clock. Recurrence rules specifying `FREQ=SECONDLY` and nonzero `BYSECOND` values are rejected. If the configuration is invalid, then the message is not posted.

If your `cron` is late, or was skipped for some reason, or there was an error posting a previous message, then nothing will happen. The script does not post catch-up messages that were missed during downtime.

If the the script receives an HTTP 429 response, it will retry up to three times during the same run.

Posting errors and interrupted in-progress attempts are not retried automatically because the post may already exist. Check the Bluesky account and the SQLite occurrence record in `data/` before manually reconciling such an outcome. Or just let it keep running.

To check the SQLite occurrence record, you can use `sqlite3` or your other preferred database tool:

```
$ sqlite3 -readonly data/state.sqlite
SQLite version 3.54.1 2026-10-16 14:45:20
Enter ".help" for usage hints.
SQLite-3.54 state.sqlite-> .tables
SQLite-3.54 state.sqlite-> .schema occurrences
SQLite-3.54 state.sqlite-> .headers on
SQLite-3.54 state.sqlite-> .mode column
SQLite-3.54 state.sqlite-> SELECT * FROM occurrences ORDER BY occurrence DESC;

SQLite-3.54 state.sqlite-> .quit
```

Status column values:

- `in-progress`: this occurrence was claimed for posting
- `success`: message posted successfully
- `failed`: this attempt was probably rate-limited; it is eligible for retry
- `terminal-failure`: not retried automatically

Logs in `data/post-messages.log` will include:

- Script runs
- Message posting events. If there is an exception, this will include the error message &mdash; but not the full stringification of the exception, as that might contain secrets.

## Composer Commands

```bash
composer run lint
composer run analyze
composer run test
composer run check
composer run dry-run -- --dry-run
composer run dry-run -- --run-at=2026-01-14T12:00:00-05:00 --dry-run
```

Q: Why isn't there a `composer run awoo` command?
A: Because my target environment doesn't have `composer`.

## Cron

The easiest setup method is to run this script once per minute. In this example, replace the example path with the absolute path to your installation:

```cron
* * * * * /bin/bash /path/to/noon-awoo/awoo.bash
```

Cron triggers this script, but doesn't determine if something gets posted. The RRULEs in `config/messages.json` determine whether their messages are due to be posted at the time the cronjob runs.

The wrapper captures standard output and errors in `data/cron.log`. The scheduler's structured log defaults to `data/post-messages.log`; `LOG_FILE` can override that location. Ensure PHP is available on cron's `PATH`.

> [!TIP]
> If you know that your messages will only be output at certain times, you can set up your cron job to run only then by using a more-specific crontab. [Crontab Guru](https://crontab.guru/) and similar tools can help you make a good crontab.

> [!WARNING]
> If you set your cron to only run at certain times, double-check your crontab when creating new events. You want to make sure that the script will be executed at the event datetime!

## Example configuration

This configuration runs a weekly post at noon on Wednesday, and then a specific callout for a statewide tornado drill at 9:50 a.m. on a specific Wednesday in March:

<details><summary>Crontab</summary>

```
0 * * * * pushd /srv/noon-awoo && /usr/bin/env bash awoo.bash
50 * * 3 3 pushd /srv/noon-awoo && /usr/bin/env bash awoo.bash
```

</details>

<details><summary>`messages.json`</summary>

```json
{
  "messages": [
    {
      "id": "wednesday-noon",
      "text": "Awoo!",
      "enabled": true,
      "timezone": "America/New_York",
      "recurrence": {
        "dtstart": "2026-01-07T12:00:00",
        "rrules": [
          "FREQ=WEEKLY;BYDAY=WE"
        ],
        "rdates": [],
        "exdates": []
      }
    },
    {
      "id": "march-27-2027-test",
      "text": "Test post https://weathersafety.ohio.gov/weather-safety/awareness-campaigns/severe-weather-awareness-month",
      "enabled": true,
      "timezone": "America/New_York",
      "recurrence": {
        "dtstart": "2027-03-27T09:50:00",
        "rrules": [
          "FREQ=DAILY;COUNT=1"
        ],
        "rdates": [],
        "exdates": []
      }
    }
  ]
}
```

</details>

## AI Usage

This was independently implementable by hand. However, AI usage facilitated additional flexibility in the following ways:

1. Instead of using a plain cronjob script, Copilot made it waaaaay easier to implement the feature-added goal of RRULE-based scheduling of posts.
2. The tests were entirely Copilot's implementation.
3. This is not a WordPress project, but I'm using WordPress-style PHP formatting. The `phpcs.xml` file is based on some rules that I had on other projects, but contains some added fixes where Copilot saved time by defining new rules.

Given the heavy use of AI, and the lack of real creative expression in the code aspects of this project, I'm releasing it into the public domain under [CC0](./LICENSE.txt). Take, and eat. This is my software, given unto you.
