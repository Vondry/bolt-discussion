# Changelog

All notable changes to this project are documented here. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.3.1] - 2027-01-01

### Changed

- On Symfony 7, `symfony/lock` `^7.4.28` is required. Symfony 6.4 requirements are unchanged.

### Development

- Added a 3-day release age cooldown for npm (`.npmrc`: `min-release-age=3`) and Dependabot
  (`cooldown.default-days: 3`) to reduce supply-chain risk.
- Temporarily ignored the two `api-platform/core` advisories (`PKSA-y368-ctxy-f5hd`,
  `PKSA-18x2-3py2-6t3d`) already fixed in 4.3.24 (`api-platform/core#9107`) while their metadata
  still lists `<4.4.13`.
- Development dependencies updated: Bolt Core 6.1.11, PHPUnit 12.5.52, ECS 13.4.2, Rector 2.9.8 and
  `webpack` 5.114.5.

## [2.3.0] - 2026-12-27

### Upgrade notes

- **Run `bin/console cache:clear`** (needed after every update). It also removes the files with
  hashed IP addresses that 2.2 left in `var/cache/<env>/bolt-discussion`.
- **On MySQL, run `bin/console bolt-discussion:purge` again.** Until now it stopped there with an SQL
  error, before it removed the other deleted comments and the IP hashes.
- Reactions need the signature of the discussion, like comments since 2.2. Pages have it with the
  shipped template and with a theme's copy of it, and in older pages from a cache the new script adds
  it. Only where a browser still runs the old script on an old page (a tab that was open during the
  update), reactions do nothing until the page is loaded again. A client of your own has to add the
  `sig` of the list URL, or needs `require_signed_reference: false`.
- Logged-in users who are not editors post under the display name of their account and lose the
  "staff" badge, also on older comments (`authenticated` is `false` for them in the API). A theme
  with its own copy of `mount.html.twig` may still show them the name field; what they type there is
  ignored. To hide it, use `{% if not isLoggedIn %}` as in the shipped template, and add
  `data-logged-in`.
- `per_page` of the API can't be larger than `page_size` any more. Clients that asked for more get
  smaller pages; `hasMore` and `nextBefore` lead to the rest as before.

### Security

- `bolt-discussion:purge` works on MySQL.
- Texts, names and ids that are far too long are refused or cut before their spaces are trimmed. On
  PHP 8.2 and 8.3 without PCRE's JIT, a request of 40 KB could keep PHP busy for 10 seconds.
- The limits leave no files with hashed IP addresses behind.
- The limits also work when the server knows no address of the visitor, for example with nginx on a
  unix socket. All such visitors share one limit, and a warning is logged.
- With an account that may not moderate, nobody can write under the name of somebody else with a
  "staff" badge. Moderators see the user name of the account.
- Reactions to comments that the visitor can't see are refused.
- A page that shows a visitor's own reactions is `Cache-Control: private`, so a shared cache doesn't
  show it to others.
- README: `closed: true` can't refuse comments when `require_signed_reference` is `false`.

### Changed

- A page shares about 60 replies among its comments (3 to 20 each) instead of loading 20 for every
  one. A busy page has a third of its former size.
- Fewer database queries: their number no longer grows with the popular comments of a page, nor with
  the replies of a comment that is deleted, approved or marked as spam.
- Admin: a thread shows the latest 20 replies of each comment, with a link to a page with all.

### Development

- CI has a job with MySQL. There and on MariaDB, the tests of the purge command, of paged replies and
  of moderation run too, not only the one of the emoji.

## [2.2.1] - 2026-12-26

### Changed

- On Symfony 6, `symfony/rate-limiter` 6.4.51 or newer is required.

### Development

- Tested on PHP 8.6 too.
- Development dependencies updated: PHPStan 2.4.1 and ECS 13.3.28.
- Build tools updated: Sass 2.3, webpack 5.114.4 and webpack-cli 7.3.4. The built files are
  unchanged.

