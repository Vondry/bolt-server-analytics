# Changelog

All notable changes to this project are documented here. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.5.1] - 2027-01-01

### Changed

- On Symfony 7, the current patch releases of `symfony/http-foundation` and `symfony/lock`
  (`^7.4.28`) are required. Symfony 6.4 requirements are unchanged.

### Development

- Temporarily ignored the two `api-platform/core` advisories (`PKSA-y368-ctxy-f5hd`,
  `PKSA-18x2-3py2-6t3d`) already fixed in 4.3.24 (`api-platform/core#9107`) while their metadata
  still lists `<4.4.13`.
- Development dependencies updated: Bolt Core 6.1.11, PHPUnit 12.5.52, ECS 13.4.2 and Rector 2.9.8.

## [1.5.0] - 2026-12-27

### Upgrading

- On Symfony 6.4, version 6.4.53 of `symfony/routing`, `symfony/security-core` and `symfony/security-http` is required
  (was 6.4.0). If your site has older ones, update with `-W` (`composer update tomvondracek/bolt-request-analytics -W`),
  otherwise Composer keeps the extension at its current version.
- Statistics that are already stored are not changed. If your links may have carried e-mail addresses that are encoded
  twice (see below), look for `%40` in the pages, broken links, searches and campaigns of the Analytics page. "Manage
  statistics" there deletes the last days up to today, or everything; single rows cannot be deleted.
- Visits that wait in the database after a flood are counted first, by the next rollups.

### Security

- E-mail addresses that are percent-encoded more than once (`jan%2540example.com`, as from a redirect or a newsletter
  tool) are removed from paths, search terms, UTM values and the debug dump too.
- Random tokens of 20 or more letters and digits in `utm_campaign` and `utm_source` are stored as `:id`, as in paths.
  They can name a single recipient of a newsletter. Names of campaigns stay as they are, also long ones.
- Only the first 2,048 bytes of a User-Agent are read. The time to classify a longer one grew with the square of its
  length: 0.15 s for 64 KB, on servers that let such a header through.
- Requires versions of `symfony/routing`, `symfony/security-core` and `symfony/security-http` without known
  vulnerabilities, also on Symfony 6.4.

### Changed

- A day with more than 50,000 different values in a table is added up as "(other)" while it is still being counted, not
  only the next day. The totals stay the same.
- The daily cleanup deletes what is older than `privacy.retention_months` first, then adds up flooded days.

### Fixed

- A rollup moves only as many visits into the database as it counts next. Before, with more visits than a rollup can
  count, those it only moved piled up in the database, where `collector.max_spool_mb` does not apply. Now the backlog
  stays in the spool and within that limit, and a rollup under load counts about four times as many visits.
- The cleanup after a flood could take longer than PHP lets a request run (8 s for a day with a million made-up
  addresses). Then it started again with every rollup, and the retention did not run.
- The Sources card reads the pages of the site from the cache once, not for every source.

## [1.4.2] - 2026-12-26

### Changed

- Requires `doctrine/orm` 3.8 (was 3.5) and `knplabs/knp-menu` 3.8 (was 3.1) or newer. If your site
  has older ones, update with `-W`, otherwise Composer keeps the extension at its current version.
- On Symfony 7, the current patch releases of `symfony/http-foundation`, `symfony/intl`,
  `symfony/routing`, `symfony/security-core` and `symfony/security-http` are required.
- The queries no longer use what Doctrine ORM 3.8 deprecates. This needs `symfony/polyfill-php86`,
  which Composer installs.

### Development

- Tested on PHP 8.6 too, also with MySQL, MariaDB and PostgreSQL.
- Development dependencies updated: PHPStan 2.4.1 and ECS 13.3.28.

## [1.4.1] - 2026-12-25

### Security

- `framework.trusted_hosts` works again: the extension asked for the `Host` before Symfony checked it, and requests
  with an untrusted or malformed one were let through instead of refused with a 400.
- The debug dump masks phone numbers and lowercase tokens, like the statistics.

### Changed

- `debug.until` may be at most 31 days ahead. With a later date the dump is off, and the dashboard card and the Analytics
  page say so. They also say while a dump runs. **If you use the dump, check the date.**