## [2.2.0] - 2026-12-24

### Upgrade notes

- **Create and run a migration** (`bin/console doctrine:migrations:diff`, then `migrate`): there is
  a new index for polling, and on MySQL and MariaDB the emoji column gets the collation
  `utf8mb4_bin`.
- If `cache:clear` fails with a `TypeError` in the `prod` environment, delete `var/cache/prod` and run
  it again: the old compiled container doesn't fit the new classes.
- **Clear page caches** (reverse proxy, CDN). The page now holds a signed API URL; with HTML from
  before the update, posting and polling are refused until the page is loaded again.
- The API answers only for discussions that a template prints. If you call it with your own code,
  set `require_signed_reference: false`.
- `bin/console bolt-discussion:purge` removes the deleted comments and hashed IP addresses that
  older versions kept in the database.
- A theme with its own copy of `bolt-discussion/mount.html.twig` keeps working. Compare it with the
  shipped template for the labels, roles and the `closed` option. `csrfToken` is now empty for
  anonymous visitors, and `replyCount` may be higher than the number of printed replies.

### Security

- A comment sent as a form post with text that is not valid UTF-8 is refused. On SQLite such a
  comment was stored, and every page and API answer with it then failed with status 500. Comments
  that are already stored no longer break the page.
- The public API no longer serves or stores comments for invented or guessed references.
- The limits per address can't be passed any more by parallel requests, by changing the address
  within one IPv6 network, or by switching a reaction on and off. A refused request gets status 429
  with `Retry-After` (was 422).
- Deleting a comment removes it from the database, with its replies and reactions. Before, only its
  status changed. IP addresses are not stored any more, not even as a hash.
- A broken `spam_regex` or an unknown `moderation` value no longer publishes comments: they wait
  for approval, and a warning is logged. `Queue` counts as `queue`. The regex also checks the name.
- Reading a page sets no cookie. The visitor id comes with the first reaction, and the second id in
  localStorage is gone.
- The API answers with status 503 while Bolt's maintenance mode is on.
- Requires Twig 3.32.1 or newer, which fixes CVE-2026-156285 to CVE-2026-156288. The extension
  doesn't use the affected features. If your site has an older Twig, update with `-W`
  (`composer update tomvondracek/bolt-discussion -W`), otherwise Composer keeps the extension at
  its current version.

### Added

- `discussion(reference, { closed: true })` shows the comments without forms and refuses new ones.
- Admin: all comments that wait for approval on one screen, pages for long lists, and "Not spam"
  for comments that were marked as spam by mistake.
- "Show more replies": a page loads the first 20 replies of each comment.
- Setting `require_signed_reference` and the command `bolt-discussion:purge`.

### Changed

- Pages with a discussion start no session for anonymous visitors, so they can be cached.
- Polls pause in hidden tabs, never overlap, and get rarer while the server fails.
  `poll_interval` has a lower limit of 2000 ms.
- `discussion.js` is 24 KB instead of 97 KB: the polyfills were for browsers that never run it.
- The assets have a version in their URL and are cached for a year; other requests for them can be
  answered with status 304.
- Fewer database queries: the number no longer grows with the number of authors on a page.
- The default colours have enough contrast for WCAG 2.1 AA. Fields have names for screen readers,
  errors and new comments are announced, and the reaction picker works with the keyboard.
- `discussion()` and `discussion_count()` throw an exception for a reference that the API can't
  serve while `kernel.debug` is on. In production they log an error and print nothing; before,
  the widget looked normal and every request of it failed.

### Fixed

- A reply that is being written, an open reaction picker and the keyboard focus survive polls and
  reactions. Before, the reply was deleted without a message.
- Different emoji are different reactions on MySQL and MariaDB with the collations
  `utf8mb4_general_ci` and `utf8mb4_unicode_ci`. Reactions that were already mixed up can't be
  repaired.
- Comments that others posted just before your own appear without a reload, and so do comments
  that are approved after newer ones.
- With `moderation: queue`, authors keep seeing their own comment while it waits for approval.
- `discussion_count()` and polls leave out replies whose comment was marked as spam.
- Error messages of the API use the language of the page.
- The visitor is forgotten between requests in worker mode (FrankenPHP, RoadRunner, Swoole).
- The CSS and JavaScript are also added when a theme gives the root element more classes, and only
  once when an inline script contains `</head>` or `</body>`.
- Relative times from the first page view on, for locales such as `pt_BR` too. Initials, avatar
  colours and the order of reactions no longer change after the first poll.
- README: the installation has no build step; the released package contains the built files.

### Development

- The widget is a module of its own (`assets/discussion-widget.mjs`) with tests in jsdom. The PHP
  integration tests run the real services on SQLite, and on MariaDB in CI.
- CI fails when `public/build/` doesn't match `assets/`, and when PHPUnit reports notices.
- `npm audit` is clean again: `overrides` raise four packages that only Encore's error output uses.
- The columns `author_email` and `ip_hash` are unused; they will be removed in 3.0.

## [2.1.9] - 2026-12-20

### Development

- Removed the `config.policy` exception for api-platform/core: the security fixes are now also in
  4.3.23, which bolt/core 6.1 allows, so the development install no longer needs it.
- PHPUnit 12 is allowed next to PHPUnit 11: Composer installs 12 on PHP 8.3 and newer, and 11 on
  PHP 8.2.

## [2.1.8] - 2026-12-20

### Changed

- Requires Twig 3.32 or newer (was 3.30). This rules out the Twig versions with the sandbox and
  autoescaping vulnerabilities fixed in 3.31.0 and 3.31.1. If your site has an older Twig,
  update with `-W` (`composer update tomvondracek/bolt-discussion -W`), otherwise Composer keeps the extension at its current
  version.
- `public/build/discussion.js` is rebuilt with core-js 3.52, whose newer `URL` and
  `URLSearchParams` polyfills fix parsing bugs in older browsers. The widget's source and styles
  are unchanged.

### Development

- Development dependencies updated: Rector 2.9.7 and ECS 13.3.27.
- Asset build tools updated: Babel 8.1.9, webpack 5.114.1 and sass-loader 17.2.

## [2.1.7] - 2026-12-11

### Development

- Dependencies updated. The runtime requirements are unchanged; for development, PHPStan 2.4.0,
  phpstan-deprecation-rules 2.0.7, phpstan-phpunit 2.1.11, phpstan-strict-rules 2.1.3,
  Rector 2.9.4, ECS 13.3.25 and extension-installer 1.4.4.
- Rector skips `DoctrineQueryBuilderSortDirectionRector`: the `\SortDirection` enum it writes
  comes from `symfony/polyfill-php86`, which only doctrine/orm 3.7+ requires, and Bolt allows
  doctrine/orm ^3.5. The sort directions stay strings.
- Asset build tools updated: Babel 8.1.5, Sass 1.109 and webpack-cli 7.3.3. The built files in
  `public/build/` are byte-identical to 2.1.6.
- Composer 2.11 no longer installs bolt/core 6.1.10 for development: the api-platform/core
  versions it allows have security advisories, and the fix (4.4.11) needs Symfony 7.4.
  `config.policy` lets the development install use them until bolt/core allows the fix;
  `composer audit` still reports them. Sites that install the extension are not affected.

## [2.1.6] - 2026-11-23

### Development

- CI uses the same workflows as the other extensions: PHPStan once per PHP
  version, ECS, `composer validate`, `composer audit` and actionlint once, a
  syntax check on PHP 8.2 to 8.5 and at least 95 % line coverage; newer pushes
  cancel older runs.
- `SECURITY.md`, `.editorconfig`, and `keywords`, `support` and `funding` in
  `composer.json`.

## [2.1.5] - 2026-11-22

### Changed