- The file of the debug dump is deleted 7 days after its last line, also when the dump is still on.
- Of the missing pages of a day older than 90 days, only the 500 most requested are kept; the others are added up as
  "(other)". A normal site has fewer.

### Fixed

- An invalid config, a database directory that can't be created or a missing PHP extension took down every backend
  page (after Bolt's menu cache had expired). Now only the statistics stop, and the Analytics page says why.
- An environment variable that is not set (`%env(…)%` in `storage.database` or `spool_dir`) is an error that names it.
  Before, the statistics went to a new SQLite file in the project directory. If you find a file named like
  `%env(REQUEST_ANALYTICS_DATABASE_URL)%` there, it holds the visits cron moved into it.
- The daily cleanup stays within the time budget and continues with the next rollup, so it also ends after a flood.
- With several web servers, the cleanup and deleting statistics wait for a rollup of another server.
- The broken links card is faster for long periods.

## [1.4.0] - 2026-12-25

The rules for what counts as a visit were checked against every request of two live sites in 30 days. Expect fewer
page views and visits, and more bots, from the day of the update: on those sites 60 % of the page views were bots.
Numbers from before stay as they are, so comparisons and the "visits dropped" insight show the difference for a while.

If your config file lists `exclude_paths`, add `'/\.well-known/'` and the extensions `json|webmanifest` to it.

### Added

- `refuse_google_prefetch` (off by default) asks Chrome not to load pages from Google's results in advance, so that
  all visits from Google can be counted.
- WEDOS OnLine is listed as a monitoring bot, and Meta's `meta-webindexer`, `meta-externalads` and
  `meta-externalfetcher` as Meta.
- The Seznam browser is recognised. Web views in apps on iOS are listed as WebView, like those on Android.

### Changed

- Files for machines (`.json`, `.webmanifest`, `/.well-known/`) are excluded by default. Scanners ask every site for
  them, and they filled the list of broken links.
- Visits with `fbclid` are counted as `facebook` or `instagram` when the Referer tells which, and `utm_source=ig`,
  `fb` and `twitter` as `instagram`, `facebook` and `x`, like visits with a Referer. Older rows keep their names.
- `localhost`, private hosts and IP addresses are no referring sites.

### Fixed

- Bots counted as visitors: a client that calls itself Safari or Firefox but accepts what only Chromium does, one that
  opens pages without accepting HTML, one with a Referer no browser writes, and programs without a bot-like name
  (`ContactFormFinder/1.0`).
- A tab that a phone loads again by itself is no page view, and no click in the page flow.
- The site's own address with or without `www.` is no referral when `own_hosts` is not set.
- A config file without `exclude_paths` or `search_params` uses the defaults, as documented. Before, nothing was
  excluded and no search was recorded.

## [1.3.0] - 2026-12-24

### Security

- Made-up paths, Referers, search terms and campaigns can't exhaust PHP's memory any more. Before, about 3 000 random
  missing pages a day for a month took down every backend page with the default `memory_limit`.
- The debug dump respects GPC and DNT for every request, not only for page views, and writes only the values of the
  parameters the extension reads.
- Phone numbers and lowercase tokens in paths are not stored.
- One request with a forged Referer no longer creates a broken link insight: it takes several, or two days.
- Requires Twig 3.32.1 or newer, which fixes CVE-2026-156285 to CVE-2026-156288.

### Changed

- The menu item only reads a stored number; the insights are computed after a rollup and on the Analytics page.
- Requires `doctrine/dbal` 4.4 or newer, which the code already needed. If your site has an older one, update with `-W`.
- Site records are loaded in small batches, so big sites stay within PHP's memory.
- The session is released before a report or a rollup runs, so other backend pages don't wait for it.
- On a day with too many different values, the small ones are added up as "(other)" instead of deleted.
- `max_spool_mb` is also checked while a spool file grows.

### Fixed

- Sites below a directory: page flow, titles and links.
- Pages with a number as slug are not listed as never viewed.
- Cards say from which day on they have details, and don't compare with days that are deleted.
- An expired session shows a message instead of an error of the JSON parser.
- Counts of the compared period below `report_threshold_k` are not shown.
- Impossible dates in a damaged spool file are skipped; they could stop every later rollup.
- The bars of the trend chart work with the keyboard.

## [1.2.6] - 2026-12-20

### Development

- Removed the `config.policy` exception for api-platform/core: the security fixes are now also in
  4.3.23, which bolt/core 6.1 allows, so the development install no longer needs it.
- PHPUnit 12 is allowed next to PHPUnit 11: Composer installs 12 on PHP 8.3 and newer, and 11 on
  PHP 8.2.

## [1.2.5] - 2026-12-20

### Changed

- Requires Twig 3.32 or newer (was 3.30). This rules out the Twig versions with the sandbox and
  autoescaping vulnerabilities fixed in 3.31.0 and 3.31.1. If your site has an older Twig,
  update with `-W` (`composer update tomvondracek/bolt-request-analytics -W`), otherwise Composer keeps the extension at its current
  version.
- The minimum Symfony versions are raised: `symfony/cache` 6.4.53 and, on Symfony 7,
  `symfony/lock` 7.4.26.

### Development

- Development dependencies updated: Rector 2.9.7 and ECS 13.3.27.

## [1.2.4] - 2026-12-11

### Development

- Dependencies updated. The runtime requirements are unchanged; for development, PHPStan 2.4.0,
  phpstan-deprecation-rules 2.0.7, phpstan-phpunit 2.1.11, phpstan-strict-rules 2.1.3,
  Rector 2.9.4, ECS 13.3.25 and extension-installer 1.4.4.
- Composer 2.11 no longer installs bolt/core 6.1.10 for development: the api-platform/core
  versions it allows have security advisories, and the fix (4.4.11) needs Symfony 7.4.
  `config.policy` lets the development install use them until bolt/core allows the fix;
  `composer audit` still reports them. Sites that install the extension are not affected.

## [1.2.3] - 2026-11-23

### Development

- `support` and `funding` in `composer.json`.

## [1.2.2] - 2026-11-22

### Development

- Dependencies updated. The runtime requirements are unchanged; for development, PHPStan 2.3.7,
  phpstan-phpunit 2.1.2, phpstan-strict-rules 2.1.1 and Rector 2.8.5.
- ECS, PHPStan, PHPUnit and Rector use the same configuration as the other extensions.
- GitHub Actions are pinned to commit SHAs.
- `.gitattributes` lists only files that exist in the repository. The Composer package is
  unchanged.

## [1.2.1] - 2026-11-21

### Changed

- Dependencies updated. The runtime requirements are unchanged; for
  development, ECS 13.3.23.
- Dependabot proposes updates to the Composer dependencies and GitHub Actions
  once a month.

## [1.2.0] - 2026-11-21

### Added

- Debug dump (`debug.dump`, `debug.until`, `debug.max_mb`): each request of the
  site is appended to `var/log/request-analytics-debug.ndjson` with the
  headers the extension reads, its URL and what was decided (counted as what,
  or why not), also with `APP_ENV=dev`. No cookies, IP addresses or secrets of
  the URL; ends by itself, and the file is deleted 7 days after its last line.

## [1.1.0] - 2026-11-21

### Added

- Rollups without cron: a visit starts one at most every
  `aggregation.visit_interval_minutes` (60; 0 = never), once its page has been
  sent (PHP-FPM, LiteSpeed, FrankenPHP). Not with `trigger: cron`.
- The rollup URL for a hosting whose cron can only call a URL (WEDOS):
  `aggregation.rollup_url` (off by default) with `aggregation.rollup_token`, a
  secret of 32+ characters. Without the token the request goes on as if the
  URL were not there.
- `privacy.raw_max_days` (0 = off): visits that wait longer than that in the
  spool for the rollup are deleted unread, and that is logged. A spool line
  describes one request.
- Bot detection: requests signed by their agent (`Signature-Agent`,
  `Signature-Input`; Web Bot Auth), by operator where it is known; Chromium whose
  Client Hints name `HeadlessChrome`, whatever its User-Agent; Firefox 90+ and
  Safari 16.4+ User-Agents sent without fetch metadata and languages.
- A day with more than 20 000 rows in a table of values that visitors send
  (pages, sources, page flow, search terms, aliases, broken links) keeps only
  the values seen `report_threshold_k` times or more: a flood of made-up values
  cannot fill the database, nor push out the site's own. Daily totals stay
  exact.
- `SECURITY.md`: how to report a vulnerability.

### Changed

- `utm_campaign` and `utm_source` are stored without e-mail addresses and phone
  numbers (redacted), and with ids (5+ digits, UUIDs, hashes) as `:id`, as in
  paths. Newsletter tools put them there per recipient.
- The User-Agent is classified in each process only; `collector.ua_cache` no
  longer does anything (it is still accepted). APCu filled up with every
  made-up User-Agent a client sent, for a day.

### Fixed

- The Analytics menu item, page and dashboard card were gone, with nothing to
  say why, whenever the admin session was restored from the "remember me"
  cookie: a full login was required. Now a login is enough, as for the rest
  of Bolt's backend; the roles of `access.view` and `access.delete` still
  decide.
- Phones of the brand Cubot were counted as bots.
- A spool line cut short (a full disk) no longer spoils the next one.

## [1.0.0] - 2026-11-15

### Added

- Collection after the response (`kernel.terminate`) from the HTTP request only:
  page views, 404s with where the link was, bots by purpose and operator, domain
  aliases and QR-code markers. One line appended to an hourly spool file per hit,
  no database connection, no cookies, identifiers or IP addresses.
- Rollup of the spool into daily aggregate tables in a database of the
  statistics' own: a SQLite file by default, or MySQL / MariaDB / PostgreSQL.
  Runs within a time budget when an administrator opens the dashboard, or from
  cron (`request-analytics:rollup`); never counts a line twice, also with
  several web servers.
- Dashboard card and an Analytics page: headline, trend with comparison,
  devices, browsers and operating systems, hours by weekday, pages with their
  languages and page flow, sources, campaigns, aliases, broken links, site
  search and bots, for 7 days up to 3 years.
- Insights: findings worth acting on, each with its likely cause and a next
  step; a warning on the menu item while several ask for a fix.
- Deleting the statistics of the last days, or all of them.
- `request-analytics:install` to create or update the tables, with `--vacuum`
  to compact the SQLite file.
- Access by roles (`access.view`, `access.delete`), CSRF and same-origin checks
  on every endpoint, security headers on every response.
- Privacy: GPC and DNT honoured, values below `report_threshold_k` only as
  counts, `retention_months` for the detailed aggregates.
- `collector.max_spool_mb`, so the spool never fills the disk.
- Translations into every language of Bolt's backend, plus Portuguese and
  Romanian.

[Unreleased]: https://github.com/Vondry/bolt-server-analytics/compare/v1.5.1...HEAD
[1.5.1]: https://github.com/Vondry/bolt-server-analytics/compare/v1.5.0...v1.5.1
[1.5.0]: https://github.com/Vondry/bolt-server-analytics/compare/v1.4.2...v1.5.0
[1.4.2]: https://github.com/Vondry/bolt-server-analytics/compare/v1.4.1...v1.4.2
[1.4.1]: https://github.com/Vondry/bolt-server-analytics/compare/v1.4.0...v1.4.1
[1.4.0]: https://github.com/Vondry/bolt-server-analytics/compare/v1.3.0...v1.4.0
[1.3.0]: https://github.com/Vondry/bolt-server-analytics/compare/v1.2.6...v1.3.0
[1.2.6]: https://github.com/Vondry/bolt-server-analytics/compare/v1.2.5...v1.2.6
[1.2.5]: https://github.com/Vondry/bolt-server-analytics/compare/v1.2.4...v1.2.5
[1.2.4]: https://github.com/Vondry/bolt-server-analytics/compare/v1.2.3...v1.2.4
[1.2.3]: https://github.com/Vondry/bolt-server-analytics/compare/v1.2.2...v1.2.3
[1.2.2]: https://github.com/Vondry/bolt-server-analytics/compare/v1.2.1...v1.2.2
[1.2.1]: https://github.com/Vondry/bolt-server-analytics/compare/v1.2.0...v1.2.1
[1.2.0]: https://github.com/Vondry/bolt-server-analytics/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/Vondry/bolt-server-analytics/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/Vondry/bolt-server-analytics/releases/tag/v1.0.0