- The Composer package leaves out the tests, CI and tool configuration (`.gitattributes` with
  `export-ignore`), as well as the Encore sources in `assets/`. The built files in `public/` still ship.

### Fixed

- Composer no longer installs the extension next to a `bolt/core` outside 6.x
  (`conflict: <6.0 || >=7.0`), like the other extensions.
- `DiscussionApiController` calls the `ExtensionController` constructor, so its Bolt
  configuration is set.

### Development

- PHPStan also analyses the tests, with `phpstan-strict-rules` and `phpstan-phpunit`; ECS and
  Rector check the tests too, and PHPUnit runs in random order and fails on warnings, notices
  and deprecations.
- Dependencies updated. The runtime requirements are unchanged; for development, PHPStan 2.3.7,
  phpstan-phpunit 2.1.2, phpstan-strict-rules 2.1.1 and Rector 2.8.5.
- ECS, PHPStan, PHPUnit and Rector use the same configuration as the other extensions.
- GitHub Actions are pinned to commit SHAs.

## [2.1.4] - 2026-11-21

### Changed

- Build tools updated: `@babel/core` 8.1, `sass-loader` 17.1.1, `webpack` 5.113,
  Encore 7.2.1, Sass 1.108 and `webpack-cli` 7.3. The shipped `discussion.js`
  and `discussion.css` are unchanged.

### Fixed

- Production builds keep `discussion.css` minified with Encore 7.2.1, which asks
  Sass for expanded output and leaves minification to a CSS minimizer that is
  off unless configured.

## [2.1.3] - 2026-11-21

### Changed

- Dependencies updated. The runtime requirements are unchanged; for
  development, PHPUnit 11.5.58 and ECS 13.3.23.
- Dependabot proposes updates to the Composer and npm dependencies and GitHub Actions
  once a month.

## [2.1.2] - 2026-10-30

### Changed

- `discussion.js` is built with Symfony Encore 7 and Babel 8, which compile for
  browserslist's `defaults` instead of ES5: the bundle shrinks from 144 KiB to
  60 KiB, and browsers outside `defaults` (such as Internet Explorer) are no
  longer supported. `discussion.css` is equivalent.
- A config value given as a list or map where a number or text is expected now
  falls back to its default instead of becoming `1` or `"Array"`, and non-text
  entries in `reactions` are ignored.
- A JSON request body only keeps its named fields.
- Requires `twig/twig` `^3.30` (was `^3.29`) and `symfony/polyfill-php84`
  `^1.43.0` (was `^1.38.1`).
- Development: Encore 7 (`webpack.config.mjs`), Babel 8 with
  `babel-plugin-polyfill-corejs3`, Node `>=22.18` to build the assets,
  PHPUnit 11, PHPStan 2.3.4 at level max, Rector 2.8.3.

## [2.0.1] - 2026-09-04

### Upgrading

Re-run `bin/console extensions:configure && bin/console cache:clear` so the
regenerated `config/packages/extension_bolt-discussion.yaml` picks up the Twig
namespace and entity mapping below. The manual `doctrine.orm.mappings` block
that earlier versions asked you to add to `config/packages/doctrine.yaml` is no
longer needed — it is harmless if left in place, but can be removed.

### Fixed

- **`@bolt-discussion` is now registered as a Twig path in the container**, not
  only at runtime from `Extension::initialize()`. `addTwigNamespace()` prepends
  the path to the Twig environment of the current web request, so the namespace
  did not exist on the CLI: `bin/console debug:twig @bolt-discussion/mount.html.twig`
  reported *No template paths configured for "@bolt-discussion" namespace*, and
  console/worker rendering of the mount template failed. The runtime call is
  kept as a fallback for projects that have not re-run `extensions:configure`.
- **The entity mapping ships with the extension.** `config/services.yaml` now
  carries the `doctrine.orm.mappings` entry (as `bolt/article` and
  `bolt/redactor` do), so `extensions:configure` registers
  `Bolt\Discussion\Entity` and installing no longer requires hand-editing
  `config/packages/doctrine.yaml`.
- **Theme overrides of the mount template work.** Bolt prepends the active theme
  to Twig's main namespace only, so a theme copy could never shadow
  `@bolt-discussion/mount.html.twig`. `discussion()` now renders
  `bolt-discussion/mount.html.twig` from the theme when that file exists.

## [2.0.0] - 2026-06-30

### Upgrading

This is a Bolt extension, not an application, so it ships no migrations of its
own — your project owns its schema. After updating the package, re-run the diff
so the entity changes below are migrated into your database:

```bash
composer update tomvondracek/bolt-discussion
cd vendor/tomvondracek/bolt-discussion && npm install && npm run build && cd -
bin/console doctrine:migrations:diff        # picks up the entity/schema changes
bin/console doctrine:migrations:migrate
bin/console cache:clear
```

- **Reaction rate-limiting** adds a nullable `ip_hash` column to
  `bolt_discussion_reaction`. The migration only adds the column (no backfill,
  no downtime), but it **must run before** the new code serves traffic, since
  adding a reaction now writes that column. Existing rows are unaffected.
- **PHP namespaces changed** from `BoltDiscussion\...` to
  `Bolt\Discussion\...`. Update any custom imports, service references, manual
  extension entrypoint references, and Doctrine mapping prefixes to the new
  namespace (`Bolt\Discussion\Entity` for the entity mapping).
- **The extension config file is now consistently `bolt-discussion.yaml`.** If
  an earlier `extensions:configure` run created `config/extensions/boltdiscussion.yaml`,
  merge any settings from it into `config/extensions/bolt-discussion.yaml` and
  remove the duplicate.
- New config keys (`reaction_rate_limit`, `reaction_rate_limit_seconds`) have
  built-in defaults, so existing `config/extensions/bolt-discussion.yaml` files
  keep working unchanged — add them only to tune or disable the cap.

### Added

- Cascade deletion: deleting a root comment now also deletes every reply in its
  thread and purges all of their reactions, so no reply or reaction is left
  orphaned.
- Per-IP reaction rate-limiting (`reaction_rate_limit`,
  `reaction_rate_limit_seconds`) to prevent reaction-count inflation. New
  reactions store the poster's hashed IP; logged-in users are exempt and
  removals are never throttled.

### Fixed

- Reaction toggling is now idempotent under concurrent identical adds. A fast
  double-click previously raced into a unique-constraint violation and surfaced
  as a 500; the duplicate insert is now treated as success and does not
  double-count when the aggregate snapshot already includes the winning insert.
- The admin moderation redirect no longer trusts the posted `reference`
  verbatim — a value outside the allowed pattern threw an
  `InvalidParameterException` (500). It is validated and falls back to the
  comment's own reference.
- Malformed request payload values are validated before processing. Non-scalar
  comment fields, parent IDs, CSRF tokens, and reaction emoji can no longer be
  coerced into unexpected strings.
- Installing/configuring the extension no longer creates conflicting
  `boltdiscussion.yaml` and `bolt-discussion.yaml` config files.
- `match.alwaysTrue` analysis error in the admin moderation action.

### Changed

- PHP namespaces, Composer autoloading, and the Bolt extension entrypoint now
  use the idiomatic `Bolt\Discussion\...` namespace.
- Dev tooling bumped: PHPStan `2.2.2`, phpstan-deprecation-rules `2.0.4`,
  Rector `2.5.2`.
- Automated coverage was expanded to 100% classes, methods, and lines with
  scenario coverage for controllers, services, repositories, Twig rendering,
  assets, entities, menus, and subscribers.

### Security

- Anonymous reaction counts can no longer be inflated by cycling the
  client-supplied visitor token; additions are capped per IP (see above).
- Documented the `framework.trusted_proxies` requirement: the per-IP limits and
  reaction de-duplication only work when Symfony sees the real client IP.
